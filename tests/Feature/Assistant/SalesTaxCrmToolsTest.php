<?php

use App\Exceptions\ApiErrorException;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Branch;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\CrmPipelineSummaryTool;
use App\Services\Assistant\Tools\SalesOrderStatusTool;
use App\Services\Assistant\Tools\TaxComplianceSummaryTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/**
 * Registri berisi ketiga tool baru. Setiap test membangun registri sendiri (mandiri).
 */
function s3tRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(SalesOrderStatusTool::class));
    $registry->register(app(TaxComplianceSummaryTool::class));
    $registry->register(app(CrmPipelineSummaryTool::class));

    return $registry;
}

/**
 * User dengan employee, penempatan aktif di $branch (opsional), dan izin tertentu.
 *
 * @param  list<string>  $permissions
 */
function s3tUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id,
        $permissions,
    );

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

/** Hitung baris tabel-tabel yang bisa ditulis, untuk asersi zero-write. */
function s3tWriteFootprint(): array
{
    return [
        'sales_orders' => DB::table('sales_orders')->count(),
        'customers' => DB::table('customers')->count(),
        'tax_invoices' => DB::table('tax_invoices')->count(),
        'withholding_tax_slips' => DB::table('withholding_tax_slips')->count(),
        'crm_opportunities' => DB::table('crm_opportunities')->count(),
        'crm_leads' => DB::table('crm_leads')->count(),
    ];
}

/** Hasil tool sebagai JSON, untuk asersi PII dan penanda. */
function s3tJson(ToolRegistry $registry, string $tool, User $user, array $args = []): string
{
    return (string) json_encode($registry->invoke($tool, $user, $args)->data, JSON_UNESCAPED_UNICODE);
}

/**
 * Pastikan pemanggilan melempar 403 dengan error_code assistant.branch_forbidden (bukan sembarang ApiErrorException).
 */
function assertBranchForbidden(Closure $call): void
{
    try {
        $call();
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->errorCode)->toBe('assistant.branch_forbidden');

        return;
    }

    test()->fail('Diharapkan ApiErrorException 403 assistant.branch_forbidden, tetapi tidak ada exception.');
}

// ---------------------------------------------------------------------------
// SalesOrderStatusTool
// ---------------------------------------------------------------------------

test('sales_order_status: lookup normal mengembalikan SO di cabang user', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Penjualan Satu']);
    SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'order_number' => 'SO-2026-000101',
        'status' => SalesOrder::STATUS_CONFIRMED,
        'customer_id' => Customer::factory()->create(['name' => 'Pelanggan Satu'])->id,
    ]);

    $user = s3tUser(['sales_order'], $branch);
    $result = s3tRegistry()->invoke('sales_order_status', $user, []);

    expect($result->rowCount)->toBe(1)
        ->and($result->data['sales_orders'][0]['so_number'])->toBe('SO-2026-000101')
        ->and($result->data['sales_orders'][0]['status'])->toBe(SalesOrder::STATUS_CONFIRMED)
        ->and($result->data['sales_orders'][0]['customer_name'])->toBe('Pelanggan Satu')
        ->and($result->data['sales_orders'][0]['branch_name'])->toBe('Cabang Penjualan Satu');
});

