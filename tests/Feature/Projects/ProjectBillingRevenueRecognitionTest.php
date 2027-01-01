<?php

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('projects');

// Pembatalan invoice memposting jurnal pembalik bertanggal now(); patok ke 2026 agar tetap di COA 2026 fixtur.
beforeEach(fn () => Carbon::setTestNow('2026-06-15 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

afterAll(fn () => RefreshDatabaseState::$migrated = false);

const PB_MIGRATION = '2026_12_30_000065_create_project_revenue_recognitions_table';

const PB_UNDO_PERMISSIONS = ['project', 'project.bill', 'customer_invoice', 'customer_invoice.edit', 'customer_invoice.delete'];

beforeEach(function () {
    $this->seed(CoaSeeder::class);
    $this->seed(CurrencySeeder::class);

    $this->branch = Branch::factory()->create();
    $this->customer = Customer::factory()->create();
    $this->project = Project::factory()->create([
        'branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id,
        'billing_type' => 'time_and_material',
        'contract_value' => '100000000.00',
        'budget_amount' => '80000000.00',
    ]);
});

function pbAccount(string $code): Account
{
    return Account::query()
        ->where('coa_version_id', CoaVersion::query()->where('name', 'COA 2026 Enhanced')->value('id'))
        ->where('code', $code)
        ->firstOrFail();
}

/**
 * @param  list<string>  $permissions
 */
function pbUser(Branch $branch, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * Grup pajak aktif dengan satu aturan PPN keluaran (tarif data uji, bukan konstanta produksi).
 */
function pbVatRule(Branch $branch, string $rate = '11.0000'): TaxRule
{
    $group = TaxGroup::factory()->create(['company_id' => $branch->company_id, 'tax_category' => 'vat', 'is_active' => true]);

    return TaxRule::factory()->create([
        'company_id' => $branch->company_id,
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => $rate,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => false,
        'account_id' => pbAccount('21250')->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ]);
}

/**
 * @param  list<array{hours: string, rate: string, billable?: bool, work_date?: string}>  $rows
 * @return list<ProjectTimesheetEntry>
 */
function pbTimesheet(Project $project, array $rows, string $status = ProjectTimesheet::STATUS_APPROVED): array
{
    static $week = 0;
    $week++;
    $start = date('Y-m-d', strtotime('2026-01-05 +' . ($week * 7) . ' days'));

    $sheet = ProjectTimesheet::factory()->create([
        'branch_id' => $project->branch_id,
        'company_id' => $project->company_id,
        'status' => $status,
        'week_start_date' => $start,
        'week_end_date' => date('Y-m-d', strtotime($start . ' +6 days')),
    ]);

    return array_map(fn (array $row): ProjectTimesheetEntry => ProjectTimesheetEntry::query()->create([
        'project_timesheet_id' => $sheet->id,
        'project_id' => $project->id,
        'work_date' => $row['work_date'] ?? $start,
        'hours' => $row['hours'],
        'is_billable' => $row['billable'] ?? true,
        'hourly_bill_rate' => $row['rate'],
        'billable_amount' => ($row['billable'] ?? true) ? bcmul($row['hours'], $row['rate'], 2) : '0.00',
    ]), $rows);
}

/**
 * Biaya aktual proyek lewat jurnal posted bertag (sumber tunggal profitabilitas).
 */
function pbPostCost(Project $project, string $amount, string $date = '2026-03-10'): void
{
    app(CreateJournalEntryAction::class)->execute([
        'entry_date' => $date,
        'description' => 'Biaya proyek',
        'status' => 'posted',
        'branch_id' => $project->branch_id,
        'lines' => [
            ['account_id' => pbAccount('52000')->id, 'debit' => $amount, 'credit' => '0.00', 'project_id' => $project->id],
            ['account_id' => pbAccount('11110')->id, 'debit' => '0.00', 'credit' => $amount],
        ],
    ]);
}

/**
 * Memposting faktur penagihan (status `sent`) agar dihitung sebagai penagihan kumulatif PSAK 72.
 */
function pbPostInvoice(int $invoiceId): void
{
    CustomerInvoice::query()->whereKey($invoiceId)->update(['status' => 'sent']);
}

/**
 * Menagih jam proyek lewat API: baris yang disebut saja, atau semua yang belum ditagih.
 *
 * @param  list<ProjectTimesheetEntry>  $entries
 */
function pbBillHours(Project $project, array $entries = []): CustomerInvoice
{
    $payload = ['invoice_date' => '2026-03-15'];

    if ($entries !== []) {
        $payload['entry_ids'] = array_column($entries, 'id');
    }

    return CustomerInvoice::query()->findOrFail(
        postJson("/api/projects/{$project->ulid}/bill", $payload)->assertCreated()->json('data.id'),
    );
}

/**
 * Hapus faktur, atau ubah statusnya menjadi cancelled/void.
 */
function pbUndoInvoice(CustomerInvoice $invoice, string $action): TestResponse
{
    return $action === 'delete'
        ? deleteJson("/api/customer-invoices/{$invoice->ulid}")
        : putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => $action]);
}

/**
 * @param  list<ProjectTimesheetEntry>  $entries
 * @return list<int|null> Faktur penagih tiap baris jam
 */
function pbBilledBy(array $entries): array
{
    return array_map(fn (ProjectTimesheetEntry $entry): ?int => $entry->refresh()->customer_invoice_id, $entries);
}

function pbLine(JournalEntry $journal, string $code): ?object
{
    return $journal->lines->firstWhere('account_id', pbAccount($code)->id);
}

// --- Migrasi 000065 --------------------------------------------------------
test('migrasi 000065 down() aman InnoDB lalu up() ulang idempoten dengan unik komposit', function () {
    $migration = require database_path('migrations/' . PB_MIGRATION . '.php');

    try {
        expect(Schema::hasTable('project_revenue_recognitions'))->toBeTrue();

        $migration->down();
        expect(Schema::hasTable('project_revenue_recognitions'))->toBeFalse();
        $migration->down();

        $migration->up();
        $migration->up();

        expect(Schema::hasTable('project_revenue_recognitions'))->toBeTrue()
            ->and(collect(Schema::getIndexes('project_revenue_recognitions'))->firstWhere('name', 'project_rev_rec_project_period_unique'))->not->toBeNull();
    } finally {
        if (! Schema::hasTable('project_revenue_recognitions')) {
            $migration->up();
        }
        RefreshDatabaseState::$migrated = false;
    }
});

test('proyek dengan pengakuan pendapatan tidak dapat dihapus (restrictOnDelete)', function () {
    ProjectRevenueRecognition::factory()->create(['project_id' => $this->project->id]);

    expect(fn () => $this->project->delete())->toThrow(QueryException::class);
});

// --- Penagihan T&M ---------------------------------------------------------
test('penagihan T&M menagih hanya jam billable dari timesheet approved dan menautkan faktur', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $billed = pbTimesheet($this->project, [
        ['hours' => '8.00', 'rate' => '250000.00'],
        ['hours' => '4.00', 'rate' => '250000.00'],
        ['hours' => '2.00', 'rate' => '250000.00', 'billable' => false],
    ]);
    $draft = pbTimesheet($this->project, [['hours' => '5.00', 'rate' => '250000.00']], ProjectTimesheet::STATUS_DRAFT);

    $response = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated();

    $invoice = CustomerInvoice::query()->with('items')->findOrFail($response->json('data.id'));

    expect($invoice->customer_id)->toBe($this->customer->id)
        ->and($invoice->branch_id)->toBe($this->branch->id)
        ->and($invoice->company_id)->toBe($this->branch->company_id)
        ->and($invoice->status)->toBe('draft')
        ->and($invoice->invoice_number)->toStartWith('INV-2026-')
        ->and((string) $invoice->subtotal)->toBe('3000000.00')
        ->and($invoice->items)->toHaveCount(1)
        ->and((string) $invoice->items->first()->quantity)->toBe('12.00')
        ->and($billed[0]->fresh()->customer_invoice_id)->toBe($invoice->id)
        ->and($billed[1]->fresh()->customer_invoice_id)->toBe($invoice->id)
        ->and($billed[2]->fresh()->customer_invoice_id)->toBeNull()
        ->and($draft[0]->fresh()->customer_invoice_id)->toBeNull();
});

