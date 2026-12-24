<?php

namespace App\Cms\Firebase;

use App\Models\PushDevice;
use DomainException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Throwable;

/**
 * Firebase integration: client SDK config for the browser, and server-side
 * push through Cloud Messaging v1.
 *
 * FCM v1 needs an OAuth token signed with the service account's private key.
 * That is a plain RS256 JWT, which openssl_sign can produce directly - so the
 * whole google/apiclient dependency tree is avoided for what amounts to
 * thirty lines of signing code.
 */
class FirebaseManager
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /** Requests in flight at once while sending. */
    private const BATCH = 50;

    public function isEnabled(): bool
    {
        return modules()->enabled('firebase') && setting('firebase_enabled', false);
    }

    /**
     * The config object handed to the Firebase JS SDK. Every value here is
     * public by design - Firebase security rules, not secrecy, protect the
     * project.
     */
    public function clientConfig(): array
    {
        return array_filter([
            'apiKey' => setting('firebase_api_key'),
            'authDomain' => setting('firebase_auth_domain'),
            'projectId' => setting('firebase_project_id'),
            'storageBucket' => setting('firebase_storage_bucket'),
            'messagingSenderId' => setting('firebase_messaging_sender_id'),
            'appId' => setting('firebase_app_id'),
            'measurementId' => setting('firebase_measurement_id'),
        ]);
    }

    /** The four values Firebase Messaging refuses to start without. */
    public function isClientConfigured(): bool
    {
        return ! array_diff(['apiKey', 'projectId', 'messagingSenderId', 'appId'], array_keys($this->clientConfig()));
    }

    public function vapidKey(): ?string
    {
        return setting('firebase_vapid_key') ?: null;
    }

    // Service account -----------------------------------------------------

    public function credentialsPath(): string
    {
        return $this->customCredentialsPath() ?? storage_path('app/firebase/service-account.json');
    }

    /** Where .env says the file is, when a site keeps it somewhere else. */
    public function customCredentialsPath(): ?string
    {
        // The default covers a site whose edited config/services.php was kept
        // by an update, and so has no firebase entry.
        return config('services.firebase.credentials', env('FIREBASE_CREDENTIALS')) ?: null;
    }

    /**
     * Check an uploaded service-account file and put it in place, replacing
     * any earlier one. Its original name does not matter.
     *
     * Everything is checked before anything is written, so a wrong file never
     * costs a site the working one.
     *
     * @throws DomainException with a message meant for the person uploading.
     */
    public function storeServiceAccount(string $json): void
    {
        if ($path = $this->customCredentialsPath()) {
            throw new DomainException("FIREBASE_CREDENTIALS in .env points at {$path}, so an uploaded file would be ignored. Remove that line to upload one here.");
        }

        $account = json_decode($json, true);

        if (! is_array($account)) {
            throw new DomainException('That file is not valid JSON. Upload the .json file exactly as Firebase gave it to you.');
        }

        foreach (['client_email', 'private_key', 'project_id'] as $key) {
            if (($account['type'] ?? null) !== 'service_account' || ! is_string($account[$key] ?? null) || blank($account[$key])) {
                throw new DomainException('That is not a service-account file. In the Firebase Console open Project settings, Service accounts, and click "Generate new private key".');
            }
        }

        if (@openssl_pkey_get_private($account['private_key']) === false) {
            throw new DomainException('The private key in that file is damaged. Generate a new one in the Firebase Console and upload that.');
        }

        $projectId = setting('firebase_project_id');

        if (filled($projectId) && $projectId !== $account['project_id']) {
            throw new DomainException("That file belongs to the Firebase project \"{$account['project_id']}\", but the Project ID above is \"{$projectId}\". They have to be the same project.");
        }

        try {
            File::ensureDirectoryExists(dirname($this->credentialsPath()), 0750);
            // Swapped in whole, so a send in progress never reads half a file.
            // Not readable by other accounts on a shared server.
            File::replace($this->credentialsPath(), json_encode($account, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0640);
        } catch (Throwable $e) {
            report($e);

            throw new DomainException('The file could not be saved. Make sure the server can write to storage/app.');
        }

        if (blank($projectId)) {
            settings()->set('firebase_project_id', $account['project_id']);
        }
    }

    public function hasServiceAccount(): bool
    {
        return is_file($this->credentialsPath());
    }

    private function serviceAccount(): ?array
    {
        if (! $this->hasServiceAccount()) {
            return null;
        }

        $data = json_decode((string) file_get_contents($this->credentialsPath()), true);

        return is_array($data) && isset($data['client_email'], $data['private_key']) ? $data : null;
    }

    /**
     * Exchanges a self-signed JWT for a short-lived access token, cached just
     * inside its one-hour lifetime.
     */
    private function accessToken(): ?string
    {
        $account = $this->serviceAccount();

        if (! $account) {
            return null;
        }

        // Keyed on the account, so a replaced file takes effect at once.
        $key = 'firebase.access_token.'.sha1($account['client_email'].$account['private_key']);

        return Cache::remember($key, now()->addMinutes(50), function () use ($account) {
            $jwt = $this->signJwt($account);

            if (blank($jwt)) {
                return null;
            }

            $response = Http::timeout(20)->asForm()->post(self::TOKEN_URL, [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]);

            if ($response->failed()) {
                Log::warning('[firebase] Could not obtain an access token.', ['body' => $response->body()]);

                return null;
            }

            return $response->json('access_token');
        });
    }

    private function signJwt(array $account): ?string
    {
        $now = time();

        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => $account['client_email'],
            'scope' => self::SCOPE,
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ];

        $payload = $this->base64Url(json_encode($header)).'.'.$this->base64Url(json_encode($claims));
        $signature = '';

        if (! @openssl_sign($payload, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
            Log::warning('[firebase] Could not sign the service-account JWT. Check the private key.');

            return null;
        }

        return $payload.'.'.$this->base64Url($signature);
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    // Sending -------------------------------------------------------------

    /**
     * Send a notification to one registration token.
     *
     * @return bool True when FCM accepted the message.
     */
    public function sendToToken(string $token, string $title, string $body, array $data = [], ?string $link = null, ?string $image = null): bool
    {
        return $this->sendToDevices([$token], $title, $body, $data, $link, $image)['sent'] === 1;
    }

    /**
     * Send to many devices. FCM v1 has no true multicast - it is one request
     * per device - so they go out in concurrent batches.
     *
     * @return array{sent: int, failed: int}
     */
    public function sendToDevices(iterable $devices, string $title, string $body, array $data = [], ?string $link = null, ?string $image = null): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        $message = $this->message($title, $body, $data, $link, $image);

        foreach (LazyCollection::make($devices)->chunk(self::BATCH) as $batch) {
            $tokens = $batch
                ->map(fn ($device) => $device instanceof PushDevice ? $device->token : (string) $device)
                ->values()
                ->all();

            foreach ($this->sendBatch($tokens, $message) as $delivered) {
                $result[$delivered ? 'sent' : 'failed']++;
            }
        }

        return $result;
    }

    /** Send to every registered device. */
    public function broadcast(string $title, string $body, array $data = [], ?string $link = null, ?string $image = null): array
    {
        return $this->sendToDevices(PushDevice::lazyById(500), $title, $body, $data, $link, $image);
    }

    private function message(string $title, string $body, array $data, ?string $link, ?string $image): array
    {
        // Carried in the data as well, for apps and for pages that are open
        // when the message lands: neither gets to see fcm_options.
        if ($link) {
            $data['link'] = $link;
        }

        return array_filter([
            'notification' => ['title' => $title, 'body' => $body],
            // FCM requires every data value to be a string.
            'data' => array_map('strval', $data) ?: null,
            'webpush' => array_filter([
                'notification' => array_filter([
                    'title' => $title,
                    'body' => $body,
                    // site_favicon_url() resolves against the media disk;
                    // url() did not, so an uploaded favicon produced an
                    // address that 404'd. Falls back to the shipped PNG.
                    'icon' => filled(setting('site_favicon'))
                        ? site_favicon_url()
                        : brand_asset('push_icon'),
                    'image' => $image,
                ]),
                // FCM rejects the whole message if this link is not HTTPS.
                'fcm_options' => str_starts_with((string) $link, 'https://') ? ['link' => $link] : null,
            ]),
        ]);
    }

    /**
     * @param  list<string>  $tokens
     * @return list<bool> Whether FCM accepted the message, per token.
     */
    private function sendBatch(array $tokens, array $message): array
    {
        $projectId = setting('firebase_project_id');
        // Asked for per batch: it is cached, and a long send can outlive it.
        $accessToken = $this->accessToken();

        if (blank($projectId) || blank($accessToken)) {
            return array_fill(0, count($tokens), false);
        }

        $url = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        $responses = Http::pool(fn (Pool $pool) => array_map(
            fn (string $token) => $pool->timeout(20)
                ->withToken($accessToken)
                ->post($url, ['message' => ['token' => $token] + $message]),
            $tokens
        ));

        return array_map(function (string $token, $response) {
            if (! $response instanceof Response) {
                Log::warning('[firebase] Push failed.', ['error' => $response instanceof Throwable ? $response->getMessage() : 'No response']);

                return false;
            }

            if ($response->successful()) {
                return true;
            }

            // 404 UNREGISTERED means the browser revoked the token; drop it so
            // the list does not fill with dead subscriptions.
            if ($response->status() === 404) {
                PushDevice::where('token_hash', hash('sha256', $token))->delete();
            }

            Log::warning('[firebase] Push failed.', ['status' => $response->status(), 'body' => $response->json()]);

            return false;
        }, $tokens, array_values($responses));
    }

    /** Register (or refresh) a browser's push token. */
    public function registerDevice(string $token, ?int $userId = null, string $platform = 'web'): PushDevice
    {
        return PushDevice::updateOrCreate(
            ['token_hash' => hash('sha256', $token)],
            [
                'token' => $token,
                'user_id' => $userId,
                'platform' => $platform,
                'user_agent' => substr((string) request()->userAgent(), 0, 255),
                'last_used_at' => now(),
            ]
        );
    }

    /** What the admin panel shows about the current Firebase setup. */
    public function status(): array
    {
        $account = $this->serviceAccount();

        return [
            'enabled' => $this->isEnabled(),
            'client_configured' => $this->isClientConfigured(),
            'service_account' => $account !== null,
            'service_account_email' => $account['client_email'] ?? null,
            'custom_path' => $this->customCredentialsPath(),
            // A key from another project is refused by FCM on every send.
            'project_matches' => $account === null || ($account['project_id'] ?? null) === setting('firebase_project_id'),
            'vapid_key' => filled($this->vapidKey()),
            'devices' => PushDevice::count(),
        ];
    }
}
