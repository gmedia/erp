<?php

use App\Models\BpjsRateConfig;
use App\Services\Hr\BpjsCalculator;
use Database\Seeders\BpjsRateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class)->group('hr');

/**
 * Tarif seperti yang tersimpan sebelum #1957: satu baris JP bawaan tanpa plafon 2026.
 *
 * @param  array<string, mixed>  $overrides
 */
function bjcLegacyRate(array $overrides = []): BpjsRateConfig
{
    (new BpjsRateSeeder)->run();
    BpjsRateConfig::query()->where('program', 'jp')->where('effective_from', '2026-03-01')->delete();

    $rate = BpjsRateConfig::query()->where('program', 'jp')->sole();
    $rate->update(['effective_to' => null, ...$overrides]);

    return $rate;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function bjcOperatorRate(array $attributes): BpjsRateConfig
{
    return BpjsRateConfig::query()->create([
        'program' => 'jp',
        'name' => 'Jaminan Pensiun (JP)',
        'employer_rate_percent' => '2.0000',
        'employee_rate_percent' => '1.0000',
        'wage_cap' => '11086300.00',
        'employer_is_taxable_object' => false,
        'employee_is_tax_deductible' => true,
        ...$attributes,
    ]);
}

/**
 * Seluruh isi tabel tarif, supaya perubahan sekecil apa pun (termasuk updated_at) terlihat.
 *
 * @return list<array<string, mixed>>
 */
function bjcAllRates(): array
{
    return DB::table('bpjs_rate_configs')->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all();
}

/**
 * Baris JP tanpa kolom identitas dan waktu.
 *
 * @return list<array<string, mixed>>
 */
function bjcPensionRates(): array
{
    return DB::table('bpjs_rate_configs')->where('program', 'jp')->orderBy('effective_from')->get()
        ->map(fn (stdClass $row): array => collect((array) $row)->except(['id', 'ulid', 'created_at', 'updated_at'])->all())
        ->all();
}

function bjcWageBase(string $date): string
{
    $result = app(BpjsCalculator::class)->calculate('15000000', $date, ['jkn' => false, 'jht' => false, 'jkm' => false, 'jkk' => false]);

    return $result['programs'][0]['wage_base'];
}

beforeEach(function () {
    $this->migration = require database_path('migrations/2027_05_27_000100_backfill_bpjs_jp_2026_wage_cap.php');
});

test('tarif JP bawaan yang masih berlaku diakhiri 28 Februari 2026 dan plafon baru ditambahkan', function (?string $effectiveTo) {
    (new BpjsRateSeeder)->run();
    $seeded = bjcPensionRates();
    $old = bjcLegacyRate(['effective_to' => $effectiveTo]);

    expect(bjcWageBase('2026-03-31'))->toBe('10547400.00');

    $this->migration->up();

    $new = BpjsRateConfig::query()->where('program', 'jp')->where('effective_from', '2026-03-01')->sole();

    expect(bjcPensionRates())->toBe($seeded)
        ->and($old->refresh()->effective_to->toDateString())->toBe('2026-02-28')
        ->and($new->ulid)->toMatch('/^[0-9a-z]{26}$/')
        ->and($new->created_at)->not->toBeNull()
        ->and(bjcWageBase('2026-02-28'))->toBe('10547400.00')
        ->and(bjcWageBase('2026-03-01'))->toBe('11086300.00');
})->with([
    'tanpa tanggal akhir' => [null],
    'tanggal akhir setelah Februari 2026' => ['2026-12-31'],
]);

test('migrasi yang dijalankan dua kali tidak mengubah apa pun lagi', function () {
    bjcLegacyRate();
    $this->migration->up();
    $after = bjcAllRates();

    $this->travel(1)->hours();
    $this->migration->up();

    expect(bjcAllRates())->toBe($after)
        ->and(DB::table('activity_log')->where('subject_type', BpjsRateConfig::class)->count())->toBe(1);
});

test('tarif JP yang sudah diubah operator tidak disentuh', function (array $overrides) {
    bjcLegacyRate($overrides);
    $before = bjcAllRates();

    $this->travel(1)->hours();
    $this->migration->up();
    $this->migration->down();

    expect(bjcAllRates())->toBe($before);
})->with([
    'plafon' => [['wage_cap' => '10600000.00']],
    'tanpa plafon' => [['wage_cap' => null]],
    'nama' => [['name' => 'Jaminan Pensiun Karyawan Tetap']],
    'iuran perusahaan' => [['employer_rate_percent' => '2.5000']],
    'iuran karyawan' => [['employee_rate_percent' => '1.5000']],
    'sifat pajak' => [['employee_is_tax_deductible' => false]],
    'mulai berlaku' => [['effective_from' => '2025-03-01']],
    'nonaktif' => [['is_active' => false]],
    'sudah diakhiri lebih awal' => [['effective_to' => '2025-12-31']],
    'sudah diakhiri 28 Februari 2026' => [['effective_to' => '2026-02-28']],
]);

test('tarif JP lain untuk Maret 2026 dan seterusnya membuat migrasi tidak mengubah apa pun', function (array $attributes) {
    bjcLegacyRate();
    bjcOperatorRate($attributes);
    $before = bjcAllRates();

    $this->travel(1)->hours();
    $this->migration->up();
    $this->migration->down();

    expect(bjcAllRates())->toBe($before);
})->with([
    'mulai 1 Maret 2026' => [['effective_from' => '2026-03-01', 'wage_cap' => '11100000.00']],
    'mulai setelah Maret 2026' => [['effective_from' => '2026-04-01']],
    'nonaktif mulai 1 Maret 2026' => [['effective_from' => '2026-03-01', 'is_active' => false]],
    'mulai sebelum Maret 2026 dan masih berlaku' => [['effective_from' => '2026-01-01']],
]);

test('instalasi baru: tabel kosong dibiarkan dan baris dari seeder tidak ikut di-rollback', function () {
    $this->migration->up();
    expect(BpjsRateConfig::query()->count())->toBe(0);

    (new BpjsRateSeeder)->run();
    $seeded = bjcAllRates();

    $this->travel(1)->hours();
    $this->migration->up();
    $this->migration->down();

    expect(bjcAllRates())->toBe($seeded);
});

test('rollback mengembalikan tarif semula, aman diulang, dan migrasi bisa dijalankan lagi', function (?string $effectiveTo) {
    $old = bjcLegacyRate(['effective_to' => $effectiveTo]);
    $before = bjcPensionRates();

    $this->migration->up();
    $migrated = bjcPensionRates();

    $this->migration->down();
    expect(bjcPensionRates())->toBe($before)
        ->and($old->refresh()->effective_to?->toDateString())->toBe($effectiveTo)
        ->and(DB::table('activity_log')->where('subject_type', BpjsRateConfig::class)->count())->toBe(0);

    $this->migration->down();
    expect(bjcPensionRates())->toBe($before);

    $this->migration->up();
    expect(bjcPensionRates())->toBe($migrated);
})->with([
    'tanpa tanggal akhir' => [null],
    'tanggal akhir setelah Februari 2026' => ['2026-12-31'],
]);

test('rollback tidak menyentuh tarif yang diubah operator setelah migrasi', function (string $effectiveFrom, array $changes) {
    bjcLegacyRate();
    $this->migration->up();
    BpjsRateConfig::query()->where('program', 'jp')->where('effective_from', $effectiveFrom)->sole()->update($changes);
    $edited = bjcAllRates();

    $this->travel(1)->hours();
    $this->migration->down();

    expect(bjcAllRates())->toBe($edited);
})->with([
    'plafon baru diubah' => ['2026-03-01', ['wage_cap' => '11200000.00']],
    'plafon baru diberi tanggal akhir' => ['2026-03-01', ['effective_to' => '2027-02-28']],
    'tarif lama diubah' => ['2024-01-01', ['effective_to' => '2026-01-31']],
]);