test('penagihan T&M dua kali tidak pernah double-bill: panggilan kedua 422 dan satu faktur', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    pbTimesheet($this->project, [['hours' => '8.00', 'rate' => '100000.00']]);

    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated();
    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'projects.nothing_to_bill');

    expect(CustomerInvoice::query()->count())->toBe(1);
});

test('filter rentang tanggal dan entry_ids membatasi jam yang ditagih', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $entries = pbTimesheet($this->project, [
        ['hours' => '1.00', 'rate' => '100000.00', 'work_date' => '2026-02-02'],
        ['hours' => '2.00', 'rate' => '100000.00', 'work_date' => '2026-03-02'],
        ['hours' => '3.00', 'rate' => '100000.00', 'work_date' => '2026-04-02'],
    ]);

    postJson("/api/projects/{$this->project->ulid}/bill", [
        'invoice_date' => '2026-03-15',
        'date_from' => '2026-03-01',
        'date_to' => '2026-03-31',
    ])->assertCreated()->assertJsonPath('data.subtotal', '200000.00');

    postJson("/api/projects/{$this->project->ulid}/bill", [
        'invoice_date' => '2026-03-15',
        'entry_ids' => [$entries[2]->id],
    ])->assertCreated()->assertJsonPath('data.subtotal', '300000.00');

    expect($entries[0]->fresh()->customer_invoice_id)->toBeNull();
});

