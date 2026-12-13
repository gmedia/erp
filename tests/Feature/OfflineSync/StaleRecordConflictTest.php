<?php

use App\Models\Branch;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('offline-sync');

/*
 * Konflik versi optimistik (T5C2-PR1, #1368), diuji lewat PUT /api/branches/{branch}.
 * Branch dipakai sebagai titik integrasi representatif; rollout ke modul lain di PR2/PR3.
 */

beforeEach(function () {
    Sanctum::actingAs(createTestUserWithPermissions(['branch', 'branch.edit']));
});

test('update succeeds when expected_updated_at matches the current record', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Lama']);
    $branch->refresh();

    putJson("/api/branches/{$branch->id}", [
        'name' => 'Cabang Baru',
        StaleRecordGuard::FIELD => $branch->updated_at->toIso8601String(),
    ])->assertOk();

    expect($branch->fresh()->name)->toBe('Cabang Baru');
});

test('update is rejected with stale_record.conflict when the record changed since the client loaded it', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Asli']);
    $seenAt = $branch->fresh()->updated_at->copy();

    // Perubahan dari pengguna lain setelah klien memuat record.
    $branch->forceFill(['name' => 'Diubah Orang Lain', 'updated_at' => $seenAt->copy()->addMinute()])->saveQuietly();

    putJson("/api/branches/{$branch->id}", [
        'name' => 'Ubahan Klien',
        StaleRecordGuard::FIELD => $seenAt->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'stale_record.conflict');

    // Payload klien tidak boleh menimpa perubahan orang lain.
    expect($branch->fresh()->name)->toBe('Diubah Orang Lain');
});

test('update without expected_updated_at keeps the legacy last-write-wins behaviour', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Lama']);

    putJson("/api/branches/{$branch->id}", ['name' => 'Tanpa Versi'])->assertOk();

    expect($branch->fresh()->name)->toBe('Tanpa Versi');
});

test('two sequential writes with the same expected_updated_at: the second is rejected with 409', function () {
    $branch = Branch::factory()->create(['name' => 'Awal']);
    $seenAt = $branch->fresh()->updated_at->toIso8601String();

    putJson("/api/branches/{$branch->id}", ['name' => 'Penulis Pertama', StaleRecordGuard::FIELD => $seenAt])
        ->assertOk();

    // Penulis kedua membawa versi yang sama (sudah basi karena penulis pertama sudah menulis).
    putJson("/api/branches/{$branch->id}", ['name' => 'Penulis Kedua', StaleRecordGuard::FIELD => $seenAt])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'stale_record.conflict');

    expect($branch->fresh()->name)->toBe('Penulis Pertama');
});

test('expected_updated_at is never written as a column value', function () {
    $branch = Branch::factory()->create();
    $branch->refresh();

    putJson("/api/branches/{$branch->id}", [
        'name' => 'Aman',
        StaleRecordGuard::FIELD => $branch->updated_at->toIso8601String(),
    ])->assertOk();

    expect($branch->fresh()->getAttributes())->not->toHaveKey(StaleRecordGuard::FIELD);
});
