<?php

namespace Tests\Feature\Storage;

use App\Models\Company;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('storage');

/**
 * Muat ulang config/filesystems.php dengan environment sementara.
 *
 * @param  array<string, string|null>  $env
 * @return array<string, mixed>
 */
function loadFilesystemsConfig(array $env): array
{
    $keys = ['AWS_BUCKET', 'AWS_PRIVATE_BUCKET', 'AWS_PUBLIC_BUCKET', 'AWS_PUBLIC_URL', 'AWS_URL'];
    $previous = [];

    foreach ($keys as $key) {
        $previous[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);
    }

    foreach ($env as $key => $value) {
        if ($value !== null) {
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv("{$key}={$value}");
        }
    }

    try {
        return require config_path('filesystems.php');
    } finally {
        foreach ($keys as $key) {
            [$server, $envValue, $process] = $previous[$key];
            unset($_SERVER[$key], $_ENV[$key]);
            putenv($key);

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
            if ($envValue !== null) {
                $_ENV[$key] = $envValue;
            }
            if ($process !== false) {
                putenv("{$key}={$process}");
            }
        }
    }
}

function fakeBucketDisks(): void
{
    config([
        'filesystems.disks.isolation_private' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/isolation_private'), 'bucket' => 'priv', 'visibility' => 'private'],
        'filesystems.disks.isolation_public' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/isolation_public'), 'bucket' => 'pub', 'visibility' => 'public'],
    ]);
    Storage::fake('isolation_private');
    Storage::fake('isolation_public');
}

it('keeps the s3 disk private and the public_assets disk public', function () {
    $disks = loadFilesystemsConfig(['AWS_BUCKET' => 'local'])['disks'];

    expect($disks['s3']['visibility'])->toBe('private')
        ->and($disks['public_assets']['visibility'])->toBe('public');
});

it('falls back to AWS_BUCKET for both disks on legacy installations', function () {
    $disks = loadFilesystemsConfig(['AWS_BUCKET' => 'legacy-bucket'])['disks'];

    expect($disks['s3']['bucket'])->toBe('legacy-bucket')
        ->and($disks['public_assets']['bucket'])->toBe('legacy-bucket')
        ->and($disks['backups']['bucket'] ?? 'legacy-bucket')->toBe('legacy-bucket');
});

it('isolates public and private buckets when both are configured', function () {
    $disks = loadFilesystemsConfig([
        'AWS_BUCKET' => 'legacy-bucket',
        'AWS_PRIVATE_BUCKET' => 'perusahaan-private',
        'AWS_PUBLIC_BUCKET' => 'perusahaan-public',
        'AWS_PUBLIC_URL' => 'https://assets.perusahaan.contoh/perusahaan-public',
    ])['disks'];

    expect($disks['s3']['bucket'])->toBe('perusahaan-private')
        ->and($disks['public_assets']['bucket'])->toBe('perusahaan-public')
        ->and($disks['public_assets']['url'])->toBe('https://assets.perusahaan.contoh/perusahaan-public')
        ->and($disks['s3']['visibility'])->toBe('private');
});

it('uses a private disk whenever the export disk is object storage', function () {
    $config = loadFilesystemsConfig(['AWS_BUCKET' => 'local']);

    expect($config['disks'][$config['export_disk'] === 'public' ? 's3' : $config['export_disk']]['visibility'])
        ->toBe('private');
});

it('reports the plan without copying files on dry-run', function () {
    fakeBucketDisks();
    Setting::set('company_logo_path', 'branding/logos/logo-perusahaan.svg');
    Storage::disk('isolation_private')->put('branding/logos/logo-perusahaan.svg', '<svg/>');

    $this->artisan('storage:isolate-buckets', ['--dry-run' => true, '--source' => 'isolation_private', '--target' => 'isolation_public'])
        ->expectsOutputToContain('[dry-run] akan disalin: branding/logos/logo-perusahaan.svg')
        ->assertSuccessful();

    Storage::disk('isolation_public')->assertMissing('branding/logos/logo-perusahaan.svg');
    Storage::disk('isolation_private')->assertExists('branding/logos/logo-perusahaan.svg');
});

it('copies branding logos to the public disk, keeps sources, and stays idempotent', function () {
    fakeBucketDisks();
    Setting::set('company_logo_path', 'branding/logos/logo-perusahaan.svg');
    $company = Company::factory()->create(['logo_path' => 'companies/logos/entitas.png']);
    Storage::disk('isolation_private')->put('branding/logos/logo-perusahaan.svg', '<svg/>');
    Storage::disk('isolation_private')->put('companies/logos/entitas.png', 'png-bytes');
    Storage::disk('isolation_private')->put('exports/coretax/rahasia.xlsx', 'private-bytes');

    $args = ['--source' => 'isolation_private', '--target' => 'isolation_public'];
    $this->artisan('storage:isolate-buckets', $args)->assertSuccessful();
    $this->artisan('storage:isolate-buckets', $args)
        ->expectsOutputToContain('Disalin: 0, sudah ada di disk publik: 2')
        ->assertSuccessful();

    Storage::disk('isolation_public')->assertExists('branding/logos/logo-perusahaan.svg');
    Storage::disk('isolation_public')->assertExists($company->logo_path);
    Storage::disk('isolation_public')->assertMissing('exports/coretax/rahasia.xlsx');
    Storage::disk('isolation_private')->assertExists('branding/logos/logo-perusahaan.svg');
    Storage::disk('isolation_private')->assertExists('exports/coretax/rahasia.xlsx');
});

it('does nothing when both disks share one bucket', function () {
    config([
        'filesystems.disks.isolation_a' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/isolation_a'), 'bucket' => 'sama'],
        'filesystems.disks.isolation_b' => ['driver' => 'local', 'root' => storage_path('framework/testing/disks/isolation_b'), 'bucket' => 'sama'],
    ]);
    Storage::fake('isolation_a');
    Storage::fake('isolation_b');
    Setting::set('company_logo_path', 'branding/logos/logo-perusahaan.svg');
    Storage::disk('isolation_a')->put('branding/logos/logo-perusahaan.svg', '<svg/>');

    $this->artisan('storage:isolate-buckets', ['--source' => 'isolation_a', '--target' => 'isolation_b'])
        ->expectsOutputToContain('bucket yang sama')
        ->assertSuccessful();

    Storage::disk('isolation_b')->assertMissing('branding/logos/logo-perusahaan.svg');
});