test('paritas pajak: tax_percent baris sama dengan tarif PPN keluaran dan document_tax_lines cocok dengan total', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $rule = pbVatRule($this->branch, '11.0000');
    pbTimesheet($this->project, [
        ['hours' => '7.00', 'rate' => '333333.33'],
        ['hours' => '3.00', 'rate' => '123456.78'],
    ]);

    $id = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15', 'tax_group_id' => $rule->tax_group_id])
        ->assertCreated()->json('data.id');

    $invoice = CustomerInvoice::query()->with(['items', 'taxDocumentLines'])->findOrFail($id);
    $taxLines = $invoice->taxDocumentLines;
    $lineTaxSum = '0.00';
    foreach ($taxLines as $line) {
        $lineTaxSum = bcadd($lineTaxSum, (string) $line->tax_amount, 2);
    }
    $itemSum = '0.00';
    foreach ($invoice->items as $item) {
        $itemSum = bcadd($itemSum, (string) $item->line_total, 2);
    }

    expect($invoice->items->every(fn ($item): bool => bccomp((string) $item->tax_percent, '11.00', 2) === 0))->toBeTrue()
        ->and($taxLines)->toHaveCount($invoice->items->count())
        ->and($lineTaxSum)->toBe(bcadd((string) $invoice->tax_amount, '0', 2))
        ->and(bccomp((string) $invoice->tax_amount, '0', 2))->toBe(1)
        ->and(bcadd((string) $invoice->subtotal, (string) $invoice->tax_amount, 2))->toBe((string) $invoice->grand_total)
        ->and($itemSum)->toBe((string) $invoice->grand_total)
        ->and((string) $invoice->amount_due)->toBe('0.00');
});

test('tanpa grup pajak aktif faktur tidak membawa PPN', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);

    $response = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated();

    expect($response->json('data.tax_amount'))->toBe('0.00')
        ->and($response->json('data.grand_total'))->toBe('200000.00')
        ->and($response->json('data.items.0.tax_percent'))->toBe('0.00');
});

test('proyek tanpa pelanggan ditolak 422', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $this->project->forceFill(['customer_id' => null])->save();
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);

    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.customer_required');

    expect(CustomerInvoice::query()->count())->toBe(0);
});

// --- Faktur T&M yang batal selagi draf (#2059) -----------------------------
test('faktur T&M yang batal selagi draf melepas jamnya sehingga bisa ditagih lagi', function (string $action) {
    Sanctum::actingAs(pbUser($this->branch, PB_UNDO_PERMISSIONS), ['*']);
    $entries = pbTimesheet($this->project, [
        ['hours' => '8.00', 'rate' => '250000.00'],
        ['hours' => '4.00', 'rate' => '250000.00'],
        ['hours' => '2.00', 'rate' => '250000.00'],
    ]);
    $draft = pbBillHours($this->project, [$entries[0], $entries[1]]);
    $other = pbBillHours($this->project, [$entries[2]]);

    expect(pbBilledBy($entries))->toBe([$draft->id, $draft->id, $other->id]);

    pbUndoInvoice($draft, $action)->assertSuccessful();

    // Hanya jam milik faktur yang batal yang lepas; jam di faktur lain tetap tertagih.
    expect(pbBilledBy($entries))->toBe([null, null, $other->id]);

    $replacement = pbBillHours($this->project);

    expect((string) $replacement->subtotal)->toBe('3000000.00')
        ->and(pbBilledBy($entries))->toBe([$replacement->id, $replacement->id, $other->id]);

    // Permintaan yang terulang untuk faktur lama tidak melepas jam yang sudah ditagih faktur penggantinya.
    pbUndoInvoice($draft, $action);

    expect(pbBilledBy($entries))->toBe([$replacement->id, $replacement->id, $other->id]);
})->with(['delete', 'cancelled', 'void']);

test('menyunting faktur T&M draf tanpa membatalkannya tidak melepas jam', function () {
    Sanctum::actingAs(pbUser($this->branch, PB_UNDO_PERMISSIONS), ['*']);
    $entries = pbTimesheet($this->project, [['hours' => '8.00', 'rate' => '250000.00']]);
    $draft = pbBillHours($this->project);

    putJson("/api/customer-invoices/{$draft->ulid}", ['status' => 'draft', 'notes' => 'Kirim ke bagian keuangan'])->assertOk();

    expect(pbBilledBy($entries))->toBe([$draft->id]);
});

test('jam di faktur T&M yang sudah dijurnal tetap tertagih', function (string $status, string $action, int $responseStatus) {
    Sanctum::actingAs(pbUser($this->branch, PB_UNDO_PERMISSIONS), ['*']);
    $entries = pbTimesheet($this->project, [['hours' => '8.00', 'rate' => '250000.00']]);
    $invoice = pbBillHours($this->project);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
    expect($invoice->refresh()->journal_entry_id)->not->toBeNull();
    CustomerInvoice::query()->whereKey($invoice->id)->update(['status' => $status]);

    pbUndoInvoice($invoice, $action)->assertStatus($responseStatus);

    expect(pbBilledBy($entries))->toBe([$invoice->id]);
    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.nothing_to_bill');
})->with([
    'terkirim, hapus ditolak' => ['sent', 'delete', 422],
    'terkirim, dibatalkan' => ['sent', 'cancelled', 200],
    'terkirim, di-void' => ['sent', 'void', 200],
    'dibayar sebagian, batal ditolak' => ['partially_paid', 'cancelled', 422],
    'lunas, hapus ditolak' => ['paid', 'delete', 422],
    'lunas, batal ditolak' => ['paid', 'cancelled', 422],
    'lunas, void ditolak' => ['paid', 'void', 422],
]);

