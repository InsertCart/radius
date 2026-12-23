<?php

namespace App\Http\Controllers\Front;

use App\Cms\Firebase\FirebaseManager;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Firebase web push: token registration and the service worker.
 */
class PushController extends Controller
{
    public function __construct(private FirebaseManager $firebase) {}

    public function register(Request $request): JsonResponse
    {
        abort_unless($this->firebase->isEnabled(), 404);

        $validated = $request->validate([
            'token' => ['required', 'string', 'max:4096'],
            'platform' => ['nullable', 'string', 'max:20'],
        ]);

        $this->firebase->registerDevice(
            $validated['token'],
            $request->user()?->id,
            $validated['platform'] ?? 'web'
        );

        return response()->json(['registered' => true]);
    }

    /**
     * The service worker is generated rather than served as a static file so
     * it always carries the current Firebase config, and so it can be served
     * from the site root where a worker needs to live to control every page.
     */
    public function serviceWorker(): Response
    {
        abort_unless($this->firebase->isEnabled(), 404);

        $config = json_encode($this->firebase->clientConfig(), JSON_UNESCAPED_SLASHES);
        $siteName = json_encode(setting('site_name', config('app.name')));

        // Built here rather than written as '/favicon.ico' in the script: the
        // worker is served from the site root, but the site itself may sit in a
        // sub-directory, where a root-absolute path points outside the install.
        $icon = json_encode(
            filled(setting('site_favicon')) ? site_favicon_url() : brand_asset('push_icon'),
            JSON_UNESCAPED_SLASHES
        );

        $script = <<<JS
        importScripts('https://www.gstatic.com/firebasejs/10.12.2/firebase-app-compat.js');
        importScripts('https://www.gstatic.com/firebasejs/10.12.2/firebase-messaging-compat.js');

        firebase.initializeApp({$config});

        const messaging = firebase.messaging();

        messaging.onBackgroundMessage(function (payload) {
            // Firebase has already shown anything with a notification in it.
            // Showing it again here would give the visitor two.
            if (payload.notification) return;

            const data = payload.data || {};

            return self.registration.showNotification(data.title || {$siteName}, {
                body: data.body || '',
                icon: {$icon},
                data: data,
            });
        });

        self.addEventListener('notificationclick', function (event) {
            event.notification.close();

            const link = (event.notification.data && event.notification.data.link) || self.registration.scope;
            event.waitUntil(clients.openWindow(link));
        });
        JS;

        return response($script, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            // A worker may only control pages at or below its own scope.
            'Service-Worker-Allowed' => '/',
        ]);
    }
}