test('sales_order_status: filter so_number, status, dan search nama pelanggan', function () {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['name' => 'Toko Maju Jaya']);

    SalesOrder::factory()->create(['branch_id' => $branch->id, 'order_number' => 'SO-2026-000201', 'status' => SalesOrder::STATUS_DRAFT, 'customer_id' => $customer->id]);
    SalesOrder::factory()->create(['branch_id' => $branch->id, 'order_number' => 'SO-2026-000202', 'status' => SalesOrder::STATUS_DELIVERED, 'customer_id' => Customer::factory()->create(['name' => 'Toko Lain'])->id]);

    $user = s3tUser(['sales_order'], $branch);
    $registry = s3tRegistry();

    $byNumber = $registry->invoke('sales_order_status', $user, ['so_number' => 'SO-2026-000202']);
    $byStatus = $registry->invoke('sales_order_status', $user, ['status' => SalesOrder::STATUS_DRAFT]);
    $bySearch = $registry->invoke('sales_order_status', $user, ['search' => 'Maju Jaya']);

    expect($byNumber->data['sales_orders'][0]['so_number'])->toBe('SO-2026-000202')
        ->and($byStatus->data['sales_orders'][0]['so_number'])->toBe('SO-2026-000201')
        ->and($bySearch->data['sales_orders'][0]['so_number'])->toBe('SO-2026-000201');
});

test('sales_order_status: cabang lain tidak terlihat dan branch_id lintas cabang ditolak 403', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    SalesOrder::factory()->create(['branch_id' => $branchA->id, 'order_number' => 'SO-CAB-A']);
    SalesOrder::factory()->create(['branch_id' => $branchB->id, 'order_number' => 'SO-CAB-B']);

    $user = s3tUser(['sales_order'], $branchA);
    $registry = s3tRegistry();

    $visible = s3tJson($registry, 'sales_order_status', $user);

    expect($visible)->toContain('SO-CAB-A')->not->toContain('SO-CAB-B');

    assertBranchForbidden(fn () => $registry->invoke('sales_order_status', $user, ['branch_id' => $branchB->id]));
});

test('sales_order_status: user tanpa izin sales_order ditolak 403', function () {
    $branch = Branch::factory()->create();
    SalesOrder::factory()->create(['branch_id' => $branch->id]);

    s3tRegistry()->invoke('sales_order_status', s3tUser([], $branch), []);
})->throws(ApiErrorException::class);

test('sales_order_status: tidak membocorkan email, telepon, atau NPWP pelanggan', function () {
    $branch = Branch::factory()->create();
    Customer::factory()->create([
        'name' => 'Pelanggan Privat',
        'email' => 'rahasia.pelanggan@example.com',
        'phone' => '081299990000',
        'npwp_16' => '0123456789012345',
    ]);
    $customer = Customer::query()->where('name', 'Pelanggan Privat')->firstOrFail();
    SalesOrder::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'order_number' => 'SO-PII-1']);

    $json = s3tJson(s3tRegistry(), 'sales_order_status', s3tUser(['sales_order'], $branch));

    expect($json)->toContain('Pelanggan Privat')
        ->not->toContain('rahasia.pelanggan@example.com')
        ->not->toContain('081299990000')
        ->not->toContain('0123456789012345');
});

// ---------------------------------------------------------------------------
// TaxComplianceSummaryTool
// ---------------------------------------------------------------------------

/**
 * Seed faktur PPN (output & input) dan bukti potong PPh pada periode 2026-03 untuk satu cabang.
 * Identitas lawan transaksi diisi nilai unik agar kebocoran PII terdeteksi.
 */
