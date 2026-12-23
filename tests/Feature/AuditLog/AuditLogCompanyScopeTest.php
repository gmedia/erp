<?php

use App\Actions\AuditLog\IndexAuditLogAction;
use App\Actions\AuditLog\LogCompanyActivityAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\Account;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\BpaRule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Concerns\LogsFinancialActivity;
use App\Models\ConsolidationElimination;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\IntercompanyEliminationRule;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PortalAccount;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTask;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\ActivityBuffer;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('audit-logs');

function alcsLog(string $description, ?Model $subject, ?Model $causer): void
{
    Activity::query()->create([
        'log_name' => 'finance',
        'description' => $description,
        'event' => 'updated',
        'subject_type' => $subject?->getMorphClass(),
        'subject_id' => $subject?->getKey(),
        'causer_type' => $causer?->getMorphClass(),
        'causer_id' => $causer?->getKey(),
    ]);
}

/**
 * Riwayat jurnal yang sudah dihapus, jadi perusahaannya mengikuti pelakunya.
 *
 * @param  array<string, Model|null>  $rows  ringkasan => pelaku (null = proses sistem)
 */
function alcsSeed(array $rows): void
{
    // Factory ikut mencatat aktivitas; sisakan baris uji saja.
    Activity::query()->delete();
    $deleted = (new JournalEntry)->forceFill(['id' => 42]);

    foreach ($rows as $description => $causer) {
        alcsLog($description, $deleted, $causer);
    }
}

function alcsIntercompany(Company $source, Company $target): IntercompanyTransaction
{
    $currency = Currency::query()->firstOrCreate(
        ['code' => 'IDR'],
        ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
    );

    return IntercompanyTransaction::query()->create([
        'transaction_number' => 'IC-2026-' . fake()->unique()->numerify('######'),
        'source_company_id' => $source->id,
        'target_company_id' => $target->id,
        'transaction_type' => IntercompanyTransaction::TYPE_SALE,
        'transaction_date' => '2026-06-15',
        'currency_id' => $currency->id,
        'amount' => '1500000.00',
    ]);
}

/**
 * Data milik $company untuk satu tipe ber-audit.
 *
 * @param  class-string<Model>  $type
 */
function alcsDocument(string $type, Company $company): Model
{
    $owned = ['company_id' => $company->id, 'branch_id' => Branch::factory()->create(['company_id' => $company->id])->id];

    return match ($type) {
        User::class => createCompanyUser($company),
        EmployeeHrProfile::class => EmployeeHrProfile::factory()->create([
            'employee_id' => createCompanyUser($company)->employee->id,
            'company_id' => $company->id,
        ]),
        BomVersion::class => BomVersion::factory()->create(['bom_header_id' => BomHeader::factory()->create($owned)->id]),
        JournalEntryLine::class => JournalEntryLine::factory()->create([
            'journal_entry_id' => JournalEntry::factory()->create(['company_id' => $company->id])->id,
        ]),
        ProjectMember::class, ProjectMilestone::class, ProjectRevenueRecognition::class, ProjectTask::class => $type::factory()->create([
            'project_id' => Project::factory()->create($owned)->id,
        ]),
        IntercompanyTransaction::class => alcsIntercompany($company, Company::factory()->create()),
        BpaRule::class => BpaRule::query()->create([
            ...$owned,
            'name' => 'Tagihan melebihi plafon',
            'event_name' => 'supplier_bill.confirmed',
            'conditions_json' => [],
            'actions_json' => [],
        ]),
        DeliveryOrder::class => DeliveryOrder::query()->create([
            ...$owned,
            'delivery_number' => 'DO-2026-' . fake()->unique()->numerify('######'),
            'sales_order_id' => SalesOrder::factory()->create($owned)->id,
            'customer_id' => Customer::factory()->create($owned)->id,
            'warehouse_id' => Warehouse::factory()->create(['branch_id' => $owned['branch_id']])->id,
            'fiscal_year_id' => FiscalYear::factory()->create()->id,
            'delivery_date' => '2026-06-15',
            'status' => DeliveryOrder::STATUS_DRAFT,
        ]),
        default => $type::factory()->create(
            Schema::hasColumn((new $type)->getTable(), 'branch_id') ? $owned : ['company_id' => $company->id],
        ),
    };
}

/**
 * Perusahaan aktif seperti yang dipasang middleware pada request API.
 */
function alcsActivate(?Company $company): void
{
    request()->attributes->set(CompanyScopeResolver::ATTRIBUTE, $company?->id);
}

/**
 * @return array<string, int|null> ringkasan => company_id yang tersimpan
 */
