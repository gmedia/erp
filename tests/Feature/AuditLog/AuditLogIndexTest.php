<?php

use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('audit-logs');

dataset('user sort date ranges', [
    'start_date' => [['start_date' => '2026-01-01'], ['Andi 31 Jan', 'Andi 1 Feb', 'Siti 1 Jan']],
    'end_date' => [['end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 31 Des', 'Siti 1 Jan']],
    'start_date and end_date' => [['start_date' => '2026-01-01', 'end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 1 Jan']],
]);

/**
 * Baris tepat di batas tanggal. Siti dibuat lebih dulu, jadi urutan nama berbeda dari urutan id dan tanggal (#1935).
 */
function aliSeedUserSortRows(): void
{
    $siti = User::factory()->create(['name' => 'Siti Rahayu']);
    $andi = User::factory()->create(['name' => 'Andi Wijaya']);
    // Factory ikut mencatat aktivitas; sisakan baris uji saja.
    Activity::query()->delete();

    foreach ([
        ['Siti 31 Des', $siti, '2025-12-31 23:59:59'],
        ['Siti 1 Jan', $siti, '2026-01-01 00:00:00'],
        ['Andi 31 Jan', $andi, '2026-01-31 23:59:59'],
        ['Andi 1 Feb', $andi, '2026-02-01 00:00:00'],
    ] as [$label, $user, $createdAt]) {
        Activity::query()->create([
            'log_name' => 'finance',
            'description' => $label,
            'event' => 'updated',
            'causer_type' => User::class,
            'causer_id' => $user->id,
            'created_at' => $createdAt,
        ]);
    }
}

beforeEach(function () {
    $this->admin = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $this->admin->id]);
    $employee->permissions()->sync([
        Permission::firstOrCreate(['name' => 'audit_log'], ['display_name' => 'Audit Log'])->id,
        Permission::firstOrCreate(['name' => 'audit_log.export'], ['display_name' => 'Export Audit Log'])->id,
    ]);
});

it('lists activities with attribute changes for an authorized user', function () {
    Activity::query()->create([
        'log_name' => 'finance',
        'description' => 'updated',
        'subject_type' => 'App\\Models\\JournalEntry',
        'subject_id' => 42,
        'causer_type' => User::class,
        'causer_id' => $this->admin->id,
        'event' => 'updated',
        'attribute_changes' => ['attributes' => ['status' => 'posted'], 'old' => ['status' => 'draft']],
    ]);

    Sanctum::actingAs($this->admin, ['*']);

    getJson('/api/audit-logs')
        ->assertOk()
        ->assertJsonPath('data.0.event', 'updated')
        ->assertJsonPath('data.0.subject_id', 42)
        ->assertJsonPath('data.0.attribute_changes.old.status', 'draft')
        ->assertJsonPath('data.0.attribute_changes.attributes.status', 'posted');
});

it('filters activities by a fully qualified subject type', function () {
    Activity::query()->create([
        'log_name' => 'finance',
        'description' => 'updated',
        'subject_type' => JournalEntry::class,
        'subject_id' => 7,
        'event' => 'updated',
    ]);
    Activity::query()->create([
        'log_name' => 'finance',
        'description' => 'updated',
        'subject_type' => CustomerInvoice::class,
        'subject_id' => 8,
        'event' => 'updated',
    ]);

    Sanctum::actingAs($this->admin, ['*']);

    getJson('/api/audit-logs?subject_type=' . urlencode(JournalEntry::class))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subject_id', 7);
});

it('filters activities by event', function () {
    Activity::query()->create(['log_name' => 'finance', 'description' => 'created', 'event' => 'created']);
    Activity::query()->create(['log_name' => 'finance', 'description' => 'deleted', 'event' => 'deleted']);

    Sanctum::actingAs($this->admin, ['*']);

    getJson('/api/audit-logs?event=deleted')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.event', 'deleted');
});

it('rejects an event value outside created, updated and deleted', function () {
    Sanctum::actingAs($this->admin, ['*']);

    getJson('/api/audit-logs?event=login_success')->assertUnprocessable();
});

it('returns an export url for an authorized user', function () {
    Activity::query()->create(['log_name' => 'finance', 'description' => 'created', 'event' => 'created']);

    Sanctum::actingAs($this->admin, ['*']);

    postJson('/api/audit-logs/export', [])
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);
});

it('sorts the list by user within a date range', function (array $range, array $expected) {
    aliSeedUserSortRows();
    Sanctum::actingAs($this->admin, ['*']);

    $listed = fn (string $direction): array => getJson('/api/audit-logs?' . http_build_query([
        ...$range, 'sort_by' => 'causer_id', 'sort_direction' => $direction,
    ]))->assertOk()->json('data.*.description');

    expect($listed('asc'))->toBe($expected)
        ->and($listed('desc'))->toBe(array_reverse($expected));
})->with('user sort date ranges');

it('sorts the export by user within a date range', function (array $range, array $expected) {
    Storage::fake('public');
    aliSeedUserSortRows();
    Sanctum::actingAs($this->admin, ['*']);

    $filename = postJson('/api/audit-logs/export', [...$range, 'sort_by' => 'causer_id', 'sort_direction' => 'asc'])
        ->assertOk()->json('filename');

    expect(array_column(array_slice(Excel::toArray(null, 'exports/' . $filename, 'public')[0], 1), 5))->toBe($expected);
})->with('user sort date ranges');

it('forbids access without the audit_log permission', function () {
    $outsider = User::factory()->create();
    Sanctum::actingAs($outsider, ['*']);

    getJson('/api/audit-logs')->assertForbidden();
});