function s3tSeedTaxForBranch(Branch $branch): void
{
    TaxInvoice::factory()->create([
        'branch_id' => $branch->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'status' => TaxInvoice::STATUS_REPORTED,
        'dpp_idr' => 1000000,
        'ppn_idr' => 120000,
        'tax_date' => '2026-03-10',
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
        'counterparty_name' => 'PT Lawan Rahasia Satu',
        'counterparty_npwp_16' => '1111222233334444',
        'counterparty_nik' => null,
    ]);
    TaxInvoice::factory()->create([
        'branch_id' => $branch->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'status' => TaxInvoice::STATUS_DRAFT,
        'dpp_idr' => 500000,
        'ppn_idr' => 60000,
        'tax_date' => '2026-03-12',
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
        'counterparty_name' => 'Sdr Pribadi Rahasia',
        'counterparty_npwp_16' => '5555666677778888',
        'counterparty_nik' => '3201010101010001',
    ]);
    TaxInvoice::factory()->input()->create([
        'branch_id' => $branch->id,
        'status' => TaxInvoice::STATUS_REPORTED,
        'dpp_idr' => 200000,
        'ppn_idr' => 24000,
        'tax_date' => '2026-03-05',
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
        'counterparty_name' => 'PT Pemasok Rahasia Dua',
        'counterparty_npwp_16' => '9999000011112222',
    ]);

    $rule = TaxRule::factory()->create(['tax_type' => 'pph_23', 'is_withholding' => true]);

    WithholdingTaxSlip::factory()->create([
        'branch_id' => $branch->id,
        'tax_rule_id' => $rule->id,
        'account_id' => $rule->account_id,
        'status' => WithholdingTaxSlip::STATUS_ISSUED,
        'dpp_amount' => 1000000,
        'withholding_amount' => 20000,
        'withholding_amount_idr' => 20000,
        'rate_percent_snapshot' => 2,
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
        'counterparty_name' => 'Nama Penerima Rahasia',
        'counterparty_npwp_16' => '4444333322221111',
    ]);
}

test('tax_compliance_summary: agregasi PPN output/input, PPh, dan akurat per status', function () {
    $branch = Branch::factory()->create();
    s3tSeedTaxForBranch($branch);

    $result = s3tRegistry()->invoke('tax_compliance_summary', s3tUser(['tax_report'], $branch), [
        'period_year' => 2026,
        'period_month' => 3,
    ]);

    $invoices = collect($result->data['tax_invoices'])->keyBy(fn (array $row): string => $row['direction'] . '|' . $row['status']);
    $outputReported = $invoices['output|reported'];
    $outputDraft = $invoices['output|draft'];
    $inputReported = $invoices['input|reported'];
    $slip = $result->data['withholding_tax_slips'][0];

    expect($outputReported['document_count'])->toBe(1)
        ->and($outputReported['dpp_total'])->toBe('1000000.00')
        ->and($outputReported['ppn_total'])->toBe('120000.00')
        ->and($outputDraft['ppn_total'])->toBe('60000.00')
        ->and($inputReported['ppn_total'])->toBe('24000.00')
        ->and($slip['tax_type'])->toBe('pph_23')
        ->and($slip['slip_count'])->toBe(1)
        ->and($slip['withholding_total'])->toBe('20000.00')
        ->and($result->data['period'])->toBe(['year' => 2026, 'month' => 3]);
});

test('tax_compliance_summary: periode lain tidak ikut terhitung', function () {
    $branch = Branch::factory()->create();
    s3tSeedTaxForBranch($branch);

    $result = s3tRegistry()->invoke('tax_compliance_summary', s3tUser(['tax_report'], $branch), [
        'period_year' => 2026,
        'period_month' => 4,
    ]);

    expect($result->data['tax_invoices'])->toBe([])
        ->and($result->data['withholding_tax_slips'])->toBe([]);
});

test('tax_compliance_summary: isolasi cabang ketat dan branch_id lintas cabang ditolak 403', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    s3tSeedTaxForBranch($branchA);

    TaxInvoice::factory()->create([
        'branch_id' => $branchB->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'status' => TaxInvoice::STATUS_REPORTED,
        'dpp_idr' => 9999999,
        'ppn_idr' => 999999,
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
    ]);

    $user = s3tUser(['tax_report'], $branchA);
    $registry = s3tRegistry();
    $own = s3tJson($registry, 'tax_compliance_summary', $user, ['period_year' => 2026, 'period_month' => 3]);

    expect($own)->toContain('1000000.00')->not->toContain('9999999.00');

    assertBranchForbidden(fn () => $registry->invoke('tax_compliance_summary', $user, ['period_year' => 2026, 'branch_id' => $branchB->id]));
});