test('jam di faktur T&M terkirim tanpa jurnal (data lama) tidak ikut dilepas saat dibatalkan', function () {
    Sanctum::actingAs(pbUser($this->branch, PB_UNDO_PERMISSIONS), ['*']);
    $entries = pbTimesheet($this->project, [['hours' => '8.00', 'rate' => '250000.00']]);
    $invoice = pbBillHours($this->project);
    pbPostInvoice($invoice->id);

    pbUndoInvoice($invoice, 'cancelled')->assertOk();

    expect(pbBilledBy($entries))->toBe([$invoice->id]);
});

// --- Penagihan milestone ---------------------------------------------------
test('penagihan milestone menagih hanya milestone achieved, menandai billed, dan tidak double-bill', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $this->project->forceFill(['billing_type' => 'milestone'])->save();
    $achieved = ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '30000000.00']);
    $pending = ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 2, 'status' => 'pending', 'amount' => '20000000.00']);

    $response = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated();

    expect($response->json('data.subtotal'))->toBe('30000000.00')
        ->and($achieved->fresh()->status)->toBe('billed')
        ->and($achieved->fresh()->customer_invoice_id)->toBe($response->json('data.id'))
        ->and($pending->fresh()->customer_invoice_id)->toBeNull()
        ->and($pending->fresh()->status)->toBe('pending');

    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.nothing_to_bill');
    expect(CustomerInvoice::query()->count())->toBe(1);
});

// --- Pengakuan pendapatan PSAK 72 -----------------------------------------
test('cost-to-cost: kumulatif = nilai kontrak x progress, jurnal Dr 11410 / Cr 41300 seimbang dan bertag', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.recognize_revenue']), ['*']);
    pbPostCost($this->project, '25000000.00');

    $response = postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", [
        'recognition_date' => '2026-03-31',
        'estimated_total_cost' => '80000000.00',
    ])->assertCreated();

    $recognition = ProjectRevenueRecognition::query()->findOrFail($response->json('data.id'));
    $journal = JournalEntry::query()->with('lines')->findOrFail($recognition->journal_entry_id);

    // Respons POST memuat nomor jurnal (bukan null) agar UI menampilkan tautan jurnal langsung.
    expect($response->json('data.journal_entry.entry_number'))->toBe($journal->entry_number);

    expect($recognition->status)->toBe('posted')
        ->and((string) $recognition->completion_percentage)->toBe('31.2500')
        ->and((string) $recognition->actual_cost_to_date)->toBe('25000000.00')
        ->and((string) $recognition->cumulative_recognized_revenue)->toBe('31250000.00')
        ->and((string) $recognition->period_recognized_revenue)->toBe('31250000.00')
        ->and((string) $recognition->unbilled_revenue_delta)->toBe('31250000.00')
        ->and((string) $recognition->deferred_revenue_delta)->toBe('0.00')
        ->and($journal->status)->toBe('posted')
        ->and(bccomp((string) $journal->lines->sum('debit'), (string) $journal->lines->sum('credit'), 2))->toBe(0)
        ->and((string) pbLine($journal, '11410')->debit)->toBe('31250000.00')
        ->and((string) pbLine($journal, '41300')->credit)->toBe('31250000.00')
        ->and(pbLine($journal, '21310'))->toBeNull()
        ->and($journal->lines->every(fn ($line): bool => (int) $line->project_id === $this->project->id))->toBeTrue();
});

test('progress dijepit 1.0000 saat biaya melebihi estimasi', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.recognize_revenue']), ['*']);
    pbPostCost($this->project, '90000000.00');

    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()
        ->assertJsonPath('data.completion_percentage', '100.0000')
        ->assertJsonPath('data.cumulative_recognized_revenue', '100000000.00');
});

