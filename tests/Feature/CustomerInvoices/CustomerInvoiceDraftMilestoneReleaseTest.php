<?php

use App\Actions\CustomerInvoices\DeleteDraftCustomerInvoiceAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('customer-invoices');

/*
 * Regresi #2032: faktur termin yang dihapus atau dibatalkan selagi draf harus melepas terminnya (proyek maupun pesanan
 * penjualan) supaya bisa ditagih lagi. Termin di faktur yang sudah dikirim tidak boleh berubah.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-03-15 09:00:00');

    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $account = fn (string $code, string $type, string $normalBalance): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => $type,
        'normal_balance' => $normalBalance,
        'is_active' => true,
    ]);

    $account('11200', 'asset', 'debit');
    $account('11410', 'asset', 'debit');
    $account('21310', 'liability', 'credit');
    $this->revenue = $account('41000', 'revenue', 'credit');
    $this->branch = Branch::factory()->create();

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'project', 'project.bill',
        'sales_order', 'sales_order.edit',
        'customer_invoice', 'customer_invoice.edit', 'customer_invoice.delete',
    ]));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Proyek dengan dua termin tercapai: Rp30.000.000 dan Rp20.000.000.
 *
 * @return array{project: Project, first: ProjectMilestone, second: ProjectMilestone}
 */
function milestoneReleaseProject(Branch $branch): array
{
    $project = Project::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $branch->id])->id,
        'billing_type' => 'milestone',
        'contract_value' => '50000000.00',
    ]);
    $milestone = fn (int $sequence, string $amount): ProjectMilestone => ProjectMilestone::factory()->create([
        'project_id' => $project->id,
        'sequence' => $sequence,
        'status' => 'achieved',
        'amount' => $amount,
    ]);

    return ['project' => $project, 'first' => $milestone(1, '30000000.00'), 'second' => $milestone(2, '20000000.00')];
}

function milestoneReleaseBillProject(ProjectMilestone $milestone): CustomerInvoice
{
    $id = postJson("/api/projects/{$milestone->project->ulid}/bill", [
        'invoice_date' => '2026-03-15',
        'milestone_ids' => [$milestone->id],
    ])->assertCreated()->json('data.id');

    return CustomerInvoice::query()->findOrFail($id);
}

/**
 * Pesanan mode termin senilai Rp10.000.000: uang muka 30% dan pelunasan 70%.
 *
 * @param  array<string, mixed>  $line  Kolom baris pesanan (bawaan: jasa)
 * @return array{order: SalesOrder, first: SalesOrderBillingMilestone, second: SalesOrderBillingMilestone}
 */
function milestoneReleaseOrder(Branch $branch, Account $revenue, array $line = []): array
{
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'customer_id' => Customer::factory()->active()->create(['branch_id' => $branch->id])->id,
        'billing_mode' => SalesOrder::BILLING_MODE_MILESTONE,
        'status' => SalesOrder::STATUS_CONFIRMED,
        'subtotal' => '10000000.00',
        'grand_total' => '10000000.00',
    ]);
    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->service()->create(['branch_id' => $branch->id])->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_SERVICE,
        'account_id' => $revenue->id,
        'quantity' => '1.00',
        'unit_price' => '10000000.00',
        'line_total' => '10000000.00',
        ...$line,
    ]);
    $milestone = fn (int $sequence, string $name, string $percentage, string $amount): SalesOrderBillingMilestone => SalesOrderBillingMilestone::factory()->create([
        'sales_order_id' => $order->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'sequence' => $sequence,
        'name' => $name,
        'percentage' => $percentage,
        'amount' => $amount,
    ]);

    return [
        'order' => $order,
        'first' => $milestone(1, 'Uang Muka 30%', '30.00', '3000000.00'),
        'second' => $milestone(2, 'Serah Terima 70%', '70.00', '7000000.00'),
    ];
}

function milestoneReleaseBillOrder(SalesOrderBillingMilestone $milestone): CustomerInvoice
{
    $id = postJson("/api/sales-orders/{$milestone->salesOrder->ulid}/milestones/{$milestone->ulid}/bill")
        ->assertCreated()->json('data.id');

    return CustomerInvoice::query()->findOrFail($id);
}

/**
 * Hapus faktur, atau ubah statusnya menjadi cancelled/void.
 */
function milestoneReleaseUndo(CustomerInvoice $invoice, string $action): TestResponse
{
    return $action === 'delete'
        ? deleteJson("/api/customer-invoices/{$invoice->ulid}")
        : putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => $action]);
}

/**
 * @return array{0: string, 1: int|null} [status, faktur penagih]
 */
function milestoneReleaseState(ProjectMilestone|SalesOrderBillingMilestone $milestone): array
{
    $milestone->refresh();

    return [$milestone->status, $milestone->customer_invoice_id];
}