function alcsRecordedCompanies(): array
{
    return Activity::query()->orderBy('id')->pluck('company_id', 'description')->all();
}

/**
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function alcsListed(string $query = '', array $headers = []): array
{
    return collect(getJson('/api/audit-logs?per_page=100' . $query, $headers)->assertOk()->json('data'))
        ->pluck('description')->sort()->values()->all();
}

/**
 * Kolom ringkasan pada berkas ekspor.
 *
 * @param  array<string, mixed>  $filters
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function alcsExported(array $filters = [], array $headers = []): array
{
    $filename = postJson('/api/audit-logs/export', $filters, $headers)->assertOk()->json('filename');

    return collect(Excel::toArray(null, 'exports/' . $filename, 'public')[0])
        ->skip(1)->pluck(5)->sort()->values()->all();
}

beforeEach(function () {
    Storage::fake('public');

    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = createCompanyUser($this->companyA, ['audit_log', 'audit_log.export']);
    $this->userB = createCompanyUser($this->companyB, ['audit_log', 'audit_log.export']);
});

test('daftar, pencarian, dan ekspor hanya memuat perusahaan aktif', function () {
    alcsSeed(['Jurnal Jakarta' => $this->userA, 'Jurnal Surabaya' => $this->userB]);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['Jurnal Jakarta'])
        ->and(alcsListed('&sort_by=causer_id'))->toBe(['Jurnal Jakarta'])
        ->and(alcsListed('&search=Jurnal'))->toBe(['Jurnal Jakarta'])
        ->and(alcsListed('&search=Surabaya'))->toBe([])
        ->and(alcsListed('&causer_id=' . $this->userB->id))->toBe([])
        ->and(alcsExported())->toBe(['Jurnal Jakarta'])
        ->and(alcsExported(['search' => 'Jurnal']))->toBe(['Jurnal Jakarta']);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Jurnal Surabaya'])
        ->and(alcsExported())->toBe(['Jurnal Surabaya']);
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $auditor = createCompanyUser($this->companyA, ['audit_log', 'audit_log.export', 'view_all_companies']);
    alcsSeed(['Jurnal Jakarta' => $this->userA, 'Jurnal Surabaya' => $this->userB]);
    $companyB = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs($auditor);
    expect(alcsListed())->toBe(['Jurnal Jakarta'])
        ->and(alcsListed(headers: $companyB))->toBe(['Jurnal Surabaya'])
        ->and(alcsExported(headers: $companyB))->toBe(['Jurnal Surabaya']);

    Sanctum::actingAs($this->userA);
    getJson('/api/audit-logs', $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson('/api/audit-logs/export', [], $companyB)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('baris tanpa pengguna milik perusahaan default', function () {
    alcsSeed([
        'Proses terjadwal' => null,
        'Akun sudah dihapus' => tap(User::factory()->create())->delete(),
        'Pelaku bukan akun' => $this->companyB,
        'Jurnal Surabaya' => $this->userB,
    ]);
    $withoutUser = ['Akun sudah dihapus', 'Pelaku bukan akun', 'Proses terjadwal'];

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe($withoutUser)
        ->and(alcsExported())->toBe($withoutUser);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Jurnal Surabaya'])
        ->and(alcsExported())->toBe(['Jurnal Surabaya']);
});

test('pelaku akun portal mengikuti perusahaan akunnya, bukan pengguna yang id-nya sama', function () {
    $portalAccount = PortalAccount::query()->forceCreate([
        'id' => $this->userA->id,
        'company_id' => $this->companyB->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => Customer::factory()->create(['company_id' => $this->companyB->id])->id,
        'name' => 'Toko Sinar Jaya',
        'email' => 'sinar.jaya@example.com',
        'password' => 'kata-sandi-portal-123',
        'is_active' => true,
    ]);
    alcsSeed(['Dokumen lewat portal' => $portalAccount]);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe([]);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Dokumen lewat portal'])
        ->and(alcsExported())->toBe(['Dokumen lewat portal']);
});

test('riwayat di halaman jurnal lengkap walau jurnalnya diubah orang dari perusahaan lain', function () {
    Sanctum::actingAs($this->userA);
    $journal = JournalEntry::factory()->create(['company_id' => $this->companyA->id, 'description' => 'Sewa kantor']);
    Sanctum::actingAs($this->userB);
    $journal->update(['description' => 'Sewa kantor Januari']);

    // Query yang sama dengan JournalEntryAuditHistory.tsx.
    $history = fn (): array => collect(getJson('/api/audit-logs?' . http_build_query([
        'subject_type' => JournalEntry::class,
        'subject_id' => $journal->id,
        'sort_by' => 'created_at',
        'sort_direction' => 'desc',
        'per_page' => 20,
    ]))->assertOk()->json('data'))->map(fn (array $row): array => [$row['event'], $row['causer_id']])->all();

    Sanctum::actingAs($this->userA);
    expect($history())->toBe([['updated', $this->userB->id], ['created', $this->userA->id]]);

    Sanctum::actingAs($this->userB);
    expect($history())->toBe([]);
});

test('riwayat setiap tipe data mengikuti perusahaan datanya, bukan perusahaan pengubahnya', function () {
    $types = IndexAuditLogAction::COMPANY_SUBJECT_TYPES;
    $documents = collect($types)->mapWithKeys(fn (string $type): array => [
        class_basename($type) => [alcsDocument($type, $this->companyA), alcsDocument($type, $this->companyB)],
    ]);
    Activity::query()->delete();

    foreach ($documents as $label => [$jakarta, $surabaya]) {
        alcsLog("{$label} Jakarta", $jakarta, $this->userB);
        alcsLog("{$label} Surabaya", $surabaya, $this->userA);
    }

    $labels = fn (string $city): array => $documents->keys()->map(fn (string $label): string => "{$label} {$city}")->sort()->values()->all();

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe($labels('Jakarta'))
        ->and(alcsListed('&sort_by=causer_id'))->toBe($labels('Jakarta'))
        ->and(alcsListed('&search=Surabaya'))->toBe([])
        ->and(alcsListed('&causer_id=' . $this->userA->id))->toBe([])
        ->and(alcsExported())->toBe($labels('Jakarta'));

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe($labels('Surabaya'))
        ->and(alcsExported())->toBe($labels('Surabaya'));
});

test('data bersama dan baris tanpa data mengikuti perusahaan pelakunya', function () {
    $setting = Setting::factory()->create();
    Activity::query()->delete();

    alcsLog('Pengaturan oleh Jakarta', $setting, $this->userA);
    alcsLog('Pengaturan oleh Surabaya', $setting, $this->userB);
    alcsLog('Tanpa data oleh Surabaya', null, $this->userB);
    alcsLog('Tanpa data dan pelaku', null, null);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['Pengaturan oleh Jakarta', 'Tanpa data dan pelaku'])
        ->and(alcsExported())->toBe(['Pengaturan oleh Jakarta', 'Tanpa data dan pelaku']);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Pengaturan oleh Surabaya', 'Tanpa data oleh Surabaya']);
});

test('transaksi antar perusahaan terlihat dari kedua sisinya saja', function () {
    $toSurabaya = alcsIntercompany($this->companyA, $this->companyB);
    $toMedan = alcsIntercompany($this->companyB, Company::factory()->create());
    Activity::query()->delete();

    alcsLog('Jakarta ke Surabaya', $toSurabaya, $this->userA);
    alcsLog('Surabaya ke Medan', $toMedan, $this->userA);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['Jakarta ke Surabaya']);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Jakarta ke Surabaya', 'Surabaya ke Medan']);
});

test('jurnal lama tanpa company_id milik perusahaan default', function () {
    $legacy = JournalEntry::factory()->create();
    JournalEntry::query()->whereKey($legacy->id)->update(['company_id' => null]);
    Activity::query()->delete();
    alcsLog('Jurnal lama', $legacy, $this->userB);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['Jurnal lama']);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe([]);
});

test('riwayat profil HR ikut pindah bersama karyawannya', function () {
    $employee = createCompanyUser($this->companyA)->employee;
    $profile = EmployeeHrProfile::factory()->create(['employee_id' => $employee->id, 'company_id' => $this->companyA->id]);
    Employment::query()->where('employee_id', $employee->id)->update(['is_current' => false]);
    Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $this->companyB->id, 'branch_id' => null]);
    Activity::query()->delete();
    alcsLog('Profil HR', $profile, $this->userA);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe([]);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['Profil HR']);
});

test('setiap model ber-audit punya aturan perusahaan atau sengaja dipakai bersama', function () {
    $shared = [
        Account::class,
        Company::class,
        ConsolidationElimination::class,
        ConsolidationRun::class,
        FiscalYear::class,
        IntercompanyEliminationRule::class,
        Setting::class,
    ];
    $audited = collect(File::files(app_path('Models')))
        ->map(fn (SplFileInfo $file): string => 'App\\Models\\' . $file->getBasename('.php'))
        ->filter(fn (string $model): bool => in_array(LogsFinancialActivity::class, class_uses_recursive($model), true));

    expect($audited->count())->toBeGreaterThan(40)
        ->and($audited->diff([...IndexAuditLogAction::COMPANY_SUBJECT_TYPES, ...$shared])->values()->all())
        ->toBe([], 'Daftarkan di IndexAuditLogAction::COMPANY_SUBJECT_TYPES, atau di $shared bila berlaku untuk semua perusahaan.');
});

test('baris baru mencatat perusahaan datanya, bukan perusahaan yang sedang aktif', function () {
    $documents = collect(IndexAuditLogAction::COMPANY_SUBJECT_TYPES)
        ->mapWithKeys(fn (string $type): array => [$type => alcsDocument($type, $this->companyB)]);
    Activity::query()->delete();
    alcsActivate($this->companyA);

    foreach ($documents as $type => $document) {
        // Dimuat ulang: relasi induknya belum tentu ikut termuat saat data diubah.
        activity('finance')->performedOn($document->fresh())->log(class_basename($type));
    }

    $expected = $documents->mapWithKeys(fn (Model $document, string $type): array => [
        class_basename($type) => in_array($type, LogCompanyActivityAction::UNRECORDED_SUBJECT_TYPES, true) ? null : $this->companyB->id,
    ])->all();

    expect(alcsRecordedCompanies())->toBe($expected);
});

test('data bersama mencatat perusahaan yang sedang aktif, atau kosong bila tidak ada', function () {
    $setting = Setting::factory()->create();
    Activity::query()->delete();

    alcsActivate($this->companyB);
    activity('finance')->performedOn($setting)->log('Pengaturan di Surabaya');
    activity('finance')->log('Tanpa data di Surabaya');
    alcsActivate(null);
    activity('finance')->performedOn($setting)->log('Pengaturan oleh proses terjadwal');

    expect(alcsRecordedCompanies())->toBe([
        'Pengaturan di Surabaya' => $this->companyB->id,
        'Tanpa data di Surabaya' => $this->companyB->id,
        'Pengaturan oleh proses terjadwal' => null,
    ]);
});

test('perubahan data bersama lewat API tercatat di perusahaan yang dipilih, bukan perusahaan asal pelakunya', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['fiscal_year', 'fiscal_year.create', 'view_all_companies']));
    Activity::query()->delete();

    postJson('/api/fiscal-years', [
        'name' => 'Tahun Buku 2031',
        'start_date' => '2031-01-01',
        'end_date' => '2031-12-31',
        'status' => 'open',
    ], ['X-Company-Id' => (string) $this->companyB->id])->assertCreated();

    expect(alcsRecordedCompanies())->toBe(['created' => $this->companyB->id]);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe(['created']);

    // Request uji berikutnya memakai aplikasi yang sama; perusahaan aktifnya harus dihitung ulang.
    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe([]);
});

test('data berperusahaan yang kolomnya kosong tidak dicatat sebagai milik perusahaan yang sedang aktif', function () {
    $legacy = JournalEntry::factory()->create();
    JournalEntry::query()->whereKey($legacy->id)->update(['company_id' => null]);
    $line = JournalEntryLine::factory()->create(['journal_entry_id' => $legacy->id]);
    Activity::query()->delete();
    alcsActivate($this->companyB);

    activity('finance')->performedOn($legacy->fresh())->log('Jurnal lama');
    activity('finance')->performedOn($line->fresh())->log('Baris jurnal lama');

    expect(alcsRecordedCompanies())->toBe(['Jurnal lama' => null, 'Baris jurnal lama' => null]);

    Sanctum::actingAs($this->userB);
    expect(alcsListed())->toBe([]);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['Baris jurnal lama', 'Jurnal lama']);
});

test('riwayat data yang sudah dihapus tetap milik perusahaan datanya', function () {
    $journal = JournalEntry::factory()->create(['company_id' => $this->companyA->id, 'status' => 'draft']);
    Activity::query()->delete();

    Sanctum::actingAs($this->userB);
    $journal->delete();

    expect(alcsListed())->toBe([]);

    Sanctum::actingAs($this->userA);
    expect(alcsListed())->toBe(['deleted'])
        ->and(alcsExported())->toBe(['deleted']);
});

test('mode buffer juga mencatat perusahaan', function () {
    $journal = JournalEntry::factory()->create(['company_id' => $this->companyB->id]);
    Activity::query()->delete();
    config(['activitylog.buffer.enabled' => true]);

    activity('finance')->performedOn($journal)->log('Jurnal lewat buffer');
    expect(alcsRecordedCompanies())->toBe([]);
    app(ActivityBuffer::class)->flush();

    expect(alcsRecordedCompanies())->toBe(['Jurnal lewat buffer' => $this->companyB->id]);
});

test('halaman menggabungkan baris yang mencatat perusahaan dan baris lama tanpa mengubah urutan', function () {
    Activity::query()->delete();
    $expected = [];

    // Berselang-seling: ganjil mencatat perusahaan, genap baris lama yang mengikuti pelakunya. Dua baris sewaktu.
    foreach (range(1, 9) as $number) {
        foreach ([[$this->companyA, $this->userA, 'Jakarta'], [$this->companyB, $this->userB, 'Surabaya']] as [$company, $user, $city]) {
            Activity::query()->create([
                'log_name' => 'finance',
                'description' => "{$city} {$number}",
                'event' => 'updated',
                'company_id' => $number % 2 === 1 ? $company->id : null,
                'causer_type' => User::class,
                'causer_id' => $user->id,
                'created_at' => now()->subDay()->addMinutes(intdiv($number, 2)),
            ]);
        }
        array_unshift($expected, "Jakarta {$number}");
    }

    Sanctum::actingAs($this->userA);
    $page = fn (int $page, string $query = ''): array => getJson("/api/audit-logs?per_page=4&page={$page}{$query}")
        ->assertOk()->assertJsonPath('meta.total', 9)->assertJsonPath('meta.last_page', 3)->json('data.*.description');

    expect([...$page(1), ...$page(2), ...$page(3)])->toBe($expected)
        ->and($page(4))->toBe([])
        ->and([...$page(1, '&sort_direction=asc'), ...$page(2, '&sort_direction=asc'), ...$page(3, '&sort_direction=asc')])
        ->toBe(array_reverse($expected));

    $filename = postJson('/api/audit-logs/export')->assertOk()->json('filename');
    expect(array_column(array_slice(Excel::toArray(null, 'exports/' . $filename, 'public')[0], 1), 5))->toBe($expected);
});

test('migrasi mengisi baris lama hanya dari data yang masih ada dan mencatat perusahaannya', function () {
    $migration = require database_path('migrations/2027_05_28_000100_add_company_id_to_activity_log_table.php');
    $constants = (new ReflectionClass($migration))->getConstants();
    $backfilled = [...array_keys($constants['OWNER_TABLES']), ...array_keys($constants['CHILD_TABLES'])];
    $documents = collect([...$backfilled, ...LogCompanyActivityAction::UNRECORDED_SUBJECT_TYPES])
        ->mapWithKeys(fn (string $type): array => [$type => alcsDocument($type, $this->companyB)]);
    $withoutCompany = JournalEntry::factory()->create();
    JournalEntry::query()->whereKey($withoutCompany->id)->update(['company_id' => null]);
    Activity::query()->delete();

    // Pelakunya sengaja dari perusahaan lain: perusahaan pelaku bukan bukti kepemilikan.
    foreach ($documents as $type => $document) {
        alcsLog(class_basename($type), $document, $this->userA);
    }
    alcsLog('Jurnal tanpa perusahaan', $withoutCompany, $this->userA);
    alcsLog('Jurnal sudah dihapus', (new JournalEntry)->forceFill(['id' => 999_999_999]), $this->userA);
    alcsLog('Pengaturan', Setting::factory()->create(), $this->userA);
    alcsLog('Tanpa data', null, $this->userA);
    Activity::query()->where('description', 'created')->delete();
    alcsLog('Sudah tercatat', $documents[JournalEntry::class], $this->userA);
    Activity::query()->where('description', 'Sudah tercatat')->update(['company_id' => $this->companyA->id]);

    // Kolom, indeks, dan FK sudah ada, jadi hanya pengisiannya yang berjalan (tanpa DDL).
    $migration->up();
    $recorded = alcsRecordedCompanies();
    $migration->up();

    expect($recorded)->toBe([
        ...collect($backfilled)->mapWithKeys(fn (string $type): array => [class_basename($type) => $this->companyB->id])->all(),
        ...collect(LogCompanyActivityAction::UNRECORDED_SUBJECT_TYPES)->mapWithKeys(fn (string $type): array => [class_basename($type) => null])->all(),
        'Jurnal tanpa perusahaan' => null,
        'Jurnal sudah dihapus' => null,
        'Pengaturan' => null,
        'Tanpa data' => null,
        'Sudah tercatat' => $this->companyA->id,
    ])->and(alcsRecordedCompanies())->toBe($recorded);
});