test('tax_compliance_summary: user tanpa izin tax_report ditolak 403', function () {
    $branch = Branch::factory()->create();
    s3tSeedTaxForBranch($branch);

    s3tRegistry()->invoke('tax_compliance_summary', s3tUser([], $branch), ['period_year' => 2026]);
})->throws(ApiErrorException::class);

test('tax_compliance_summary: UU PDP, output JSON tidak memuat NIK, NPWP, atau nama wajib pajak', function () {
    $branch = Branch::factory()->create();
    s3tSeedTaxForBranch($branch);

    $json = s3tJson(s3tRegistry(), 'tax_compliance_summary', s3tUser(['tax_report'], $branch), [
        'period_year' => 2026,
        'period_month' => 3,
    ]);

    expect($json)
        ->not->toContain('PT Lawan Rahasia Satu')
        ->not->toContain('Sdr Pribadi Rahasia')
        ->not->toContain('PT Pemasok Rahasia Dua')
        ->not->toContain('Nama Penerima Rahasia')
        ->not->toContain('1111222233334444')
        ->not->toContain('5555666677778888')
        ->not->toContain('9999000011112222')
        ->not->toContain('4444333322221111')
        ->not->toContain('3201010101010001')
        ->not->toContain('npwp')
        ->not->toContain('nik')
        ->not->toContain('counterparty');
});

// ---------------------------------------------------------------------------
// CrmPipelineSummaryTool
// ---------------------------------------------------------------------------

test('crm_pipeline_summary: by_stage, totals, dan top_opportunities akurat', function () {
    $branch = Branch::factory()->create();

    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        'stage' => CrmOpportunity::STAGE_PROPOSAL,
        'status' => CrmOpportunity::STATUS_OPEN,
        'probability' => 50,
        'expected_amount' => 10000000,
        'title' => 'Peluang Besar',
    ]);
    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        'stage' => CrmOpportunity::STAGE_PROPOSAL,
        'status' => CrmOpportunity::STATUS_OPEN,
        'probability' => 20,
        'expected_amount' => 5000000,
        'title' => 'Peluang Kecil',
    ]);
    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        'stage' => CrmOpportunity::STAGE_WON,
        'status' => CrmOpportunity::STATUS_WON,
        'probability' => 100,
        'expected_amount' => 2000000,
    ]);

    $result = s3tRegistry()->invoke('crm_pipeline_summary', s3tUser(['crm_opportunity'], $branch), []);

    $proposal = collect($result->data['by_stage'])->firstWhere('stage', CrmOpportunity::STAGE_PROPOSAL);

    expect($proposal['count'])->toBe(2)
        ->and($proposal['total_expected_value'])->toBe('15000000.00')
        ->and($proposal['weighted_value'])->toBe('6000000.00')
        ->and($result->data['totals']['opportunity_count'])->toBe(3)
        ->and($result->data['totals']['expected_total'])->toBe('17000000.00')
        ->and($result->data['totals']['won_count'])->toBe(1)
        ->and($result->data['totals']['open_count'])->toBe(2)
        ->and($result->data['totals']['lost_count'])->toBe(0)
        ->and($result->data['top_opportunities'][0]['title'])->toBe('Peluang Besar')
        ->and($result->data['top_opportunities'][0]['expected_value'])->toBe('10000000.00')
        ->and(count($result->data['top_opportunities']))->toBe(2);
});

test('crm_pipeline_summary: isolasi cabang ketat dan branch_id lintas cabang ditolak 403', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    CrmOpportunity::factory()->create(['branch_id' => $branchA->id, 'title' => 'Peluang Cabang A Saja']);
    CrmOpportunity::factory()->create(['branch_id' => $branchB->id, 'title' => 'Peluang Cabang B Saja']);

    $user = s3tUser(['crm_opportunity'], $branchA);
    $registry = s3tRegistry();

    expect(s3tJson($registry, 'crm_pipeline_summary', $user))
        ->toContain('Peluang Cabang A Saja')
        ->not->toContain('Peluang Cabang B Saja');

    assertBranchForbidden(fn () => $registry->invoke('crm_pipeline_summary', $user, ['branch_id' => $branchB->id]));
});

