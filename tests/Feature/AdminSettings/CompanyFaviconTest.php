<?php

use App\Models\ChunkedUpload;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\AuthenticationSettingSeeder;
use Database\Seeders\SettingSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('admin-settings');

beforeEach(function () {
    $this->seed(SettingSampleDataSeeder::class);
    $this->seed(AuthenticationSettingSeeder::class);
    cache()->forget('app.favicon');
    Storage::fake('local');
    config()->set('uploads.disk', 'local');
});

function faviconSvg(string $body = '<rect width="32" height="32" fill="#111111"/>'): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">' . $body . '</svg>';
}

function actingAsFaviconEditor(): User
{
    $user = createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

function faviconPngBytes(int $width = 32, int $height = 32): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagepng($image);
    imagedestroy($image);

    return (string) ob_get_clean();
}

describe('company favicon permissions', function () {
    test('unauthenticated upload is rejected', function () {
        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => '01HX0000000000000000000000'])
            ->assertStatus(401);
    });

    test('unauthenticated reset is rejected', function () {
        $this->deleteJson('/api/admin-settings/favicon')->assertStatus(401);
    });

    test('user without edit permission cannot upload', function () {
        $user = createTestUserWithPermissions(['admin_setting']);
        Sanctum::actingAs($user, ['*']);

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => '01HX0000000000000000000000'])
            ->assertStatus(403);
    });

    test('user without edit permission cannot reset', function () {
        $user = createTestUserWithPermissions(['admin_setting']);
        Sanctum::actingAs($user, ['*']);

        $this->deleteJson('/api/admin-settings/favicon')->assertStatus(403);
    });
});

describe('company favicon upload', function () {
    test('accepts a valid png favicon token and stores it', function () {
        $user = actingAsFaviconEditor();
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.png', 'image/png', faviconPngBytes());

        $response = $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id]);

        $response->assertOk()
            ->assertJsonPath('company_favicon_url', fn ($value) => is_string($value) && str_contains($value, 'branding/favicons'))
            ->assertJsonPath('company_favicon_version', fn ($value) => (string) $value !== '0');

        $storedPath = Setting::get('company_favicon_path');
        expect($storedPath)->toStartWith('branding/favicons/');
        Storage::disk('local')->assertExists($storedPath);
        expect($upload->fresh()->status)->toBe(ChunkedUpload::STATUS_USED);
    });

    test('accepts a safe svg favicon token', function () {
        $user = actingAsFaviconEditor();
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.svg', 'image/svg+xml', faviconSvg());

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])->assertOk();

        expect(Setting::get('company_favicon_path'))->toStartWith('branding/favicons/');
    });

    test('rejects svg with a script tag', function () {
        $user = actingAsFaviconEditor();
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.svg', 'image/svg+xml', faviconSvg('<script>alert(1)</script>'));

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favicon_upload_id');

        expect(Setting::get('company_favicon_path'))->toBe('');
    });

    test('rejects svg with an event handler', function () {
        $user = actingAsFaviconEditor();
        $upload = completedChunkedUpload(
            $user,
            'company_favicon',
            'favicon.svg',
            'image/svg+xml',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" onload="alert(1)"><rect width="32" height="32"/></svg>',
        );

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favicon_upload_id');
    });

    test('rejects a token whose content is not an allowed favicon type', function () {
        $user = actingAsFaviconEditor();
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.txt', 'text/plain', 'not an image');

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favicon_upload_id');
    });

    test('rejects a token owned by another user with 422', function () {
        $other = createTestUserWithPermissions(['admin_setting']);
        $upload = completedChunkedUpload($other, 'company_favicon', 'favicon.png', 'image/png', faviconPngBytes());

        actingAsFaviconEditor();

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favicon_upload_id');
    });

    test('rejects a token with a different purpose', function () {
        $user = actingAsFaviconEditor();
        $upload = completedChunkedUpload($user, 'company_logo', 'logo.svg', 'image/svg+xml', faviconSvg());

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favicon_upload_id');
    });

    test('requires a favicon upload token', function () {
        actingAsFaviconEditor();

        $this->postJson('/api/admin-settings/favicon', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('favicon_upload_id');
    });

    test('replacement deletes the previous favicon file', function () {
        $user = actingAsFaviconEditor();

        $disk = Storage::disk('local');
        $disk->put('branding/favicons/old.png', 'old');
        Setting::set('company_favicon_path', 'branding/favicons/old.png');

        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.png', 'image/png', faviconPngBytes());

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])->assertOk();

        $disk->assertMissing('branding/favicons/old.png');
    });

    test('promotion failure returns a localized 422, keeps the previous favicon and leaves the token reusable', function () {
        $user = actingAsFaviconEditor();

        Setting::set('company_favicon_path', 'branding/favicons/previous.png');
        Storage::disk('local')->put('branding/favicons/previous.png', 'previous');
        $upload = completedChunkedUpload($user, 'company_favicon', 'favicon.png', 'image/png', faviconPngBytes());

        // Paksa kegagalan SETELAH promosi (berkas sudah dipindah) lalu rollback.
        $state = new class
        {
            public bool $fired = false;
        };
        // Setting::set memakai update() → pemicunya `updating`; gagal saat path favicon diset,
        // yakni SETELAH promosi berkas ke folder permanen.
        Setting::updating(function (Setting $setting) use ($state) {
            if ($setting->key === 'company_favicon_path' && ! $state->fired) {
                $state->fired = true;

                throw new RuntimeException('forced failure after promote');
            }
        });

        $this->postJson('/api/admin-settings/favicon', ['favicon_upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonPath('message', __('admin_settings.favicon_upload_failed'))
            ->assertJsonPath('errors.company_favicon.0', __('admin_settings.favicon_upload_failed'));

        expect(Setting::get('company_favicon_path'))->toBe('branding/favicons/previous.png');
        expect(Storage::disk('local')->files('branding/favicons'))->toBe(['branding/favicons/previous.png']);
        expect($upload->fresh()->status)->toBe(ChunkedUpload::STATUS_COMPLETED);
    });
});