test('periode berikutnya hanya mengakui selisih, periode sama atau lebih lama ditolak 422', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.recognize_revenue']), ['*']);
    $url = "/api/projects/{$this->project->ulid}/revenue-recognitions";
    pbPostCost($this->project, '20000000.00', '2026-03-10');
    postJson($url, ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])->assertCreated();

    postJson($url, ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.period_already_recognized');

    pbPostCost($this->project, '20000000.00', '2026-04-10');
    postJson($url, ['recognition_date' => '2026-04-30', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()
        ->assertJsonPath('data.cumulative_recognized_revenue', '50000000.00')
        ->assertJsonPath('data.period_recognized_revenue', '25000000.00');

    postJson($url, ['recognition_date' => '2026-02-28', 'estimated_total_cost' => '80000000.00'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.period_already_recognized');

    expect(ProjectRevenueRecognition::query()->count())->toBe(2);
});

test('tanpa biaya aktual tidak ada pendapatan yang diakui (422)', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.recognize_revenue']), ['*']);

    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.nothing_to_recognize');

    expect(ProjectRevenueRecognition::query()->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_type', ProjectRevenueRecognition::class)->count())->toBe(0);
});

test('estimasi biaya default dari anggaran proyek dan estimasi nol ditolak', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.recognize_revenue']), ['*']);
    pbPostCost($this->project, '40000000.00');

    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '0'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.invalid_estimate');

    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31'])
        ->assertCreated()
        ->assertJsonPath('data.estimated_total_cost', '80000000.00')
        ->assertJsonPath('data.completion_percentage', '50.0000');
});

test('penagihan melebihi pengakuan menjadi 21310 lalu pengakuan berikutnya menguras 21310 sebelum 11410', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $this->project->forceFill(['billing_type' => 'milestone'])->save();
    ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '30000000.00']);

    // Tagihan 30jt sebelum ada pengakuan: seluruhnya liabilitas kontrak 21310 (Cr 21310).
    $invoiceId = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-05'])->assertCreated()->json('data.id');
    $invoice = CustomerInvoice::query()->with('items')->findOrFail($invoiceId);
    expect($invoice->items)->toHaveCount(1)
        ->and($invoice->items->first()->account_id)->toBe(pbAccount('21310')->id);

    pbPostInvoice($invoiceId);

    getJson("/api/projects/{$this->project->ulid}/contract-position")->assertOk()
        ->assertJsonPath('data.cumulative_billed', '30000000.00')
        ->assertJsonPath('data.deferred_revenue', '30000000.00')
        ->assertJsonPath('data.unbilled_revenue', '0.00');

    // Pengakuan 20jt (< saldo 21310): hanya Dr 21310, tanpa 11410.
    pbPostCost($this->project, '16000000.00', '2026-03-10');
    $first = postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()
        ->assertJsonPath('data.period_recognized_revenue', '20000000.00')
        ->assertJsonPath('data.deferred_revenue_delta', '-20000000.00')
        ->assertJsonPath('data.unbilled_revenue_delta', '0.00');
    $firstJournal = JournalEntry::query()->with('lines')->findOrFail($first->json('data.journal_entry_id'));
    expect((string) pbLine($firstJournal, '21310')->debit)->toBe('20000000.00')
        ->and(pbLine($firstJournal, '11410'))->toBeNull()
        ->and((string) pbLine($firstJournal, '41300')->credit)->toBe('20000000.00');

    // Pengakuan 40jt tambahan: kuras sisa 21310 (10jt) lalu 30jt ke 11410.
    pbPostCost($this->project, '32000000.00', '2026-04-10');
    $second = postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-04-30', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()
        ->assertJsonPath('data.cumulative_recognized_revenue', '60000000.00')
        ->assertJsonPath('data.period_recognized_revenue', '40000000.00')
        ->assertJsonPath('data.deferred_revenue_delta', '-10000000.00')
        ->assertJsonPath('data.unbilled_revenue_delta', '30000000.00');
    $secondJournal = JournalEntry::query()->with('lines')->findOrFail($second->json('data.journal_entry_id'));
    expect((string) pbLine($secondJournal, '21310')->debit)->toBe('10000000.00')
        ->and((string) pbLine($secondJournal, '11410')->debit)->toBe('30000000.00')
        ->and((string) pbLine($secondJournal, '41300')->credit)->toBe('40000000.00')
        ->and(bccomp((string) $secondJournal->lines->sum('debit'), (string) $secondJournal->lines->sum('credit'), 2))->toBe(0);

    getJson("/api/projects/{$this->project->ulid}/contract-position")->assertOk()
        ->assertJsonPath('data.unbilled_revenue', '30000000.00')
        ->assertJsonPath('data.deferred_revenue', '0.00');
});

test('tagihan setelah pengakuan menutup aset kontrak 11410 lalu jurnal AR standar menghasilkan Cr 11410', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $this->project->forceFill(['billing_type' => 'milestone'])->save();
    $rule = pbVatRule($this->branch, '11.0000');
    pbPostCost($this->project, '24000000.00', '2026-03-10');
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()->assertJsonPath('data.unbilled_revenue_delta', '30000000.00');

    // Tagihan 50jt: 30jt menutup 11410, 20jt sisanya menjadi liabilitas kontrak 21310.
    ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '50000000.00']);
    $invoiceId = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-04-05', 'tax_group_id' => $rule->tax_group_id])
        ->assertCreated()->json('data.id');

    $invoice = CustomerInvoice::query()->with('items')->findOrFail($invoiceId);
    expect($invoice->items->pluck('line_total', 'account_id')->map(fn ($v): string => (string) $v)->all())->toBe([
        pbAccount('11410')->id => '33300000.00',
        pbAccount('21310')->id => '22200000.00',
    ]);

    $invoice->forceFill(['status' => 'sent'])->save();
    $journal = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->refresh())->load('lines');

    expect((string) pbLine($journal, '11410')->credit)->toBe('30000000.00')
        ->and((string) pbLine($journal, '21310')->credit)->toBe('20000000.00')
        ->and((string) pbLine($journal, '11200')->debit)->toBe('55500000.00')
        ->and(bccomp((string) $journal->lines->sum('debit'), (string) $journal->lines->sum('credit'), 2))->toBe(0);

    getJson("/api/projects/{$this->project->ulid}/contract-position")->assertOk()
        ->assertJsonPath('data.unbilled_revenue', '0.00')
        ->assertJsonPath('data.deferred_revenue', '20000000.00');
});

test('faktur draft dan dibatalkan tidak dihitung sebagai penagihan kumulatif', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    pbTimesheet($this->project, [['hours' => '10.00', 'rate' => '100000.00']]);
    $id = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated()->json('data.id');

    getJson("/api/projects/{$this->project->ulid}/contract-position")->assertJsonPath('data.cumulative_billed', '0.00');

    pbPostInvoice($id);
    getJson("/api/projects/{$this->project->ulid}/contract-position")->assertJsonPath('data.cumulative_billed', '1000000.00');

    CustomerInvoice::query()->whereKey($id)->update(['status' => 'cancelled']);

    getJson("/api/projects/{$this->project->ulid}/contract-position")->assertJsonPath('data.cumulative_billed', '0.00');
});