test('crm_pipeline_summary: owner dan contact disamarkan, nama asli tidak muncul', function () {
    $branch = Branch::factory()->create();
    $owner = User::factory()->create(['name' => 'Rendra Wijaya']);
    $lead = CrmLead::factory()->create([
        'branch_id' => $branch->id,
        'contact_name' => 'Sinta Lestari',
        'email' => 'sinta.privat@example.com',
        'phone' => '081355550000',
    ]);
    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        'owner_id' => $owner->id,
        'crm_lead_id' => $lead->id,
        'title' => 'Peluang Dengan Kontak',
        'expected_amount' => 7000000,
    ]);

    $result = s3tRegistry()->invoke('crm_pipeline_summary', s3tUser(['crm_opportunity'], $branch), []);
    $json = s3tJson(s3tRegistry(), 'crm_pipeline_summary', s3tUser(['crm_opportunity'], $branch), []);

    $top = $result->data['top_opportunities'][0];

    expect($top['owner_name'])->toMatch('/^CRM_P\d+$/')
        ->and($top['contact_name'])->toMatch('/^CRM_P\d+$/')
        ->and($top['owner_name'])->not->toBe($top['contact_name'])
        ->and($json)
        ->not->toContain('Rendra Wijaya')
        ->not->toContain('Sinta Lestari')
        ->not->toContain('sinta.privat@example.com')
        ->not->toContain('081355550000');
});

test('crm_pipeline_summary: user tanpa izin crm_opportunity ditolak 403', function () {
    $branch = Branch::factory()->create();
    CrmOpportunity::factory()->create(['branch_id' => $branch->id]);

    s3tRegistry()->invoke('crm_pipeline_summary', s3tUser([], $branch), []);
})->throws(ApiErrorException::class);

// ---------------------------------------------------------------------------
// Blocker 3: argumen cacat, rentang, wildcard, pemotongan, cakupan semua cabang
// ---------------------------------------------------------------------------

test('tax_compliance_summary: view_all_branches agregasi cabang A + B tanpa Employment aktif', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();

    TaxInvoice::factory()->create([
        'branch_id' => $branchA->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'status' => TaxInvoice::STATUS_REPORTED,
        'dpp_idr' => 1000000,
        'ppn_idr' => 120000,
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
    ]);
    TaxInvoice::factory()->create([
        'branch_id' => $branchB->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'status' => TaxInvoice::STATUS_REPORTED,
        'dpp_idr' => 2000000,
        'ppn_idr' => 240000,
        'tax_period_year' => 2026,
        'tax_period_month' => 3,
    ]);

    // Tanpa Employment aktif: cakupan semua cabang hanya dari izin view_all_branches.
    $user = s3tUser(['tax_report', 'view_all_branches']);

    $result = s3tRegistry()->invoke('tax_compliance_summary', $user, ['period_year' => 2026, 'period_month' => 3]);
    $output = collect($result->data['tax_invoices'])->firstWhere('direction', 'output');

    expect($output['status'])->toBe('reported')
        ->and($output['document_count'])->toBe(2)
        ->and($output['dpp_total'])->toBe('3000000.00')
        ->and($output['ppn_total'])->toBe('360000.00')
        ->and($result->data['branch_id'])->toBeNull();
});