describe('company favicon reset', function () {
    test('reset clears the favicon and falls back to the default', function () {
        actingAsFaviconEditor();

        $disk = Storage::disk('local');
        $disk->put('branding/favicons/current.png', 'current');
        Setting::set('company_favicon_path', 'branding/favicons/current.png');
        Setting::set('company_favicon_version', '100');

        $this->deleteJson('/api/admin-settings/favicon')
            ->assertOk()
            ->assertJsonPath('company_favicon_url', null)
            ->assertJsonPath('company_favicon_version', fn ($value) => (string) $value !== '100');

        expect(Setting::get('company_favicon_path'))->toBe('');
        $disk->assertMissing('branding/favicons/current.png');
    });
});

describe('company favicon settings response', function () {
    test('index exposes favicon url and backend branding limits', function () {
        actingAsFaviconEditor();

        $this->getJson('/api/admin-settings')
            ->assertOk()
            ->assertJsonPath('settings.general.company_favicon_url', null)
            ->assertJsonPath('settings.general.branding_limits.logo.accept', '.svg')
            ->assertJsonPath('settings.general.branding_limits.logo.max_kb', 2048)
            ->assertJsonPath('settings.general.branding_limits.favicon.accept', '.png,.ico,.svg,.webp')
            ->assertJsonPath('settings.general.branding_limits.favicon.max_kb', 512);
    });
});

describe('global favicon hookup', function () {
    test('default app shell renders the default favicon links', function () {
        $this->get('/')
            ->assertOk()
            ->assertSee('/favicon.svg', false)
            ->assertSee('/asset-files/favicon.ico', false);
    });

    test('custom favicon is injected into the app shell with a cache-busting version', function () {
        Setting::set('company_favicon_path', 'branding/favicons/custom.png');
        Setting::set('company_favicon_version', '987654');

        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('branding/favicons/custom.png', false);
        $response->assertSee('v=987654', false);
        $response->assertDontSee('/favicon.svg', false);
    });
});
