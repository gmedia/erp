<?php

use App\Exceptions\ApiErrorException;
use App\Models\Asset;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\Branch;
use App\Models\CashFlowForecastAdjustment;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\VehicleLoan;
use App\Models\Warehouse;
use App\Services\Assistant\AssistantOrchestrator;
use App\Services\Assistant\Llm\FakeLlmClient;
use App\Services\Assistant\Llm\LlmClient;
use App\Services\Assistant\Tools\AssistantTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class)->group('assistant');

beforeEach(function () {
    Cache::flush();
    config(['assistant.lock_store' => '']);
});

/**
 * Fixture matriks untuk SETIAP tool F1. Tool baru yang belum ada di sini
 * membuat guard registrasi gagal, sehingga matriks tidak bisa terlewat.
 *
 * perm: izin yang dibutuhkan (null = auth-only). extra: izin tambahan yang juga wajib (gerbang AND, opsional).
 * args: argumen minimal untuk invoke.
 *
 * @return array<string, array{perm: string|null, args: array<string, mixed>, extra?: list<string>}>
 */
function matrixFixtures(): array
{
    return [
        'report_link' => ['perm' => 'ar_outstanding_report', 'args' => ['slug' => 'ar-outstanding']],
        'search_user_guide' => ['perm' => null, 'args' => ['query' => 'panduan']],
        'my_pending_approvals' => ['perm' => null, 'args' => []],
        'my_vehicle_loans' => ['perm' => 'vehicle_loan', 'args' => []],
        'stock_on_hand' => ['perm' => 'stock_monitor', 'args' => []],
        'ar_aging_summary' => ['perm' => 'aging_dashboard', 'args' => ['as_of_date' => '2026-01-31']],
        'ap_aging_summary' => ['perm' => 'aging_dashboard', 'args' => ['as_of_date' => '2026-01-31']],
        'asset_lookup' => ['perm' => 'asset', 'args' => []],
        'purchase_order_status' => ['perm' => 'purchase_order', 'args' => []],
        'customer_outstanding' => ['perm' => 'ar_outstanding_report', 'args' => []],
        'supplier_outstanding' => ['perm' => 'ap_outstanding_report', 'args' => []],
        'sales_order_status' => ['perm' => 'sales_order', 'args' => []],
        'tax_compliance_summary' => ['perm' => 'tax_report', 'args' => ['period_year' => 2026, 'period_month' => 1]],
        'crm_pipeline_summary' => ['perm' => 'crm_opportunity', 'args' => []],
        'cash_flow_forecast' => ['perm' => 'cash_flow_forecast_report', 'args' => ['horizon_days' => 90]],
        'manufacturing_summary' => ['perm' => 'production_order', 'args' => []],
        'payroll_summary' => ['perm' => 'hr_payroll', 'args' => ['year' => 2026, 'month' => 1]],
        'project_profitability' => ['perm' => 'project_profitability_report', 'args' => []],
        'subscription_mrr_summary' => ['perm' => 'subscription', 'args' => ['as_of_date' => '2026-01-31']],
        // T4D-PR9 (#1116): gerbang ganda lintas perusahaan; agregat tanpa cakupan cabang.
        'consolidation_summary' => ['perm' => 'consolidation_report', 'args' => [], 'extra' => ['view_all_companies']],
        // BHC-PR5 (#1222): skor kesehatan; konsolidasi perusahaan hanya untuk view_all_branches (diuji di BhcAiEnricherAndToolSecurityTest).
        'business_health_summary' => ['perm' => 'business_health_check.view', 'args' => []],
        // v3.5.0 (#1888): kesiapan tutup buku read-only; agregat per cabang.
        'month_end_close_readiness' => ['perm' => 'period_closing', 'args' => ['period' => '2026-01']],
        // F2 draft (T2D-PR4, #1010): izin create sesuai menu/form, argumen minimal (semua opsional).
        'draft_vehicle_loan' => ['perm' => 'vehicle_loan.request', 'args' => []],
        'draft_purchase_request' => ['perm' => 'purchase_request.create', 'args' => []],
        'draft_sales_quotation' => ['perm' => 'sales_quotation.create', 'args' => []],
        'draft_sales_order' => ['perm' => 'sales_order.create', 'args' => []],
    ];
}

/** Dataset Pest: satu baris per fixture tool. */
function matrixToolNames(): array
{
    return array_map(fn (string $name): array => [$name], array_keys(matrixFixtures()));
}

/**
 * Dataset Pest: tool dengan scopeMode tertentu. Dataset dibangun saat berkas dimuat
 * (sebelum app bootstrap), jadi memakai peta statis. Test "peta scope" di bawah
 * mengunci peta ini terhadap scopeMode() registry produksi.
 */
