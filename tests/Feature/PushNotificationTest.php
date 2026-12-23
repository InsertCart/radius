<?php

namespace Tests\Feature;

use App\Cms\Firebase\FirebaseManager;
use App\Cms\Firebase\PostNotifier;
use App\Models\McpToken;
use App\Models\Post;
use App\Models\PushDevice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.install_lock' => __FILE__]);
        $this->get('/');
        modules()->sync();
        modules()->enable('mcp');
        modules()->enable('firebase');

        $this->admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);

        // The signing itself is not under test, so the token it would have
        // been exchanged for is put straight in the cache.
        $account = ['client_email' => 'push@test-project.example', 'private_key' => 'unused', 'project_id' => 'test-project'];
        $this->credentials = tempnam(sys_get_temp_dir(), 'fcm');
        file_put_contents($this->credentials, json_encode($account));
        $_ENV['FIREBASE_CREDENTIALS'] = $_SERVER['FIREBASE_CREDENTIALS'] = $this->credentials;
        Cache::put('firebase.access_token.'.sha1($account['client_email'].$account['private_key']), 'access', now()->addYear());

        foreach (['firebase_enabled' => true, 'firebase_notify_posts' => true, 'firebase_api_key' => 'key', 'firebase_app_id' => '1:1:web:1', 'firebase_messaging_sender_id' => '1', 'firebase_project_id' => 'test-project'] as $key => $value) {
            settings()->set($key, $value);
        }

        PushDevice::create(['token' => 'device-one', 'token_hash' => hash('sha256', 'device-one')]);
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'ok'])]);
    }

    protected function tearDown(): void
    {
        unset($_ENV['FIREBASE_CREDENTIALS'], $_SERVER['FIREBASE_CREDENTIALS']);
        @unlink($this->credentials);
        parent::tearDown();
    }

    private function mcp(string $tool, array $arguments): array
    {
        McpToken::firstOrCreate(['name' => 'Assistant'], [
            'user_id' => $this->admin->id, 'token_hash' => hash('sha256', 'secret'), 'can_write' => true,
        ]);

        $response = $this->withToken('secret')->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $tool, 'arguments' => $arguments],
        ])->assertOk()->assertJsonMissingPath('error')->assertJsonMissingPath('result.isError');

        return json_decode($response->json('result.content.0.text'), true);
    }

    private function publish(array $extra = []): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.posts.store'), $extra + ['title' => 'From the panel', 'status' => 'published'])
            ->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_a_post_published_over_mcp_is_announced_once(): void
    {
        $id = $this->mcp('create_post', ['title' => 'Tea &amp; "toast"', 'excerpt' => 'Hot now'])['id'];
        Http::assertNothingSent();

        $this->mcp('edit_post', ['id' => $id, 'status' => 'published']);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($id) {
            $message = $request['message'];

            return $message['token'] === 'device-one'
                && $message['notification'] === ['title' => 'Tea & "toast"', 'body' => 'Hot now']
                && $message['data']['post_id'] === (string) $id
                && $message['data']['link'] === Post::find($id)->url()
                // The test site is on http, which FCM would reject here.
                && ! isset($message['webpush']['fcm_options']);
        });

        foreach ([['title' => 'Edited'], ['status' => 'draft'], ['status' => 'published']] as $change) {
            $this->mcp('edit_post', ['id' => $id] + $change);
        }
        Http::assertSentCount(1);
        $this->assertDatabaseHas('activity_logs', ['action' => 'push.post', 'subject_id' => $id]);
    }

    public function test_a_post_created_as_published_over_mcp_is_announced(): void
    {
        $this->mcp('create_post', ['title' => 'Straight out', 'status' => 'published']);
        Http::assertSentCount(1);
    }

    public function test_the_author_can_untick_the_box(): void
    {
        $this->actingAs($this->admin)->get(route('admin.posts.create'))->assertOk()->assertSee('notify_subscribers');
        $this->publish(['notify_subscribers' => '0']);
        Http::assertNothingSent();

        $post = Post::sole();
        $this->get(route('admin.posts.edit', $post))->assertOk()->assertDontSee('notify_subscribers');
        $post->update(['title' => 'Later edit']);
        Http::assertNothingSent();

        $this->publish(['notify_subscribers' => '1']);
        Http::assertSentCount(1);
    }

    public function test_a_scheduled_post_is_announced_when_it_goes_live(): void
    {
        $this->publish(['published_at' => now()->addHour()->format('Y-m-d\TH:i')]);
        $this->assertSame(0, app(PostNotifier::class)->sendDue());
        Http::assertNothingSent();

        $this->travel(2)->hours();
        $this->assertSame(1, app(PostNotifier::class)->sendDue());
        $this->assertSame(0, app(PostNotifier::class)->sendDue());
        Http::assertSentCount(1);
    }

    public function test_old_dates_and_a_switched_off_feature_stay_silent_for_good(): void
    {
        $this->publish(['published_at' => now()->subDays(3)->format('Y-m-d\TH:i')]);

        settings()->set('firebase_notify_posts', false);
        $this->publish(['title' => 'While off']);
        settings()->set('firebase_notify_posts', true);
        Post::all()->each->update(['excerpt' => 'Edited afterwards']);
        app(PostNotifier::class)->sendDue();

        Http::assertNothingSent();
        $this->assertSame(0, Post::whereNull('notified_at')->count());
    }

    public function test_a_rolled_back_save_announces_nothing(): void
    {
        try {
            DB::transaction(function () {
                Post::create(['title' => 'Never happened', 'status' => 'published']);
                throw new \RuntimeException('undo');
            });
        } catch (\RuntimeException) {
        }

        defer()->invoke();
        Http::assertNothingSent();
    }

    public function test_sending_counts_failures_and_forgets_revoked_devices(): void
    {
        foreach (['device-gone', 'device-timeout'] as $token) {
            PushDevice::create(['token' => $token, 'token_hash' => hash('sha256', $token)]);
        }
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(fn (Request $request) => match ($request['message']['token']) {
            'device-gone' => Http::response(['error' => ['status' => 'NOT_FOUND']], 404),
            'device-timeout' => throw new ConnectionException('timed out'),
            default => Http::response(['name' => 'ok']),
        });

        $result = app(FirebaseManager::class)->broadcast('Hi', 'There', [], 'https://example.com/post');

        $this->assertSame(['sent' => 1, 'failed' => 2], $result);
        $this->assertSame(['device-one', 'device-timeout'], PushDevice::orderBy('id')->pluck('token')->all());
        Http::assertSent(fn (Request $request) => $request['message']['webpush']['fcm_options']['link'] === 'https://example.com/post');
    }

    public function test_the_site_offers_notifications_only_when_configured(): void
    {
        $this->get('/')->assertOk()->assertSee('data-push-allow', false)->assertSee('push-worker');
        foreach (['/push-worker', '/firebase-messaging-sw.js'] as $worker) {
            $this->get($worker)->assertOk()->assertHeader('Content-Type', 'application/javascript; charset=UTF-8');
        }

        settings()->set('firebase_app_id', null);
        $this->get('/')->assertOk()->assertDontSee('data-push-allow', false);
        settings()->set('firebase_enabled', false);
        $this->get('/push-worker')->assertNotFound();
    }

    public function test_the_settings_screen_reports_what_is_missing(): void
    {
        settings()->set('firebase_project_id', 'another-project');

        $this->actingAs($this->admin)->get(route('admin.settings.edit', 'firebase'))->assertOk()
            ->assertSee('1 registered device')
            ->assertSee('different Firebase project');
    }
}