/**
 * @return array{0: string, 1: string} [billed_amount, status]
 */
function milestoneReleaseOrderState(SalesOrder $order): array
{
    $order->refresh();

    return [(string) $order->billed_amount, $order->status];
}

test('faktur termin proyek yang batal selagi draf melepas terminnya sehingga bisa ditagih lagi', function (string $action) {
    ['first' => $first, 'second' => $second] = milestoneReleaseProject($this->branch);
    $draft = milestoneReleaseBillProject($first);
    $other = milestoneReleaseBillProject($second);

    milestoneReleaseUndo($draft, $action)->assertSuccessful();

    expect(milestoneReleaseState($first))->toBe(['achieved', null])
        ->and(milestoneReleaseState($second))->toBe(['billed', $other->id]);

    $replacement = milestoneReleaseBillProject($first);

    expect((string) $replacement->subtotal)->toBe('30000000.00')
        ->and(milestoneReleaseState($first))->toBe(['billed', $replacement->id]);

    // Permintaan yang terulang untuk faktur lama tidak melepas termin yang sudah ditagih faktur penggantinya.
    milestoneReleaseUndo($draft, $action);

    expect(milestoneReleaseState($first))->toBe(['billed', $replacement->id]);
})->with(['delete', 'cancelled', 'void']);

test('termin proyek yang dilepas bisa disunting lagi', function () {
    ['project' => $project, 'first' => $first] = milestoneReleaseProject($this->branch);
    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, [
        'project', 'project.bill', 'project.edit', 'customer_invoice', 'customer_invoice.delete',
    ]));
    $draft = milestoneReleaseBillProject($first);
    $payload = ['sequence' => 1, 'name' => 'Termin 1 - Uang Muka', 'amount' => '25000000.00', 'status' => 'achieved'];
    $url = "/api/projects/{$project->ulid}/milestones/{$first->ulid}";

    putJson($url, $payload)->assertUnprocessable()->assertJsonPath('error_code', 'projects.milestone_billed');
    deleteJson("/api/customer-invoices/{$draft->ulid}")->assertNoContent();
    putJson($url, $payload)->assertOk();

    expect((string) milestoneReleaseBillProject($first->refresh())->subtotal)->toBe('25000000.00');
});

test('menyunting faktur termin draf tanpa membatalkannya tidak melepas termin', function () {
    ['first' => $projectMilestone] = milestoneReleaseProject($this->branch);
    ['order' => $order, 'first' => $orderMilestone] = milestoneReleaseOrder($this->branch, $this->revenue);
    $projectDraft = milestoneReleaseBillProject($projectMilestone);
    $orderDraft = milestoneReleaseBillOrder($orderMilestone);

    foreach ([$projectDraft, $orderDraft] as $draft) {
        putJson("/api/customer-invoices/{$draft->ulid}", ['status' => 'draft', 'notes' => 'Kirim ke bagian keuangan'])->assertOk();
    }

    expect(milestoneReleaseState($projectMilestone))->toBe(['billed', $projectDraft->id])
        ->and(milestoneReleaseState($orderMilestone))->toBe(['invoiced', $orderDraft->id])
        ->and(milestoneReleaseOrderState($order))->toBe(['3000000.00', SalesOrder::STATUS_PARTIALLY_BILLED]);
});

test('faktur termin pesanan yang batal selagi draf melepas termin dan nilainya sehingga bisa ditagih lagi', function (string $action) {
    ['order' => $order, 'first' => $first, 'second' => $second] = milestoneReleaseOrder($this->branch, $this->revenue);
    $draft = milestoneReleaseBillOrder($first);
    $other = milestoneReleaseBillOrder($second);
    $completed = ['10000000.00', SalesOrder::STATUS_COMPLETED];

    expect(milestoneReleaseOrderState($order))->toBe($completed);

    milestoneReleaseUndo($draft, $action)->assertSuccessful();

    expect(milestoneReleaseState($first))->toBe(['pending', null])
        ->and(milestoneReleaseState($second))->toBe(['invoiced', $other->id])
        ->and(milestoneReleaseOrderState($order))->toBe(['7000000.00', SalesOrder::STATUS_PARTIALLY_BILLED]);

    $replacement = milestoneReleaseBillOrder($first);

    expect((string) $replacement->grand_total)->toBe('3000000.00')
        ->and(milestoneReleaseOrderState($order))->toBe($completed);

    // Permintaan yang terulang untuk faktur lama tidak mengurangi dua kali.
    milestoneReleaseUndo($draft, $action);

    expect(milestoneReleaseState($first))->toBe(['invoiced', $replacement->id])
        ->and(milestoneReleaseOrderState($order))->toBe($completed);
})->with(['delete', 'cancelled', 'void']);