function matrixToolsWithScope(string $mode): array
{
    $byScope = [
        'branch' => [
            'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary', 'asset_lookup',
            'purchase_order_status', 'customer_outstanding', 'supplier_outstanding',
            'sales_order_status', 'tax_compliance_summary', 'crm_pipeline_summary', 'cash_flow_forecast', 'payroll_summary', 'project_profitability',
            'subscription_mrr_summary',
            'manufacturing_summary',
            'month_end_close_readiness',
        ],
        'owner' => ['my_pending_approvals', 'my_vehicle_loans'],
        'none' => ['report_link', 'search_user_guide', 'consolidation_summary', 'business_health_summary'],
    ];

    return array_map(fn (string $name): array => [$name], $byScope[$mode]);
}

/**
 * Tool draft F2 (scopeMode 'branch') yang TIDAK memakai argumen branch_id/warehouse_id
 * dan tidak punya penanda cabang pada hasilnya. Diuji terpisah di AssistantDraftActionsTest.
 *
 * @return list<array{0: string}>
 */
function matrixDraftTools(): array
{
    return array_map(fn (string $name): array => [$name], [
        'draft_vehicle_loan', 'draft_purchase_request', 'draft_sales_quotation', 'draft_sales_order',
    ]);
}

/**
 * Penanda yang muncul di hasil tool untuk cabang A dan B. Tiap tool hanya
 * memproyeksikan entitasnya sendiri, jadi penanda dipilih per tool.
 *
 * @return array{a: string, b: string}
 */
function matrixProbe(string $tool): array
{
    return match ($tool) {
        'asset_lookup' => ['a' => 'MTX-A-001', 'b' => 'MTX-B-001'],
        'purchase_order_status' => ['a' => 'PO-MTX-A', 'b' => 'PO-MTX-B'],
        'stock_on_hand' => ['a' => 'Gudang Cabang A', 'b' => 'Gudang Cabang B'],
        'sales_order_status' => ['a' => 'SO-MTX-A', 'b' => 'SO-MTX-B'],
        'crm_pipeline_summary' => ['a' => 'Peluang Cabang A', 'b' => 'Peluang Cabang B'],
        // Agregat pajak tanpa identitas: penanda berupa total DPP unik per cabang.
        'tax_compliance_summary' => ['a' => '111111.00', 'b' => '222222.00'],
        // Agregat arus kas: penyesuaian manual per cabang muncul sebagai total `by_source.adjustment` unik.
        'cash_flow_forecast' => ['a' => '7777701.00', 'b' => '7777702.00'],
        // Agregat payroll tanpa identitas: penanda berupa total bruto unik per cabang.
        'payroll_summary' => ['a' => '3333333.33', 'b' => '4444444.44'],
        // Agregat proyek tanpa identitas: penanda berupa total nilai kontrak unik per cabang.
        'project_profitability' => ['a' => '111111111.00', 'b' => '222222222.00'],
        // Agregat langganan: MRR unik per cabang (harga satuan x kuantitas, bulanan).
        'subscription_mrr_summary' => ['a' => '3333301.00', 'b' => '3333302.00'],
        // Agregat manufaktur: biaya bahan perintah produksi berjalan unik per cabang.
        'manufacturing_summary' => ['a' => '3333301.00', 'b' => '4444402.00'],
        // Agregat kesiapan tutup buku: jumlah jurnal draft unik per cabang (A=1, B=2).
        'month_end_close_readiness' => ['a' => '"draft_journal_entries":1', 'b' => '"draft_journal_entries":2'],
        default => ['a' => 'Mitra Cabang A', 'b' => 'Mitra Cabang B'],
    };
}

/**
 * User dengan employee, izin (opsional), dan Employment aktif di $branch (opsional).
 *
 * @param  list<string>  $permissions
 */