// --- Periode tutup ---------------------------------------------------------
test('periode tutup menolak pengakuan pendapatan dan penagihan 422 tanpa efek samping', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    pbPostCost($this->project, '20000000.00', '2026-03-10');
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);
    PeriodClosing::factory()->create([
        'company_id' => $this->branch->company_id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
        'status' => 'closed',
    ]);

    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertUnprocessable()->assertJsonValidationErrors(['entry_date']);
    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()->assertJsonValidationErrors(['entry_date']);

    expect(ProjectRevenueRecognition::query()->count())->toBe(0)
        ->and(CustomerInvoice::query()->count())->toBe(0)
        ->and(ProjectTimesheetEntry::query()->whereNotNull('customer_invoice_id')->count())->toBe(0);
});

// --- Cakupan & otorisasi ---------------------------------------------------
test('proyek cabang lain 404 SEBELUM validasi body (tanpa oracle) untuk bill dan pengakuan', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $otherBranch = Branch::factory()->create(['company_id' => $this->branch->company_id]);
    $foreign = Project::factory()->create(['branch_id' => $otherBranch->id, 'customer_id' => $this->customer->id]);

    postJson("/api/projects/{$foreign->ulid}/bill", ['invoice_date' => 'bukan-tanggal'])->assertNotFound();
    postJson("/api/projects/{$foreign->ulid}/revenue-recognitions", ['recognition_date' => 'bukan-tanggal'])->assertNotFound();
    getJson("/api/projects/{$foreign->ulid}/revenue-recognitions")->assertNotFound();
    getJson("/api/projects/{$foreign->ulid}/contract-position")->assertNotFound();
});

test('proyek perusahaan lain seragam 404 SEBELUM validasi body untuk bill, recognize, position, index, show', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue', 'view_all_branches']), ['*']);
    $otherCompany = Company::factory()->create();
    $foreign = Project::factory()->create([
        'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        'customer_id' => $this->customer->id,
    ]);
    $recognition = ProjectRevenueRecognition::factory()->create(['project_id' => $foreign->id]);

    postJson("/api/projects/{$foreign->ulid}/bill", ['invoice_date' => 'bukan-tanggal', 'tax_group_id' => 999999])->assertNotFound();
    postJson("/api/projects/{$foreign->ulid}/revenue-recognitions", ['recognition_date' => 'bukan-tanggal'])->assertNotFound();
    getJson("/api/projects/{$foreign->ulid}/contract-position")->assertNotFound();
    getJson("/api/projects/{$foreign->ulid}/revenue-recognitions")->assertNotFound();
    getJson("/api/projects/{$foreign->ulid}/revenue-recognitions/{$recognition->ulid}")->assertNotFound();

    expect(CustomerInvoice::query()->count())->toBe(0);
});

test('proyek dengan company_id null tidak fail-open: cabang asing tetap 404 dan perusahaan diturunkan dari cabang', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $otherCompany = Company::factory()->create();
    $foreign = Project::factory()->create([
        'branch_id' => Branch::factory()->create(['company_id' => $otherCompany->id])->id,
        'customer_id' => $this->customer->id,
    ]);
    Project::query()->whereKey($foreign->id)->update(['company_id' => null]);

    postJson("/api/projects/{$foreign->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertNotFound();

    Project::query()->whereKey($this->project->id)->update(['company_id' => null]);
    pbTimesheet($this->project, [['hours' => '1.00', 'rate' => '100000.00']]);
    $id = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated()->json('data.id');

    expect(CustomerInvoice::query()->findOrFail($id)->company_id)->toBe($this->branch->company_id);
});

test('pengakuan milik proyek lain pada URL proyek berbeda 404', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project']), ['*']);
    $other = Project::factory()->create(['branch_id' => $this->branch->id]);
    $recognition = ProjectRevenueRecognition::factory()->create(['project_id' => $other->id]);

    getJson("/api/projects/{$this->project->ulid}/revenue-recognitions/{$recognition->ulid}")->assertNotFound();
    getJson("/api/projects/{$other->ulid}/revenue-recognitions/{$recognition->ulid}")->assertOk()
        ->assertJsonPath('data.ulid', $recognition->ulid);
});

test('izin granular: tanpa project.bill / project.recognize_revenue ditolak 403', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.edit']), ['*']);

    postJson("/api/projects/{$this->project->ulid}/bill", [])->assertForbidden();
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31'])->assertForbidden();
    getJson("/api/projects/{$this->project->ulid}/revenue-recognitions")->assertOk();
});

