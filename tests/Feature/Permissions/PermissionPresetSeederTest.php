<?php

use App\Models\Permission;
use App\Models\PermissionPreset;
use Database\Seeders\PermissionPresetSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('permissions');

/**
 * Route tulis yang terbuka bagi pemegang izin $names, dibaca dari middleware `permission:` dan `permission-any:`.
 *
 * @param  list<string>  $names
 * @return list<string>
 */
function pprsOpenWriteRoutes(array $names): array
{
    return collect(RouteFacade::getRoutes()->getRoutes())
        ->reject(fn (Route $route): bool => in_array('GET', $route->methods(), true) || Str::endsWith($route->uri(), ['export', 'export/pdf']))
        ->filter(function (Route $route) use ($names): bool {
            $middleware = collect($route->gatherMiddleware())->filter(fn (mixed $name): bool => is_string($name));
            $all = $middleware->filter(fn (string $name): bool => Str::startsWith($name, 'permission:'))
                ->map(fn (string $name): string => Str::before(Str::after($name, ':'), ','));
            $any = $middleware->filter(fn (string $name): bool => Str::startsWith($name, 'permission-any:'))
                ->map(fn (string $name): array => explode(',', Str::after($name, ':')));

            return $all->merge($any)->isNotEmpty()
                && $all->diff($names)->isEmpty()
                && $any->every(fn (array $options): bool => array_intersect($options, $names) !== []);
        })
        ->map(fn (Route $route): string => $route->uri())
        ->unique()->sort()->values()->all();
}

test('enam paket bawaan hanya berisi izin yang ada di katalog', function () {
    $this->seed([PermissionSeeder::class, PermissionPresetSeeder::class]);

    $presets = PermissionPreset::query()->with('permissions')->get()->keyBy('code');

    expect($presets->keys()->all())
        ->toEqualCanonicalizing(['finance', 'sales', 'purchasing', 'warehouse', 'hr', 'executive_readonly']);

    foreach ($presets as $code => $preset) {
        expect($preset->is_system)->toBeTrue()
            ->and($preset->company_id)->toBeNull()
            ->and(Str::isUlid($preset->ulid))->toBeTrue()
            ->and($preset->permissions)->not->toBeEmpty()
            ->and($preset->permissions->pluck('name')->all())
            ->toEqualCanonicalizing(PermissionPresetSeeder::permissionNames($code));
    }
});

test('seeder diulang tidak menggandakan paket dan mengembalikan isinya', function () {
    $this->seed([PermissionSeeder::class, PermissionPresetSeeder::class]);
    $snapshot = fn (): array => [
        PermissionPreset::query()->orderBy('id')->get(['id', 'ulid', 'code', 'name', 'description'])->toArray(),
        DB::table('permission_preset_permission')->orderBy('permission_preset_id')->orderBy('permission_id')->get()->all(),
    ];
    $before = $snapshot();
    PermissionPreset::query()->where('code', 'sales')->firstOrFail()->permissions()->detach();

    $this->seed(PermissionPresetSeeder::class);

    expect($snapshot())->toEqual($before);
});

test('tanpa katalog izin seeder tidak membuat paket kosong', function () {
    Permission::query()->delete();

    $this->seed(PermissionPresetSeeder::class);

    expect(PermissionPreset::query()->count())->toBe(0);
});

test('paket bawaan tidak memuat persetujuan, pengesampingan batas, penghapusan, atau izin admin', function (string $code) {
    $sensitive = array_filter(
        PermissionPresetSeeder::permissionNames($code),
        fn (string $name): bool => preg_match(
            '/\.(approve|override|delete|reverse|view_sensitive)|^(permission|user|admin_setting|company|api_key|webhook|system_health|assistant|view_all_branches|view_all_companies)(\.|$)/',
            $name,
        ) === 1,
    );

    expect($sensitive)->toBe([]);
})->with(array_keys(PermissionPresetSeeder::PRESETS));

test('paket eksekutif tidak membuka aksi tulis', function () {
    // Pembatalan surat jalan memeriksa `delivery_order.edit` atau `.dispatch` lagi di dalam aksinya.
    // Simulasi anggaran memakai POST untuk mengirim baris, tetapi hanya membaca data tanpa menulis DB.
    expect(pprsOpenWriteRoutes(PermissionPresetSeeder::permissionNames('executive_readonly')))
        ->toBe([
            'api/budgets/check-commitment',
            'api/delivery-orders/{delivery_order}/cancel',
        ])
        // Pembanding: pemeriksaan di atas memang bisa menemukan route tulis.
        ->and(pprsOpenWriteRoutes(PermissionPresetSeeder::permissionNames('sales')))->toContain('api/sales-orders');
});
