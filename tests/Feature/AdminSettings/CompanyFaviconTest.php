<?php

use App\Models\Setting;
use Database\Seeders\AuthenticationSettingSeeder;
use Database\Seeders\SettingSampleDataSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('admin-settings');

beforeEach(function () {
    $this->seed(SettingSampleDataSeeder::class);
    $this->seed(AuthenticationSettingSeeder::class);
    cache()->forget('app.favicon');
});

function faviconSvg(string $body = '<rect width="32" height="32" fill="#111111"/>'): string
{
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">' . $body . '</svg>';
}

function actingAsFaviconEditor(): void
{
    $user = createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']);
    Sanctum::actingAs($user, ['*']);
}

describe('company favicon permissions', function () {
    test('unauthenticated upload is rejected', function () {
        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ], ['Accept' => 'application/json'])->assertStatus(401);
    });

    test('unauthenticated reset is rejected', function () {
        $this->deleteJson('/api/admin-settings/favicon')->assertStatus(401);
    });

    test('user without edit permission cannot upload', function () {
        $user = createTestUserWithPermissions(['admin_setting']);
        Sanctum::actingAs($user, ['*']);

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ], ['Accept' => 'application/json'])->assertStatus(403);
    });

    test('user without edit permission cannot reset', function () {
        $user = createTestUserWithPermissions(['admin_setting']);
        Sanctum::actingAs($user, ['*']);

        $this->deleteJson('/api/admin-settings/favicon')->assertStatus(403);
    });
});

describe('company favicon upload', function () {
    test('accepts a valid png favicon and stores it', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $response = $this->post('/api/admin-settings/favicon', [
            'company_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ], ['Accept' => 'application/json']);

        $response->assertOk()
            ->assertJsonPath('company_favicon_url', fn ($value) => is_string($value) && str_contains($value, 'branding/favicons'))
            ->assertJsonPath('company_favicon_version', fn ($value) => (string) $value !== '0');

        $storedPath = Setting::get('company_favicon_path');
        expect($storedPath)->toBeString();
        Storage::disk(config('filesystems.default'))->assertExists($storedPath);
    });

    test('accepts a valid ico favicon', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $file = new UploadedFile(public_path('favicon.ico'), 'favicon.ico', 'image/x-icon', null, true);

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => $file,
        ], ['Accept' => 'application/json'])->assertOk();

        expect(Setting::get('company_favicon_path'))->toBeString();
    });

    test('accepts a safe svg favicon', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $file = UploadedFile::fake()->createWithContent('favicon.svg', faviconSvg());

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => $file,
        ], ['Accept' => 'application/json'])->assertOk();

        expect(Setting::get('company_favicon_path'))->toBeString();
    });

    test('rejects svg with a script tag', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $file = UploadedFile::fake()->createWithContent(
            'favicon.svg',
            faviconSvg('<script>alert(1)</script>'),
        );

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('company_favicon');

        expect(Setting::get('company_favicon_path'))->toBe('');
    });

    test('rejects svg with an event handler', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $file = UploadedFile::fake()->createWithContent(
            'favicon.svg',
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" onload="alert(1)"><rect width="32" height="32"/></svg>',
        );

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('company_favicon');
    });

    test('rejects a non-image file', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $file = UploadedFile::fake()->createWithContent('favicon.txt', 'not an image');

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('company_favicon');
    });

    test('rejects a file larger than the size limit', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $file = UploadedFile::fake()->create('favicon.png', 600, 'image/png');

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => $file,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('company_favicon');
    });

    test('requires a favicon file', function () {
        actingAsFaviconEditor();

        $this->post('/api/admin-settings/favicon', [], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('company_favicon');
    });

    test('replacement deletes the previous favicon file', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $disk = Storage::disk(config('filesystems.default'));
        $disk->put('branding/favicons/old.png', 'old');
        Setting::set('company_favicon_path', 'branding/favicons/old.png');

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ], ['Accept' => 'application/json'])->assertOk();

        $disk->assertMissing('branding/favicons/old.png');
    });

    test('storage failure returns a localized 422 and keeps the previous favicon', function () {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFile')->andThrow(new RuntimeException('Connection refused'));
        Storage::shouldReceive('disk')->andReturn($disk);

        Setting::set('company_favicon_path', 'branding/favicons/previous.png');
        actingAsFaviconEditor();

        $this->post('/api/admin-settings/favicon', [
            'company_favicon' => UploadedFile::fake()->image('favicon.png', 32, 32),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', __('admin_settings.favicon_upload_failed'))
            ->assertJsonPath('errors.company_favicon.0', __('admin_settings.favicon_upload_failed'));

        expect(Setting::get('company_favicon_path'))->toBe('branding/favicons/previous.png');
    });
});

describe('company favicon reset', function () {
    test('reset clears the favicon and falls back to the default', function () {
        Storage::fake(config('filesystems.default'));
        actingAsFaviconEditor();

        $disk = Storage::disk(config('filesystems.default'));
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
