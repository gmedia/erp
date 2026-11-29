<?php

use App\Models\MobileAppRelease;
use App\Models\User;
use Database\Seeders\MobileAppReleaseDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('mobile-app');

beforeEach(function () {
    Storage::fake((string) config('filesystems.default', 'local'));

    User::factory()->create(['email' => config('app.admin')]);
});

it('seeds demo releases with a single active latest version in the local environment', function () {
    $this->app['env'] = 'local';

    $this->seed(MobileAppReleaseDemoSeeder::class);

    $releases = MobileAppRelease::query()->orderByDesc('version_code')->get();

    expect($releases)->toHaveCount(3)
        ->and($releases->pluck('version_name')->all())->toBe(['1.2.0', '1.1.0', '1.0.0'])
        ->and($releases->pluck('min_supported_version_code')->unique()->all())->toBe([10000])
        ->and($releases->where('is_active', true))->toHaveCount(1)
        ->and($releases->firstWhere('is_active', true)?->version_code)->toBe(10200);

    $disk = Storage::disk((string) config('filesystems.default', 'local'));

    foreach ($releases as $release) {
        expect($disk->exists($release->file_path))->toBeTrue()
            ->and($release->file_size)->toBe($disk->size($release->file_path))
            ->and($release->sha256)->toBe(hash('sha256', (string) $disk->get($release->file_path)))
            ->and($release->notes)->toContain('lingkungan demo');
    }
});

it('is idempotent when seeded repeatedly', function () {
    $this->app['env'] = 'local';

    $this->seed(MobileAppReleaseDemoSeeder::class);
    $this->seed(MobileAppReleaseDemoSeeder::class);

    expect(MobileAppRelease::query()->count())->toBe(3)
        ->and(MobileAppRelease::query()->where('is_active', true)->count())->toBe(1);
});

it('does not seed demo releases in production', function () {
    $this->app['env'] = 'production';

    $this->artisan('db:seed', [
        '--class' => MobileAppReleaseDemoSeeder::class,
        '--force' => true,
    ])->assertSuccessful();

    expect(MobileAppRelease::query()->count())->toBe(0);
});