test('input bukan skalar/format salah menghasilkan 422 bukan 500', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $bill = "/api/projects/{$this->project->ulid}/bill";
    $recognize = "/api/projects/{$this->project->ulid}/revenue-recognitions";

    postJson($bill, ['tax_group_id' => [1, 2]])->assertUnprocessable();
    postJson($bill, ['tax_group_id' => 999999])->assertUnprocessable();
    postJson($bill, ['entry_ids' => [[1]]])->assertUnprocessable();
    postJson($bill, ['entry_ids' => 'x'])->assertUnprocessable();
    postJson($bill, ['milestone_ids' => [true]])->assertUnprocessable();
    postJson($bill, ['invoice_date' => '2026-02-30'])->assertUnprocessable();
    postJson($bill, ['date_from' => '2026-04-01', 'date_to' => '2026-03-01'])->assertUnprocessable();
    postJson($recognize, [])->assertUnprocessable();
    postJson($recognize, ['recognition_date' => ['2026-03-31']])->assertUnprocessable();
    postJson($recognize, ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '1e5'])->assertUnprocessable();
    postJson($recognize, ['recognition_date' => '2026-03-31', 'estimated_total_cost' => ['1']])->assertUnprocessable();
});

test('proyek internal atau dibatalkan tidak dapat ditagih maupun diakui', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $this->project->forceFill(['billing_type' => 'internal'])->save();

    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.not_billable');
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '1000'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.not_recognizable');
});

// --- Review PR #1138: tax_group_id, PSAK 72 draft/completed, pembulatan, FX ---------------
test('tax_group_id lintas perusahaan atau nonaktif ditolak 422 seragam (tanpa oracle) dan tidak menagih', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);
    $url = "/api/projects/{$this->project->ulid}/bill";

    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignRule = pbVatRule($foreignBranch);
    $inactiveRule = pbVatRule($this->branch);
    TaxGroup::query()->whereKey($inactiveRule->tax_group_id)->update(['is_active' => false]);

    postJson($url, ['invoice_date' => '2026-03-15', 'tax_group_id' => $foreignRule->tax_group_id])
        ->assertUnprocessable()->assertJsonValidationErrors(['tax_group_id']);
    postJson($url, ['invoice_date' => '2026-03-15', 'tax_group_id' => $inactiveRule->tax_group_id])
        ->assertUnprocessable()->assertJsonValidationErrors(['tax_group_id']);
    postJson($url, ['invoice_date' => '2026-03-15', 'tax_group_id' => 999999])
        ->assertUnprocessable()->assertJsonValidationErrors(['tax_group_id']);

    expect(CustomerInvoice::query()->count())->toBe(0);
});

test('entry_ids dan milestone_ids kosong ditolak 422 dan tidak menagih seluruh item', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);

    postJson("/api/projects/{$this->project->ulid}/bill", ['entry_ids' => []])->assertUnprocessable()->assertJsonValidationErrors(['entry_ids']);
    postJson("/api/projects/{$this->project->ulid}/bill", ['milestone_ids' => []])->assertUnprocessable()->assertJsonValidationErrors(['milestone_ids']);

    expect(CustomerInvoice::query()->count())->toBe(0);
});

test('faktur draft belum diposting memblokir pengakuan 422, setelah diposting pengakuan menguras 21310', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $this->project->forceFill(['billing_type' => 'milestone'])->save();
    ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '30000000.00']);
    $invoiceId = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-05'])->assertCreated()->json('data.id');
    pbPostCost($this->project, '16000000.00', '2026-03-10');
    $recognize = ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'];

    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", $recognize)
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.draft_invoice_pending');
    expect(ProjectRevenueRecognition::query()->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_type', ProjectRevenueRecognition::class)->count())->toBe(0);

    pbPostInvoice($invoiceId);
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", $recognize)->assertCreated()
        ->assertJsonPath('data.deferred_revenue_delta', '-20000000.00');
});

test('dua draft berurutan tidak mengalokasikan saldo aset kontrak 11410 yang sama dua kali', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $this->project->forceFill(['billing_type' => 'milestone'])->save();
    pbPostCost($this->project, '24000000.00', '2026-03-10');
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()->assertJsonPath('data.unbilled_revenue_delta', '30000000.00');
    ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '30000000.00']);
    ProjectMilestone::factory()->create(['project_id' => $this->project->id, 'sequence' => 2, 'status' => 'achieved', 'amount' => '10000000.00']);

    $first = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-04-05', 'milestone_ids' => [ProjectMilestone::query()->where('sequence', 1)->value('id')]])
        ->assertCreated()->json('data.id');
    $second = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-04-05'])->assertCreated()->json('data.id');

    expect(CustomerInvoice::query()->with('items')->findOrFail($first)->items->pluck('account_id')->all())->toBe([pbAccount('11410')->id])
        ->and(CustomerInvoice::query()->with('items')->findOrFail($second)->items->pluck('account_id')->all())->toBe([pbAccount('21310')->id]);
});

test('pengakuan akhir pada proyek completed berhasil dan proyek cancelled ditolak', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.recognize_revenue']), ['*']);
    pbPostCost($this->project, '80000000.00', '2026-03-10');
    $this->project->forceFill(['status' => 'completed'])->save();

    $response = postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertCreated()->assertJsonPath('data.cumulative_recognized_revenue', '100000000.00');

    expect(JournalEntry::query()->findOrFail($response->json('data.journal_entry_id'))->status)->toBe('posted');

    $this->project->forceFill(['status' => 'cancelled'])->save();
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-04-30', 'estimated_total_cost' => '80000000.00'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'project_revenue.not_recognizable');
});