test('argumen non-scalar, bool, float, dan kunci tak dikenal ditolak 422 di ketiga tool', function (string $tool, array $args) {
    $branch = Branch::factory()->create();
    $user = s3tUser(['sales_order', 'tax_report', 'crm_opportunity'], $branch);

    s3tRegistry()->invoke($tool, $user, $args);
})->with([
    'sales_order array' => ['sales_order_status', ['search' => ['x']]],
    'sales_order bool' => ['sales_order_status', ['status' => true]],
    'sales_order unknown key' => ['sales_order_status', ['tidak_ada' => 'x']],
    'tax period_year float' => ['tax_compliance_summary', ['period_year' => 2026.5]],
    'tax period_month array' => ['tax_compliance_summary', ['period_month' => [3]]],
    'tax unknown key' => ['tax_compliance_summary', ['bebas' => 1]],
    'crm stage bool' => ['crm_pipeline_summary', ['stage' => false]],
    'crm limit float' => ['crm_pipeline_summary', ['limit' => 2.5]],
    'crm unknown key' => ['crm_pipeline_summary', ['tidak_ada' => 'x']],
])->throws(ValidationException::class);

test('tax_compliance_summary: period_month di luar 1..12 ditolak 422', function (int $month) {
    $branch = Branch::factory()->create();

    s3tRegistry()->invoke('tax_compliance_summary', s3tUser(['tax_report'], $branch), [
        'period_year' => 2026,
        'period_month' => $month,
    ]);
})->with([0, 13, -1])->throws(ValidationException::class);

test('tax_compliance_summary: period_year di luar 2000..2100 ditolak 422', function (int $year) {
    $branch = Branch::factory()->create();

    s3tRegistry()->invoke('tax_compliance_summary', s3tUser(['tax_report'], $branch), ['period_year' => $year]);
})->with([1999, 2101, 999999])->throws(ValidationException::class);

test('branch_id 0 atau negatif ditolak 422 pada tool bercakupan cabang', function (int $branchId) {
    $branch = Branch::factory()->create();
    $user = s3tUser(['sales_order', 'tax_report', 'crm_opportunity'], $branch);
    $registry = s3tRegistry();

    expect(fn () => $registry->invoke('sales_order_status', $user, ['branch_id' => $branchId]))
        ->toThrow(ValidationException::class);
    expect(fn () => $registry->invoke('tax_compliance_summary', $user, ['branch_id' => $branchId]))
        ->toThrow(ValidationException::class);
    expect(fn () => $registry->invoke('crm_pipeline_summary', $user, ['branch_id' => $branchId]))
        ->toThrow(ValidationException::class);
})->with([0, -1]);

test('sales_order_status: wildcard LIKE (% dan _) di search tidak mencocokkan SO tak terkait', function () {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['name' => 'Pelanggan Biasa']);

    SalesOrder::factory()->create(['branch_id' => $branch->id, 'order_number' => 'SO-WILD-001', 'customer_id' => $customer->id]);
    SalesOrder::factory()->create(['branch_id' => $branch->id, 'order_number' => 'SO-WILD-002', 'customer_id' => $customer->id]);

    $registry = s3tRegistry();
    $user = s3tUser(['sales_order'], $branch);

    expect($registry->invoke('sales_order_status', $user, ['search' => '%'])->rowCount)->toBe(0)
        ->and($registry->invoke('sales_order_status', $user, ['search' => '_'])->rowCount)->toBe(0);
});

test('sales_order_status: notes dipotong bila lebih dari 200 karakter', function () {
    $branch = Branch::factory()->create();
    $longNotes = str_repeat('C', 300);
    SalesOrder::factory()->create(['branch_id' => $branch->id, 'order_number' => 'SO-NOTE-1', 'notes' => $longNotes]);

    $result = s3tRegistry()->invoke('sales_order_status', s3tUser(['sales_order'], $branch), []);
    $notes = $result->data['sales_orders'][0]['notes'];

    expect(mb_strlen($notes))->toBeLessThanOrEqual(200)
        ->and($notes)->not->toBe($longNotes);
});