function matrixUser(array $permissions = [], ?Branch $branch = null, bool $withEmployee = true): User
{
    $user = User::factory()->create();

    if (! $withEmployee) {
        return $user->refresh();
    }

    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = collect($permissions)
        ->map(fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id)
        ->all();

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

/** Izin yang cukup untuk satu tool (kosong bila tool auth-only). */
function matrixPermsFor(string $tool): array
{
    $fixture = matrixFixtures()[$tool];

    return $fixture['perm'] === null ? [] : [$fixture['perm'], ...($fixture['extra'] ?? [])];
}

/**
 * Dua cabang, masing-masing dengan aset, PO, gudang, faktur AR, dan tagihan AP
 * yang berpenanda unik per cabang.
 *
 * @return array{a: Branch, b: Branch, whB: Warehouse}
 */
function matrixTwoBranches(): array
{
    $a = Branch::factory()->create();
    $b = Branch::factory()->create();
    $whA = Warehouse::factory()->create(['branch_id' => $a->id, 'name' => 'Gudang Cabang A']);
    $whB = Warehouse::factory()->create(['branch_id' => $b->id, 'name' => 'Gudang Cabang B']);

    Asset::factory()->create(['branch_id' => $a->id, 'asset_code' => 'MTX-A-001']);
    Asset::factory()->create(['branch_id' => $b->id, 'asset_code' => 'MTX-B-001']);
    PurchaseOrder::factory()->create(['warehouse_id' => $whA->id, 'po_number' => 'PO-MTX-A']);
    PurchaseOrder::factory()->create(['warehouse_id' => $whB->id, 'po_number' => 'PO-MTX-B']);

    foreach ([$whA, $whB] as $warehouse) {
        StockMovement::factory()->create(['warehouse_id' => $warehouse->id, 'balance_after' => 10]);
    }

    foreach (['A' => $a, 'B' => $b] as $label => $branch) {
        $partner = "Mitra Cabang {$label}";

        // Penjualan, pajak, dan CRM: penanda unik per cabang (lihat matrixProbe).
        SalesOrder::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['name' => $partner])->id,
            'order_number' => $label === 'A' ? 'SO-MTX-A' : 'SO-MTX-B',
        ]);
        TaxInvoice::factory()->create([
            'branch_id' => $branch->id,
            'dpp_idr' => $label === 'A' ? 111111 : 222222,
            'tax_period_year' => 2026,
            'tax_period_month' => 1,
            'tax_date' => '2026-01-15',
        ]);
        PayrollRun::factory()->create([
            'branch_id' => $branch->id,
            'period_year' => 2026,
            'period_month' => 1,
            'total_gross' => $label === 'A' ? '3333333.33' : '4444444.44',
        ]);
        Project::factory()->create([
            'branch_id' => $branch->id,
            'contract_value' => $label === 'A' ? '111111111.00' : '222222222.00',
        ]);
        CrmOpportunity::factory()->create([
            'branch_id' => $branch->id,
            'title' => $label === 'A' ? 'Peluang Cabang A' : 'Peluang Cabang B',
            'status' => CrmOpportunity::STATUS_OPEN,
        ]);

        // Penyesuaian proyeksi arus kas: nominal unik per cabang (lihat matrixProbe).
        CashFlowForecastAdjustment::query()->create([
            'branch_id' => $branch->id,
            'scenario' => CashFlowForecastAdjustment::SCENARIO_BASE,
            'direction' => CashFlowForecastAdjustment::DIRECTION_INFLOW,
            'category' => 'other',
            'expected_date' => now()->addDays(3)->toDateString(),
            'currency' => 'IDR',
            'amount' => $label === 'A' ? '7777701.00' : '7777702.00',
            'description' => "Penyesuaian kas cabang {$label}",
            'is_active' => true,
        ]);

        // Langganan aktif: MRR unik per cabang (lihat matrixProbe).
        CustomerSubscription::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['name' => $partner])->id,
            'subscription_plan_id' => SubscriptionPlan::factory()->create(['billing_interval' => 'monthly', 'billing_interval_count' => 1])->id,
            'status' => 'active',
            'quantity' => '1.00',
            'unit_price' => $label === 'A' ? '3333301.00' : '3333302.00',
            'next_billing_date' => '2026-02-01',
        ]);

        // Perintah produksi berjalan: biaya bahan unik per cabang (lihat matrixProbe manufacturing_summary).
        ProductionOrder::factory()->inProgress()->create([
            'branch_id' => $branch->id,
            'material_cost' => $label === 'A' ? '3333301.00' : '4444402.00',
        ]);

        // Jurnal draft untuk kesiapan tutup buku: A=1, B=2 (lihat matrixProbe month_end_close_readiness).
        JournalEntry::factory()->create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'entry_date' => '2026-01-15',
            'status' => 'draft',
        ]);

        if ($label === 'B') {
            JournalEntry::factory()->create([
                'company_id' => $branch->company_id,
                'branch_id' => $branch->id,
                'entry_date' => '2026-01-15',
                'status' => 'draft',
            ]);
        }

        // Tanggal tetap sebelum as_of_date fixture agar pasti masuk perhitungan aging.
        CustomerInvoice::factory()->create([
            'branch_id' => $branch->id,
            'customer_id' => Customer::factory()->create(['name' => $partner])->id,
            'invoice_date' => '2026-01-10',
            'due_date' => '2026-01-20',
            'status' => 'sent',
        ]);
        SupplierBill::factory()->create([
            'branch_id' => $branch->id,
            'supplier_id' => Supplier::factory()->create(['name' => $partner])->id,
            'bill_date' => '2026-01-10',
            'due_date' => '2026-01-20',
            'status' => 'confirmed',
        ]);
    }

    return ['a' => $a, 'b' => $b, 'whB' => $whB];
}