test('melepas satu-satunya termin tertagih mengembalikan pesanan ke status pengirimannya', function (string $delivered, string $status) {
    ['order' => $order, 'first' => $first] = milestoneReleaseOrder($this->branch, $this->revenue, [
        'product_id' => Product::factory()->finishedGood()->create(['branch_id' => $this->branch->id])->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
        'quantity' => '10.00',
        'delivered_quantity' => $delivered,
        'unit_price' => '1000000.00',
    ]);
    $draft = milestoneReleaseBillOrder($first);

    // Harga draf boleh berubah; yang dilepas tetap nilai termin yang dulu dicatat di pesanan.
    putJson("/api/customer-invoices/{$draft->ulid}", ['items' => [[
        'account_id' => $this->revenue->id,
        'description' => 'Uang Muka 30%',
        'quantity' => 1,
        'unit_price' => 2500000,
    ]]])->assertOk();
    deleteJson("/api/customer-invoices/{$draft->ulid}")->assertNoContent();

    expect(milestoneReleaseOrderState($order))->toBe(['0.00', $status]);
})->with([
    'belum dikirim' => ['0.00', SalesOrder::STATUS_CONFIRMED],
    'dikirim sebagian' => ['4.00', SalesOrder::STATUS_PARTIALLY_DELIVERED],
    'dikirim penuh' => ['10.00', SalesOrder::STATUS_DELIVERED],
]);

test('termin di faktur yang sudah dijurnal tetap tertagih walau faktur dibatalkan', function (string $action, int $responseStatus) {
    ['first' => $projectMilestone] = milestoneReleaseProject($this->branch);
    ['order' => $order, 'first' => $orderMilestone] = milestoneReleaseOrder($this->branch, $this->revenue);
    $projectInvoice = milestoneReleaseBillProject($projectMilestone);
    $orderInvoice = milestoneReleaseBillOrder($orderMilestone);

    foreach ([$projectInvoice, $orderInvoice] as $invoice) {
        putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
        expect($invoice->refresh()->journal_entry_id)->not->toBeNull();

        milestoneReleaseUndo($invoice, $action)->assertStatus($responseStatus);
    }

    expect(milestoneReleaseState($projectMilestone))->toBe(['billed', $projectInvoice->id])
        ->and(milestoneReleaseState($orderMilestone))->toBe(['invoiced', $orderInvoice->id])
        ->and(milestoneReleaseOrderState($order))->toBe(['3000000.00', SalesOrder::STATUS_PARTIALLY_BILLED]);
})->with([
    'hapus ditolak' => ['delete', 422],
    'dibatalkan' => ['cancelled', 200],
    'di-void' => ['void', 200],
]);

test('termin di faktur terkirim tanpa jurnal (data lama) tidak ikut dilepas', function () {
    ['first' => $projectMilestone] = milestoneReleaseProject($this->branch);
    ['order' => $order, 'first' => $orderMilestone] = milestoneReleaseOrder($this->branch, $this->revenue);
    $projectInvoice = milestoneReleaseBillProject($projectMilestone);
    $orderInvoice = milestoneReleaseBillOrder($orderMilestone);

    foreach ([$projectInvoice, $orderInvoice] as $invoice) {
        $invoice->forceFill(['status' => 'sent'])->save();
        putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'cancelled'])->assertOk();
    }

    expect(milestoneReleaseState($projectMilestone))->toBe(['billed', $projectInvoice->id])
        ->and(milestoneReleaseState($orderMilestone))->toBe(['invoiced', $orderInvoice->id])
        ->and(milestoneReleaseOrderState($order))->toBe(['3000000.00', SalesOrder::STATUS_PARTIALLY_BILLED]);
});

test('faktur termin yang terkirim di tengah permintaan hapus mempertahankan terminnya', function () {
    ['first' => $projectMilestone] = milestoneReleaseProject($this->branch);
    ['order' => $order, 'first' => $orderMilestone] = milestoneReleaseOrder($this->branch, $this->revenue);
    $staleProjectDraft = milestoneReleaseBillProject($projectMilestone);
    $staleOrderDraft = milestoneReleaseBillOrder($orderMilestone);

    foreach ([$staleProjectDraft, $staleOrderDraft] as $staleDraft) {
        putJson("/api/customer-invoices/{$staleDraft->ulid}", ['status' => 'sent'])->assertOk();

        expect($staleDraft->status)->toBe('draft')
            ->and(fn () => app(DeleteDraftCustomerInvoiceAction::class)->execute($staleDraft))->toThrow(ValidationException::class);
    }

    expect(milestoneReleaseState($projectMilestone))->toBe(['billed', $staleProjectDraft->id])
        ->and(milestoneReleaseState($orderMilestone))->toBe(['invoiced', $staleOrderDraft->id])
        ->and(milestoneReleaseOrderState($order))->toBe(['3000000.00', SalesOrder::STATUS_PARTIALLY_BILLED]);
});