test('crm_pipeline_summary: title dipotong bila lebih dari 200 karakter', function () {
    $branch = Branch::factory()->create();
    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        // Kolom title berukuran 255; 230 karakter sudah melewati batas pemotongan 200.
        'title' => str_repeat('J', 230),
        'expected_amount' => 1000000,
    ]);

    $result = s3tRegistry()->invoke('crm_pipeline_summary', s3tUser(['crm_opportunity'], $branch), []);
    $title = $result->data['top_opportunities'][0]['title'];

    expect(mb_strlen($title))->toBeLessThanOrEqual(200)
        ->and($title)->not->toBe(str_repeat('J', 230));
});

test('crm_pipeline_summary: nama owner/contact di dalam title dan company_name ikut disamarkan', function () {
    $branch = Branch::factory()->create();
    $owner = User::factory()->create(['name' => 'Rendra Wijaya']);
    $lead = CrmLead::factory()->create([
        'branch_id' => $branch->id,
        'contact_name' => 'Sinta Lestari',
        'company_name' => 'CV Sinta Lestari Abadi',
    ]);
    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        'owner_id' => $owner->id,
        'crm_lead_id' => $lead->id,
        'title' => 'Tindak lanjut bersama Rendra Wijaya',
        'expected_amount' => 9000000,
    ]);

    $result = s3tRegistry()->invoke('crm_pipeline_summary', s3tUser(['crm_opportunity'], $branch), []);
    $top = $result->data['top_opportunities'][0];
    $json = (string) json_encode($result->data, JSON_UNESCAPED_UNICODE);

    expect($top['owner_name'])->toBe('CRM_P1')
        ->and($top['contact_name'])->toBe('CRM_P2')
        ->and($top['title'])->toBe('Tindak lanjut bersama CRM_P1')
        ->and($top['company_name'])->toBe('CV CRM_P2 Abadi')
        ->and($json)
        ->not->toContain('Rendra Wijaya')
        ->not->toContain('Sinta Lestari');
});

test('AssistantOrchestrator: token CRM_P1 dari crm_pipeline_summary tidak pernah ditulis ulang menjadi nama pengguna', function () {
    Setting::set('assistant_pseudonymize_people', true);
    Setting::set('assistant_supports_tools', true);

    // Pengguna yang login (P1 orkestrator) dan pemilik peluang (P1 lokal tool) harus tetap terpisah.
    $branch = Branch::factory()->create();
    $user = s3tUser(['crm_opportunity'], $branch);
    $user->forceFill(['name' => 'Budi Santoso'])->save();

    $owner = User::factory()->create(['name' => 'Rendra Wijaya']);
    $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'contact_name' => 'Sinta Lestari']);
    CrmOpportunity::factory()->create([
        'branch_id' => $branch->id,
        'owner_id' => $owner->id,
        'crm_lead_id' => $lead->id,
        'title' => 'Peluang Orkestrasi',
        'expected_amount' => 1000000,
    ]);

    $conversation = AssistantConversation::factory()->create(['user_id' => $user->id, 'locale' => 'id']);
    AssistantMessage::factory()->fromUser()->create([
        'conversation_id' => $conversation->id,
        'content' => 'Berapa peluang CRM saya?',
        'status' => AssistantMessage::STATUS_DONE,
    ]);
    $message = AssistantMessage::factory()->fromAssistant()->create([
        'conversation_id' => $conversation->id,
        'status' => AssistantMessage::STATUS_RUNNING,
    ]);

    $llm = (new FakeLlmClient)
        ->pushToolCall('crm_pipeline_summary', [])
        ->pushResponse('Pemilik peluang adalah CRM_P1.');

    app()->instance(LlmClient::class, $llm);

    $result = app(AssistantOrchestrator::class)->run($message, $user);

    // Pesan hasil tool yang dikirim ke LLM putaran kedua memuat token CRM_P1 utuh.
    $sentToSecondCall = json_encode($llm->recordedRequests()[1]['messages'], JSON_UNESCAPED_UNICODE);

    expect($result->status)->toBe(AssistantMessage::STATUS_DONE)
        ->and($result->content)->toBe('Pemilik peluang adalah CRM_P1.')
        ->and($result->content)->not->toContain('Budi Santoso')
        ->and($sentToSecondCall)->toContain('CRM_P1')
        ->and($sentToSecondCall)->not->toContain('Rendra Wijaya');
});

