<?php

namespace Tests\Feature;

use App\Cms\Firebase\FirebaseManager;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FirebaseCredentialsUploadTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    private string $realStorage;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.install_lock' => __FILE__, 'services.firebase.credentials' => null]);
        $this->get('/');
        modules()->sync();
        modules()->enable('firebase');
        settings()->set('firebase_project_id', 'demo');

        // The upload lands in storage/app/firebase. Pointed elsewhere, so a
        // test run can never overwrite a developer's own key.
        $this->realStorage = storage_path();
        $this->storage = storage_path('framework/testing/firebase-'.uniqid());
        $this->app->useStoragePath($this->storage);
    }

    protected function tearDown(): void
    {
        $this->app->useStoragePath($this->realStorage);
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    /** Made afresh, so no private key is ever committed. */
    private function key(): string
    {
        static $key;

        if (! $key) {
            // PHP on Windows often cannot find an openssl.cnf of its own.
            $config = tempnam(sys_get_temp_dir(), 'ssl');
            file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n");
            $options = ['config' => $config, 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
            openssl_pkey_export(openssl_pkey_new($options), $key, null, $options);
            unlink($config);
        }

        return $key;
    }

    private function account(array $change = []): string
    {
        return json_encode($change + [
            'type' => 'service_account',
            'project_id' => 'demo',
            'client_email' => 'push@demo.example',
            'private_key' => $this->key(),
        ]);
    }

    private function upload(string $contents, string $role = 'admin', string $name = 'demo-firebase-adminsdk (1).json'): TestResponse
    {
        return $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']))
            ->from(route('admin.settings.edit', 'firebase'))
            ->post(route('admin.tools.push.credentials'), ['service_account' => UploadedFile::fake()->createWithContent($name, $contents)]);
    }

    private function stored(): ?array
    {
        $path = $this->storage.'/app/firebase/service-account.json';

        return is_file($path) ? json_decode(file_get_contents($path), true) : null;
    }

    public function test_an_admin_can_upload_and_then_replace_the_file(): void
    {
        $page = route('admin.settings.edit', 'firebase');

        $this->upload($this->account())->assertRedirect($page)->assertSessionHasNoErrors();
        $this->assertSame('push@demo.example', $this->stored()['client_email']);
        $this->get($page)->assertOk()->assertSee('push@demo.example')->assertSee('Replace file')->assertDontSee('PRIVATE KEY');

        $this->upload($this->account(['client_email' => 'second@demo.example']), name: 'anything.txt')->assertSessionHasNoErrors();
        $this->assertSame('second@demo.example', $this->stored()['client_email']);
        $this->assertCount(1, File::allFiles($this->storage.'/app/firebase'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'settings.firebase_credentials']);
    }

    public function test_a_wrong_file_is_refused_and_the_working_one_kept(): void
    {
        $this->upload($this->account())->assertSessionHasNoErrors();

        foreach ([
            'not valid JSON' => 'nonsense',
            'not a service-account file' => '{"project_info":{"project_id":"demo"},"client":[]}',
            'private key in that file is damaged' => $this->account(['private_key' => 'broken']),
            'project "other"' => $this->account(['project_id' => 'other']),
            'too large' => str_repeat(' ', 70 * 1024),
        ] as $reason => $contents) {
            $this->upload($contents)->assertSessionHasErrors('service_account');
            $this->assertStringContainsString($reason, session('errors')->first('service_account'));
        }

        $this->assertSame('push@demo.example', $this->stored()['client_email']);
    }

    public function test_the_project_id_is_filled_in_when_blank(): void
    {
        settings()->set('firebase_project_id', null);
        $this->upload($this->account())->assertSessionHasNoErrors();
        $this->assertSame('demo', setting('firebase_project_id'));
    }

    public function test_editors_and_guests_cannot_upload(): void
    {
        $this->post(route('admin.tools.push.credentials'))->assertRedirect();
        $this->upload($this->account(), 'editor');
        $this->assertNull($this->stored());
    }

    public function test_a_path_set_in_env_wins_over_uploading(): void
    {
        config(['services.firebase.credentials' => '/srv/keys/firebase.json']);

        $this->upload($this->account())->assertSessionHasErrors('service_account');
        $this->assertNull($this->stored());
        $this->assertSame('/srv/keys/firebase.json', app(FirebaseManager::class)->credentialsPath());
        $this->get(route('admin.settings.edit', 'firebase'))->assertOk()
            ->assertSee('/srv/keys/firebase.json')->assertDontSee('Upload file');
    }

    public function test_the_key_never_goes_into_a_release(): void
    {
        $this->assertContains('storage/app/firebase', config('updates.package.exclude'));
    }
}
