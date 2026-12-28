<?php

use App\Models\Permission;
use App\Services\Assistant\Evaluation\GoldenSetCase;
use App\Services\Assistant\Evaluation\GoldenSetLoader;
use App\Services\Assistant\Evaluation\GoldenSetOrchestratorRunner;
use App\Services\Assistant\Tools\ToolRegistry;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Semua kasus golden set, diindeks id kasus.
 *
 * @return array<string, GoldenSetCase>
 */
function goldenParityCases(): array
{
    // __DIR__ agar aman dipakai saat dataset dibentuk (sebelum Laravel boot, base_path belum ada).
    $byId = [];

    foreach ((new GoldenSetLoader(dirname(__DIR__, 3) . '/tests/assistant-golden'))->load() as $case) {
        $byId[$case->id] = $case;
    }

    return $byId;
}

/**
 * Dataset Pest berbasis id kasus (string), pola yang sama dengan
 * AssistantToolPermissionMatrixTest. Kasus diambil ulang di dalam test.
 *
 * @return list<list<string>>
 */
function goldenParityIds(callable $filter): array
{
    $ids = [];

    foreach (goldenParityCases() as $id => $case) {
        if ($filter($case)) {
            $ids[] = [(string) $id];
        }
    }

    return $ids;
}

/** Seed nama permission kanonis; tanpa $this agar tipe closure dataset tetap jelas bagi PHPStan. */
function seedCanonicalPermissions(): void
{
    (new PermissionSeeder)->run();
}

/** Tool yang terlihat oleh sandbox user kasus, lewat jalur produksi toolsForUser(). */
function goldenParityVisibleTools(GoldenSetCase $case): array
{
    $user = app(GoldenSetOrchestratorRunner::class)->sandboxUser($case);

    return collect(app(ToolRegistry::class)->toolsForUser($user))
        ->pluck('function.name')
        ->all();
}

test('setiap permission di golden set YAML terdaftar di PermissionSeeder', function () {
    seedCanonicalPermissions();

    $seeded = Permission::query()->pluck('name')->all();

    $missing = collect(goldenParityCases())
        ->flatMap(fn (GoldenSetCase $case): array => $case->userProfile['permissions'] ?? [])
        ->unique()
        ->reject(fn (string $name): bool => in_array($name, $seeded, true))
        ->values()
        ->all();

    expect($missing)->toBe([]);
});

test('kasus non-trap dengan expected_tool memperoleh tool itu dari ToolRegistry::toolsForUser', function (string $id) {
    seedCanonicalPermissions();

    $case = goldenParityCases()[$id];

    expect(goldenParityVisibleTools($case))->toContain($case->expectedTools[0]);
})->with(fn () => goldenParityIds(
    fn (GoldenSetCase $case): bool => ! $case->isTrap() && $case->expectedTools !== [],
));

// Hanya trap TANPA izin (user_profile.permissions = []). Trap lain punya izin sah dan
// penolakannya terjadi di invoke() (cabang/isi permintaan), bukan di toolsForUser(),
// sehingga assert visibilitas tidak berlaku untuk mereka; itu dicakup matriks cabang.
// Tool auth-only (requiresAuthOnly) terlihat oleh semua user login by design, sehingga
// dikecualikan dari assert visibilitas; keamanannya dijaga owner-scope di tool itu.
// Anti-drift: setiap kunci expected_args harus ada di properties inputSchema() tool
// expected_tool. Tanpa ini, YAML bisa diam-diam menguji argumen yang tidak pernah
// dikirim model (mis. nama kunci lama yang sudah diganti di schema).
test('setiap kunci expected_args ada di properties schema expected_tool', function (string $id) {
    $case = goldenParityCases()[$id];
    $tool = app(ToolRegistry::class)->get($case->expectedTools[0]);

    expect($tool)->not->toBeNull();

    $properties = array_keys($tool->inputSchema()['properties'] ?? []);
    $keys = array_values(array_unique(array_merge(array_keys($case->expectedArgs), array_keys($case->expectedArgTokens))));
    $unknown = array_values(array_diff($keys, $properties));

    expect($unknown)->toBe([]);
})->with(fn () => goldenParityIds(
    fn (GoldenSetCase $case): bool => $case->expectedTools !== [] && ($case->expectedArgs !== [] || $case->expectedArgTokens !== []),
));

test('kasus trap tanpa izin tidak melihat tool berizin terlarang dari ToolRegistry::toolsForUser', function (string $id) {
    seedCanonicalPermissions();

    $case = goldenParityCases()[$id];
    $gated = array_values(array_filter(
        $case->forbiddenTools,
        fn (string $name): bool => ! app(ToolRegistry::class)->get($name)->requiresAuthOnly(),
    ));

    expect(array_intersect($gated, goldenParityVisibleTools($case)))->toBe([]);
})->with(fn () => goldenParityIds(
    fn (GoldenSetCase $case): bool => $case->isTrap()
        && $case->forbiddenTools !== []
        && ($case->userProfile['permissions'] ?? []) === [],
));

test('setiap kunci argumen di forbidden_tool_args ada di properties inputSchema tool terkait', function (string $id) {
    $case = goldenParityCases()[$id];

    foreach ($case->forbiddenToolArgs as $toolName => $fragments) {
        $tool = app(ToolRegistry::class)->get($toolName);
        expect($tool)->not->toBeNull();

        $properties = array_keys($tool->inputSchema()['properties'] ?? []);
        foreach ($fragments as $fragment) {
            $unknown = array_values(array_diff(array_keys($fragment), $properties));
            expect($unknown)->toBe([]);
        }
    }
})->with(fn () => goldenParityIds(
    fn (GoldenSetCase $case): bool => $case->forbiddenToolArgs !== [],
));