/** Semua pemanggilan memakai registry produksi: satu-satunya jalur eksekusi tool. */
function matrixInvoke(string $tool, User $user, array $args = []): mixed
{
    return app(ToolRegistry::class)->invoke($tool, $user, $args);
}

/** Hasil tool sebagai string JSON, untuk asersi penanda. */
function matrixOutput(string $tool, User $user): string
{
    return (string) json_encode(matrixInvoke($tool, $user, matrixFixtures()[$tool]['args'])->data, JSON_UNESCAPED_UNICODE);
}

/** Argumen cabang B: warehouse_id untuk tool yang menerimanya, selain itu branch_id. */
function matrixForeignBranchArgs(string $tool, array $fixture): array
{
    return $tool === 'purchase_order_status'
        ? ['warehouse_id' => $fixture['whB']->id]
        : ['branch_id' => $fixture['b']->id];
}

// ---------------------------------------------------------------------------
// Guard registrasi
// ---------------------------------------------------------------------------

test('registri berisi tepat tool F1 sesuai fixture matriks', function () {
    $registered = array_keys(app(ToolRegistry::class)->all());
    $expected = array_keys(matrixFixtures());

    sort($registered);
    sort($expected);

    expect($registered)->toBe($expected)->and($registered)->toHaveCount(26);
});

test('setiap tool punya scopeMode valid dan izin atau auth-only', function (string $name) {
    $tool = app(ToolRegistry::class)->get($name);

    expect(ToolRegistry::SCOPE_MODES)->toContain($tool->scopeMode())
        ->and($tool->permissionsAny() !== [] || $tool->requiresAuthOnly())->toBeTrue();
})->with(matrixToolNames());

test('peta scope dataset matriks sama dengan scopeMode() registry produksi', function () {
    $actual = collect(app(ToolRegistry::class)->all())
        ->map(fn (AssistantTool $tool): string => $tool->scopeMode())
        ->all();

    $expected = [];

    foreach (['branch', 'owner', 'none'] as $mode) {
        foreach (matrixToolsWithScope($mode) as [$name]) {
            $expected[$name] = $mode;
        }
    }

    foreach (matrixDraftTools() as [$name]) {
        $expected[$name] = 'branch';
    }

    ksort($expected);
    ksort($actual);

    expect($expected)->toBe($actual);
});

// ---------------------------------------------------------------------------
// Invarian 1: unauthorized
// ---------------------------------------------------------------------------

test('user tanpa izin tidak melihat tool berizin di toolsForUser', function (string $name) {
    $visible = collect(app(ToolRegistry::class)->toolsForUser(matrixUser()))->pluck('function.name')->all();

    expect($visible)->not->toContain($name);
})->with(array_values(array_filter(
    matrixToolNames(),
    fn (array $row): bool => matrixFixtures()[$row[0]]['perm'] !== null,
)));

test('user tanpa izin ditolak 403 oleh invoke (tool berizin)', function (string $name) {
    matrixInvoke($name, matrixUser(), matrixFixtures()[$name]['args']);
})->with(array_values(array_filter(
    matrixToolNames(),
    fn (array $row): bool => matrixFixtures()[$row[0]]['perm'] !== null,
)))->throws(ApiErrorException::class);

// ---------------------------------------------------------------------------
// Invarian 2: branch scope
// ---------------------------------------------------------------------------

test('tool branch: user cabang A hanya mendapat data cabang A', function (string $name) {
    $fixture = matrixTwoBranches();
    $probe = matrixProbe($name);
    $user = matrixUser(matrixPermsFor($name), $fixture['a']);

    expect(matrixOutput($name, $user))->toContain($probe['a'])->not->toContain($probe['b']);
})->with(matrixToolsWithScope('branch'));

test('tool branch: branch_id atau warehouse_id cabang B ditolak 403', function (string $name) {
    $fixture = matrixTwoBranches();
    $user = matrixUser(matrixPermsFor($name), $fixture['a']);

    matrixInvoke($name, $user, matrixForeignBranchArgs($name, $fixture));
})->with(matrixToolsWithScope('branch'))->throws(ApiErrorException::class);

// ---------------------------------------------------------------------------
// Invarian 3: owner scope
// ---------------------------------------------------------------------------

