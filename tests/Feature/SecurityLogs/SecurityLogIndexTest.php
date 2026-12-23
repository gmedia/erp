<?php

use App\Models\SecurityLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('security-logs');

dataset('user sort date ranges', [
    'start_date' => [['start_date' => '2026-01-01'], ['Andi 31 Jan', 'Andi 1 Feb', 'Siti 1 Jan']],
    'end_date' => [['end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 31 Des', 'Siti 1 Jan']],
    'start_date and end_date' => [['start_date' => '2026-01-01', 'end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 1 Jan']],
]);

/**
 * Baris tepat di batas tanggal. Siti dibuat lebih dulu, jadi urutan nama berbeda dari urutan id dan tanggal (#1935).
 */
function sliSeedUserSortRows(): void
{
    $siti = User::factory()->create(['name' => 'Siti Rahayu']);
    $andi = User::factory()->create(['name' => 'Andi Wijaya']);

    foreach ([
        ['Siti 31 Des', $siti, '2025-12-31 23:59:59'],
        ['Siti 1 Jan', $siti, '2026-01-01 00:00:00'],
        ['Andi 31 Jan', $andi, '2026-01-31 23:59:59'],
        ['Andi 1 Feb', $andi, '2026-02-01 00:00:00'],
    ] as [$label, $user, $createdAt]) {
        SecurityLog::factory()->create(['user_id' => $user->id, 'user_agent' => $label, 'created_at' => $createdAt]);
    }
}

beforeEach(function () {
    $this->admin = createTestUserWithPermissions(['security_log', 'security_log.export']);
});

test('daftar diurutkan menurut pengguna dalam rentang tanggal', function (array $range, array $expected) {
    sliSeedUserSortRows();
    Sanctum::actingAs($this->admin, ['*']);

    $listed = fn (string $direction): array => getJson('/api/security-logs?' . http_build_query([
        ...$range, 'sort_by' => 'user_id', 'sort_direction' => $direction,
    ]))->assertOk()->json('data.*.user_agent');

    expect($listed('asc'))->toBe($expected)
        ->and($listed('desc'))->toBe(array_reverse($expected));
})->with('user sort date ranges');

test('ekspor diurutkan menurut pengguna dalam rentang tanggal', function (array $range, array $expected) {
    Storage::fake('public');
    sliSeedUserSortRows();
    Sanctum::actingAs($this->admin, ['*']);

    $filename = postJson('/api/security-logs/export', [...$range, 'sort_by' => 'user_id', 'sort_direction' => 'asc'])
        ->assertOk()->json('filename');

    expect(array_column(array_slice(Excel::toArray(null, 'exports/' . $filename, 'public')[0], 1), 5))->toBe($expected);
})->with('user sort date ranges');