// ---------------------------------------------------------------------------
// Zero auto-write
// ---------------------------------------------------------------------------

test('ketiga tool baru tidak menulis satu baris pun ke DB', function () {
    $branch = Branch::factory()->create();
    s3tSeedTaxForBranch($branch);
    SalesOrder::factory()->create(['branch_id' => $branch->id]);
    CrmOpportunity::factory()->create(['branch_id' => $branch->id]);

    $user = s3tUser(['sales_order', 'tax_report', 'crm_opportunity'], $branch);
    $registry = s3tRegistry();
    $before = s3tWriteFootprint();

    $registry->invoke('sales_order_status', $user, []);
    $registry->invoke('tax_compliance_summary', $user, ['period_year' => 2026, 'period_month' => 3]);
    $registry->invoke('crm_pipeline_summary', $user, []);

    expect(s3tWriteFootprint())->toBe($before);
});

// ---------------------------------------------------------------------------
// ContextualToolSelector
// ---------------------------------------------------------------------------

/** @return list<array<string, mixed>> */
function s3tDefinitions(array $names): array
{
    return array_map(fn (string $name): array => [
        'type' => 'function',
        'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']],
    ], $names);
}

/** @return list<string> */
function s3tSelectedNames(array $authorized, string $question, ?string $pageContext = null): array
{
    $selected = (new ContextualToolSelector)->select($authorized, $question, $pageContext);

    return array_column(array_column($selected, 'function'), 'name');
}

test('selector memilih tool penjualan, pajak, dan CRM dengan total tetap <= 6', function (string $question, string $expected) {
    $all = [
        'report_link', 'search_user_guide', 'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary',
        'asset_lookup', 'purchase_order_status', 'customer_outstanding', 'supplier_outstanding',
        'sales_order_status', 'tax_compliance_summary', 'crm_pipeline_summary',
    ];

    $names = s3tSelectedNames(s3tDefinitions($all), $question);

    expect($names)->toContain($expected)
        ->and(count($names))->toBeLessThanOrEqual(ContextualToolSelector::MAX_TOOLS_PER_TURN);
})->with([
    'penjualan (ID)' => ['status penjualan bulan ini', 'sales_order_status'],
    'sales order (EN)' => ['show the sales order status', 'sales_order_status'],
    'pajak (ID)' => ['ringkasan pajak masa ini', 'tax_compliance_summary'],
    'ppn (ID)' => ['berapa ppn keluaran bulan ini', 'tax_compliance_summary'],
    'bupot (ID)' => ['bukti potong bupot pph', 'tax_compliance_summary'],
    'pipeline (EN)' => ['what is in the crm pipeline', 'crm_pipeline_summary'],
    'peluang (ID)' => ['total nilai peluang saat ini', 'crm_pipeline_summary'],
]);

test('selector memilih tool penjualan dari page_context rute sales-orders', function () {
    $all = [
        'report_link', 'search_user_guide', 'sales_order_status', 'tax_compliance_summary',
    ];

    $names = s3tSelectedNames(s3tDefinitions($all), 'bagaimana caranya', '/sales-orders');

    expect($names)->toContain('sales_order_status');
});

test('selector tidak pernah memilih tool pajak, penjualan, atau CRM bila user tidak diizinkan', function () {
    $authorized = s3tDefinitions(['search_user_guide', 'report_link']);

    $names = s3tSelectedNames($authorized, 'pajak ppn penjualan sales order crm pipeline peluang', '/tax-invoices');

    expect($names)->not->toContain('tax_compliance_summary')
        ->and($names)->not->toContain('sales_order_status')
        ->and($names)->not->toContain('crm_pipeline_summary');
});