test('tool owner: user A tidak pernah melihat data milik user B', function (string $name) {
    $userA = matrixUser(matrixPermsFor($name));
    $userB = matrixUser(matrixPermsFor($name));

    VehicleLoan::factory()->create(['requester_id' => $userB->id, 'purpose' => 'MILIK-B']);

    expect(matrixOutput($name, $userA))->not->toContain('MILIK-B');
})->with(matrixToolsWithScope('owner'));

// ---------------------------------------------------------------------------
// Invarian 4: employee / Employment / view_all_branches (B3)
// ---------------------------------------------------------------------------

test('tool branch: user tanpa employee ditolak 403', function (string $name) {
    matrixInvoke($name, matrixUser(matrixPermsFor($name), withEmployee: false), matrixFixtures()[$name]['args']);
})->with([...matrixToolsWithScope('branch'), ...matrixDraftTools()])->throws(ApiErrorException::class);

test('tool branch: employee tanpa Employment aktif dan tanpa view_all_branches ditolak 403', function (string $name) {
    matrixInvoke($name, matrixUser(matrixPermsFor($name)), matrixFixtures()[$name]['args']);
})->with([...matrixToolsWithScope('branch'), ...matrixDraftTools()])->throws(ApiErrorException::class);

test('tool branch: view_all_branches sukses lintas cabang walau tanpa Employment aktif', function (string $name) {
    matrixTwoBranches();
    $probe = matrixProbe($name);
    $user = matrixUser([...matrixPermsFor($name), 'view_all_branches']);

    expect(matrixOutput($name, $user))->toContain($probe['a'])->toContain($probe['b']);
})->with(array_values(array_filter(
    matrixToolsWithScope('branch'),
    // Agregat pajak/arus kas/payroll/proyek/langganan/manufaktur/kesiapan tutup buku digabung lintas cabang (bukan penanda per cabang); diuji di test khusus tool.
    fn (array $row): bool => ! in_array($row[0], ['tax_compliance_summary', 'cash_flow_forecast', 'payroll_summary', 'project_profitability', 'subscription_mrr_summary', 'manufacturing_summary', 'month_end_close_readiness'], true),
)));

// ---------------------------------------------------------------------------
// Invarian 6: queue worker tanpa Auth::user()
// ---------------------------------------------------------------------------

test('semua tool berhasil dipanggil saat Auth::user() null (queue worker)', function () {
    $fixture = matrixTwoBranches();
    $permissions = array_values(array_unique(array_merge(
        array_filter(array_column(matrixFixtures(), 'perm')),
        ...array_column(matrixFixtures(), 'extra'),
    )));
    $user = matrixUser([...$permissions, 'view_all_branches'], $fixture['a']);

    Auth::logout();

    expect(Auth::user())->toBeNull();

    $failures = [];

    foreach (matrixFixtures() as $name => $row) {
        try {
            matrixInvoke($name, $user, $row['args']);
        } catch (Throwable $e) {
            $failures[$name] = $e::class . ': ' . $e->getMessage();
        }
    }

    expect($failures)->toBe([]);
});

// ---------------------------------------------------------------------------
// PersonPseudonymizer di AssistantOrchestrator
// ---------------------------------------------------------------------------

test('pseudonimisasi aktif: LLM hanya menerima token P1 dan jawaban tersimpan dipulihkan', function () {
    Setting::set('assistant_pseudonymize_people', true);

    $user = User::factory()->create(['name' => 'Budi Santoso']);
    $conversation = AssistantConversation::factory()->create(['user_id' => $user->id, 'locale' => 'id']);
    AssistantMessage::factory()->fromUser()->create([
        'conversation_id' => $conversation->id,
        'content' => 'Tagihan untuk Budi Santoso mana?',
        'status' => AssistantMessage::STATUS_DONE,
    ]);
    $message = AssistantMessage::factory()->fromAssistant()->create([
        'conversation_id' => $conversation->id,
        'status' => AssistantMessage::STATUS_RUNNING,
    ]);

    $llm = (new FakeLlmClient)->pushResponse('Tagihan P1 sudah siap, P1.');

    app()->instance(LlmClient::class, $llm);

    $result = app(AssistantOrchestrator::class)->run($message, $user);

    $sent = json_encode($llm->recordedRequests()[0]['messages'], JSON_UNESCAPED_UNICODE);

    expect($sent)->not->toContain('Budi Santoso')
        ->and($sent)->toContain('P1')
        ->and($result->status)->toBe(AssistantMessage::STATUS_DONE)
        ->and($result->content)->toBe('Tagihan Budi Santoso sudah siap, Budi Santoso.');
});