test('paritas pembulatan T&M: 3 x 1.33 jam @ 100.01 menghasilkan subtotal + pajak = grand_total = jumlah line_total', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $rule = pbVatRule($this->branch, '11.0000');
    pbTimesheet($this->project, [
        ['hours' => '1.33', 'rate' => '100.01'],
        ['hours' => '1.33', 'rate' => '100.01'],
        ['hours' => '1.33', 'rate' => '100.01'],
    ]);

    $id = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15', 'tax_group_id' => $rule->tax_group_id])
        ->assertCreated()->json('data.id');

    $invoice = CustomerInvoice::query()->with(['items', 'taxDocumentLines'])->findOrFail($id);
    $itemSum = '0.00';
    $base = '0.00';
    foreach ($invoice->items as $item) {
        $itemSum = bcadd($itemSum, (string) $item->line_total, 2);
        $base = bcadd($base, bcmul((string) $item->quantity, (string) $item->unit_price, 2), 2);
    }
    $taxSum = '0.00';
    foreach ($invoice->taxDocumentLines as $line) {
        $taxSum = bcadd($taxSum, (string) $line->tax_amount, 2);
    }

    expect((string) $invoice->subtotal)->toBe($base)
        ->and($taxSum)->toBe((string) $invoice->tax_amount)
        ->and(bcadd((string) $invoice->subtotal, (string) $invoice->tax_amount, 2))->toBe((string) $invoice->grand_total)
        ->and($itemSum)->toBe((string) $invoice->grand_total)
        ->and((string) $invoice->amount_due)->toBe('0.00');

    $taxLine = $invoice->taxDocumentLines->first();
    expect($invoice->items)->toHaveCount(1)
        ->and((string) $invoice->items->first()->quantity)->toBe('1.00')
        ->and((string) $taxLine->base_amount)->toBe((string) $invoice->subtotal);

    $invoice->forceFill(['status' => 'sent'])->save();
    $journal = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->refresh())->load('lines');

    expect((string) pbLine($journal, '11200')->debit)->toBe((string) $invoice->grand_total)
        ->and((string) pbLine($journal, '21310')->credit)->toBe((string) $invoice->subtotal)
        ->and((string) pbLine($journal, '21250')->credit)->toBe((string) $invoice->tax_amount)
        ->and(bccomp((string) $journal->lines->sum('debit'), (string) $journal->lines->sum('credit'), 2))->toBe(0);
});

test('tax_group_id eksplisit yang tidak mendukung PPN keluaran ditolak 422 tanpa membuat faktur 0%', function (string $taxType, bool $withholding) {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $group = TaxGroup::factory()->create(['company_id' => $this->branch->company_id, 'tax_category' => 'vat', 'is_active' => true]);
    TaxRule::factory()->create([
        'company_id' => $this->branch->company_id,
        'tax_group_id' => $group->id,
        'tax_type' => $taxType,
        'rate_percent' => '2.0000',
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => $withholding,
        'account_id' => pbAccount('21250')->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ]);
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);

    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15', 'tax_group_id' => $group->id])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.tax_group_unsupported');

    expect(CustomerInvoice::query()->count())->toBe(0)
        ->and(ProjectTimesheetEntry::query()->whereNotNull('customer_invoice_id')->count())->toBe(0);
})->with([
    'pph23 withholding' => ['pph23', true],
    'ppn_input' => ['ppn_input', false],
]);

test('faktur proyek menyimpan snapshot FX IDR (kurs 1 dan base_* terisi)', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill']), ['*']);
    $rule = pbVatRule($this->branch, '11.0000');
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);

    $id = postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15', 'tax_group_id' => $rule->tax_group_id])
        ->assertCreated()->json('data.id');
    $invoice = CustomerInvoice::query()->findOrFail($id);

    expect($invoice->currency)->toBe('IDR')
        ->and((string) $invoice->exchange_rate)->toBe('1.000000')
        ->and((string) $invoice->base_subtotal)->toBe('200000.00')
        ->and((string) $invoice->base_tax_amount)->toBe('22000.00')
        ->and((string) $invoice->base_grand_total)->toBe('222000.00');
});

test('proyek valuta asing ditolak 422 untuk penagihan dan pengakuan (fail closed)', function () {
    Sanctum::actingAs(pbUser($this->branch, ['project', 'project.bill', 'project.recognize_revenue']), ['*']);
    $usd = Currency::query()->where('code', '!=', 'IDR')->firstOrFail();
    $this->project->forceFill(['currency_id' => $usd->id])->save();
    pbTimesheet($this->project, [['hours' => '2.00', 'rate' => '100000.00']]);
    pbPostCost($this->project, '20000000.00', '2026-03-10');

    postJson("/api/projects/{$this->project->ulid}/bill", ['invoice_date' => '2026-03-15'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.currency_not_supported');
    postJson("/api/projects/{$this->project->ulid}/revenue-recognitions", ['recognition_date' => '2026-03-31', 'estimated_total_cost' => '80000000.00'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'projects.currency_not_supported');

    expect(CustomerInvoice::query()->count())->toBe(0)
        ->and(ProjectRevenueRecognition::query()->count())->toBe(0);
});
