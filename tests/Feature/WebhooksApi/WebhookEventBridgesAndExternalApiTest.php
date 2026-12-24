<?php

use App\Actions\CustomerInvoices\DeleteDraftCustomerInvoiceAction;
use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\ApiKey;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\DeliveryOrder;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\IntercompanyTransaction;
use App\Models\JournalEntry;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\SalesOrder;
use App\Models\SubscriptionBillingRecord;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\DomainEventWebhookPublisher;
use App\Services\Webhooks\WebhookDispatcher;
use App\Services\Webhooks\WebhookPayloadSerializer;
use App\Support\ApiKeys\FieldAllowlistFilter;
use App\Support\Webhooks\WebhookEvents;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('webhooks-api');

/**
 * Penanda PII yang sengaja ditanam di data sumber (prefix; sisanya nomor urut agar kolom unik tetap valid).
 * Tidak boleh muncul di payload webhook maupun API eksternal.
 */
const WB_PII = [
    'nik' => '317409123456',
    'npwp' => '092542943407',
    'email' => 'rahasia.pelanggan.',
    'phone' => '08129988',
    'address' => 'Jl. Rahasia Pribadi No. 99',
    'bank' => '1234567890123',
    'name' => 'Pelanggan Rahasia Santoso',
    'note' => 'catatan-internal-rahasia',
];

beforeEach(function () {
    Http::preventStrayRequests();
    Queue::fake();
});

/**
 * Dua perusahaan terpisah (A = default, B = baru), masing-masing punya satu cabang.
 *
 * @return array{a: Company, b: Company, branchA: Branch, branchB: Branch}
 */
function wbTenants(): array
{
    $a = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $b = Company::factory()->create();

    return [
        'a' => $a,
        'b' => $b,
        'branchA' => Branch::factory()->create(['company_id' => $a->id]),
        'branchB' => Branch::factory()->create(['company_id' => $b->id]),
    ];
}

/**
 * @param  list<string>|null  $events
 */
function wbEndpoint(Company $company, ?array $events = null, array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::factory()->create($attributes + [
        'company_id' => $company->id,
        'events' => $events ?? array_values(array_diff(WebhookEvents::ALLOWED, [WebhookEvents::WEBHOOK_PING])),
    ]);
}

function wbCustomer(Company $company, Branch $branch): Customer
{
    static $sequence = 0;
    $n = str_pad((string) ++$sequence, 4, '0', STR_PAD_LEFT);

    return Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => WB_PII['name'],
        'email' => WB_PII['email'] . $n . '@example.com',
        'phone' => WB_PII['phone'] . $n,
        'address' => WB_PII['address'],
        'nik' => WB_PII['nik'] . $n,
        'npwp_16' => WB_PII['npwp'] . $n,
        'notes' => WB_PII['note'],
    ]);
}

function wbSalesOrder(Company $company, Branch $branch, ?Customer $customer = null): SalesOrder
{
    return SalesOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => ($customer ?? wbCustomer($company, $branch))->id,
        'grand_total' => '1500000.00',
        'notes' => WB_PII['note'],
        'payment_terms' => 'NIK ' . WB_PII['nik'] . '9999',
    ]);
}

function wbInvoice(Company $company, Branch $branch, string $status = 'sent'): CustomerInvoice
{
    return CustomerInvoice::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => wbCustomer($company, $branch)->id,
        'invoice_number' => 'INV-WB-' . fake()->unique()->numerify('######'),
        'status' => $status,
        'grand_total' => '2000000.00',
        'amount_received' => '0.00',
        'amount_due' => '2000000.00',
        'notes' => WB_PII['note'],
    ]);
}

function wbSubscription(Company $company, Branch $branch, array $attributes = []): CustomerSubscription
{
    return CustomerSubscription::factory()->active()->create($attributes + [
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'subscription_number' => 'SUB-WB-' . fake()->unique()->numerify('######'),
        'customer_id' => wbCustomer($company, $branch)->id,
        'quantity' => '2.00',
        'unit_price' => '750000.00',
        'notes' => WB_PII['note'],
    ]);
}

function wbProductionOrder(Company $company, Branch $branch, string $status = 'in_progress'): ProductionOrder
{
    return ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'status' => $status,
        'quantity' => '100.00',
        'notes' => WB_PII['note'],
    ]);
}

function wbProject(Company $company, Branch $branch, array $attributes = []): Project
{
    return Project::factory()->create($attributes + [
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => wbCustomer($company, $branch)->id,
        'description' => WB_PII['note'],
    ]);
}

/**
 * @return array{0: DeliveryOrder, 1: SalesOrder}
 */
function wbDeliveryOrder(Company $company, Branch $branch): array
{
    $order = wbSalesOrder($company, $branch);

    $delivery = DeliveryOrder::query()->create([
        'delivery_number' => 'DO-WB-' . fake()->unique()->numerify('######'),
        'sales_order_id' => $order->id,
        'customer_id' => $order->customer_id,
        'branch_id' => $branch->id,
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id])->id,
        'company_id' => $company->id,
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'delivery_date' => '2026-06-15',
        'shipping_address' => WB_PII['address'],
        'driver_name' => WB_PII['name'],
        'status' => DeliveryOrder::STATUS_DRAFT,
    ]);

    return [$delivery, $order];
}

function wbIntercompany(Company $source, Company $target, Branch $sourceBranch, Branch $targetBranch): IntercompanyTransaction
{
    $currency = Currency::query()->firstOrCreate(
        ['code' => 'IDR'],
        ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
    );

    return IntercompanyTransaction::query()->create([
        'transaction_number' => 'IC-WB-' . fake()->unique()->numerify('######'),
        'source_company_id' => $source->id,
        'target_company_id' => $target->id,
        'source_branch_id' => $sourceBranch->id,
        'target_branch_id' => $targetBranch->id,
        'transaction_type' => 'sale',
        'transaction_date' => '2026-06-15',
        'currency_id' => $currency->id,
        'amount' => '5000000.00',
        'status' => IntercompanyTransaction::STATUS_APPROVED,
        'description' => WB_PII['note'],
    ]);
}

/**
 * @return Collection<int, WebhookDelivery>
 */
function wbDeliveries(?string $event = null)
{
    return WebhookDelivery::query()
        ->when($event !== null, fn ($q) => $q->where('event', $event))
        ->orderBy('id')
        ->get();
}

/**
 * Picu seluruh 8 event bisnis untuk satu perusahaan lewat transisi domain nyata (observer / action).
 *
 * @param  array{a: Company, b: Company, branchA: Branch, branchB: Branch}  $t
 */
function wbFireAllEvents(Company $company, Branch $branch, Company $counterparty, Branch $counterBranch): void
{
    wbSalesOrder($company, $branch)->forceFill(['status' => SalesOrder::STATUS_CONFIRMED, 'confirmed_at' => now()])->save();

    [$delivery] = wbDeliveryOrder($company, $branch);
    $delivery->forceFill(['status' => DeliveryOrder::STATUS_DISPATCHED, 'dispatched_at' => now()])->save();

    $invoice = wbInvoice($company, $branch);
    $invoice->forceFill(['journal_entry_id' => JournalEntry::factory()->create()->id])->save();
    $invoice->forceFill(['status' => 'paid', 'amount_received' => '2000000.00', 'amount_due' => '0.00'])->save();

    SubscriptionBillingRecord::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_subscription_id' => wbSubscription($company, $branch)->id,
        'customer_invoice_id' => wbInvoice($company, $branch)->id,
    ]);

    wbProductionOrder($company, $branch)->forceFill(['status' => ProductionOrder::STATUS_COMPLETED, 'actual_end_date' => '2026-06-20'])->save();

    $project = wbProject($company, $branch);
    $milestone = ProjectMilestone::factory()->create(['project_id' => $project->id, 'status' => ProjectMilestone::STATUS_BILLED, 'customer_invoice_id' => $invoice->id]);
    app(DomainEventWebhookPublisher::class)->projectMilestoneBilled($project, $milestone);

    $ic = wbIntercompany($company, $counterparty, $branch, $counterBranch);
    $ic->forceFill([
        'status' => IntercompanyTransaction::STATUS_POSTED,
        'source_journal_entry_id' => JournalEntry::factory()->create(['entry_number' => 'JV-IC-SRC-0001', 'journal_type' => 'system'])->id,
        'target_journal_entry_id' => JournalEntry::factory()->create(['entry_number' => 'JV-IC-TGT-0001', 'journal_type' => 'system'])->id,
    ])->save();
}

describe('jembatan event domain -> webhook', function () {
    it('men-dispatch DispatchWebhookDeliveryJob untuk seluruh 8 event bisnis dengan payload non-PII', function () {
        $t = wbTenants();
        wbEndpoint($t['a']);

        wbFireAllEvents($t['a'], $t['branchA'], $t['b'], $t['branchB']);

        $deliveries = wbDeliveries();
        $expected = array_values(array_diff(WebhookEvents::ALLOWED, [WebhookEvents::WEBHOOK_PING]));

        expect($deliveries->pluck('event')->unique()->values()->all())->toEqualCanonicalizing($expected);
        Queue::assertPushed(DispatchWebhookDeliveryJob::class, fn ($job) => $deliveries->pluck('id')->contains($job->deliveryId));

        foreach ($deliveries as $delivery) {
            $data = $delivery->payload['data'];
            $json = json_encode($delivery->payload);

            // Hanya field daftar-putih event itu; tidak ada toArray().
            expect(array_diff(array_keys($data), WebhookPayloadSerializer::ALLOWED_FIELDS[$delivery->event]))->toBe([], "{$delivery->event} membawa field di luar daftar putih");

            foreach (WB_PII as $label => $marker) {
                expect($json)->not->toContain($marker, "{$delivery->event} membocorkan {$label}");
            }

            expect($json)->not->toMatch('/"(nik|npwp\w*|email|phone|telepon|address|alamat|bank\w*|rekening|salary|gaji|notes|description)"/i');
        }
    });

    it('memuat identitas dokumen, nominal, status dan tanggal pada tiap event', function () {
        $t = wbTenants();
        wbEndpoint($t['a']);

        wbFireAllEvents($t['a'], $t['branchA'], $t['b'], $t['branchB']);

        $so = wbDeliveries('sales_order.confirmed')->sole()->payload['data'];
        expect($so)->toHaveKeys(['ulid', 'order_number', 'status', 'grand_total'])
            ->and($so['status'])->toBe('confirmed')
            ->and($so['grand_total'])->toBe('1500000.00');

        $paid = wbDeliveries('customer_invoice.paid')->sole()->payload['data'];
        expect($paid['status'])->toBe('paid')->and($paid['amount_due'])->toBe('0.00');

        expect(wbDeliveries('customer_invoice.posted')->sole()->payload['data'])->toHaveKeys(['invoice_number', 'grand_total'])
            ->and(wbDeliveries('production_order.completed')->sole()->payload['data'])->toHaveKeys(['ulid', 'order_number', 'status'])
            ->and(wbDeliveries('project.milestone_billed')->sole()->payload['data'])->toHaveKeys(['ulid', 'project_number', 'amount', 'status'])
            ->and(wbDeliveries('delivery_order.dispatched')->sole()->payload['data']['status'])->toBe('dispatched')
            ->and(wbDeliveries('subscription.invoiced')->sole()->payload['data'])->toHaveKeys(['ulid', 'total', 'billing_period_start']);
    });

    it('event Perusahaan A hanya menjangkau endpoint Perusahaan A (0 delivery ke Perusahaan B)', function () {
        $t = wbTenants();
        $endpointA = wbEndpoint($t['a']);
        $endpointB = wbEndpoint($t['b']);

        // Seluruh event bersumber dari A; lawan intercompany adalah perusahaan lain (C) tanpa endpoint.
        $c = Company::factory()->create();
        wbFireAllEvents($t['a'], $t['branchA'], $c, Branch::factory()->create(['company_id' => $c->id]));

        expect(WebhookDelivery::query()->where('webhook_endpoint_id', $endpointB->id)->count())->toBe(0)
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $endpointA->id)->count())->toBe(8)
            ->and(wbDeliveries()->pluck('company_id')->unique()->values()->all())->toBe([$t['a']->id]);
    });

    it('event Perusahaan B tidak pernah memicu endpoint Perusahaan A', function () {
        $t = wbTenants();
        $endpointA = wbEndpoint($t['a']);
        $endpointB = wbEndpoint($t['b']);

        wbSalesOrder($t['b'], $t['branchB'])->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();

        expect(WebhookDelivery::query()->where('webhook_endpoint_id', $endpointA->id)->count())->toBe(0)
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $endpointB->id)->count())->toBe(1);
    });

    it('intercompany.posted terkirim per perusahaan peserta dengan jurnal cermin masing-masing saja', function () {
        $t = wbTenants();
        $c = Company::factory()->create();
        $endpointA = wbEndpoint($t['a'], [WebhookEvents::INTERCOMPANY_POSTED]);
        $endpointB = wbEndpoint($t['b'], [WebhookEvents::INTERCOMPANY_POSTED]);
        $endpointC = wbEndpoint($c, [WebhookEvents::INTERCOMPANY_POSTED]);

        $ic = wbIntercompany($t['a'], $t['b'], $t['branchA'], $t['branchB']);
        $ic->forceFill([
            'status' => IntercompanyTransaction::STATUS_POSTED,
            'source_journal_entry_id' => JournalEntry::factory()->create(['entry_number' => 'JV-IC-SRC-0002'])->id,
            'target_journal_entry_id' => JournalEntry::factory()->create(['entry_number' => 'JV-IC-TGT-0002'])->id,
        ])->save();

        $forA = WebhookDelivery::query()->where('webhook_endpoint_id', $endpointA->id)->sole();
        $forB = WebhookDelivery::query()->where('webhook_endpoint_id', $endpointB->id)->sole();

        expect($forA->payload['data']['entry_number'])->toBe('JV-IC-SRC-0002')
            ->and($forB->payload['data']['entry_number'])->toBe('JV-IC-TGT-0002')
            ->and(json_encode($forA->payload))->not->toContain('JV-IC-TGT-0002')
            ->and(json_encode($forB->payload))->not->toContain('JV-IC-SRC-0002')
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $endpointC->id)->count())->toBe(0);
    });

    it('hanya mengirim ke endpoint aktif yang berlangganan event dan cocok cabang', function () {
        $t = wbTenants();
        $subscribed = wbEndpoint($t['a'], [WebhookEvents::SALES_ORDER_CONFIRMED]);
        wbEndpoint($t['a'], [WebhookEvents::CUSTOMER_INVOICE_PAID]);
        wbEndpoint($t['a'], [WebhookEvents::SALES_ORDER_CONFIRMED], ['is_active' => false]);
        wbEndpoint($t['a'], [WebhookEvents::SALES_ORDER_CONFIRMED], ['branch_id' => Branch::factory()->create(['company_id' => $t['a']->id])->id]);
        $sameBranch = wbEndpoint($t['a'], [WebhookEvents::SALES_ORDER_CONFIRMED], ['branch_id' => $t['branchA']->id]);

        wbSalesOrder($t['a'], $t['branchA'])->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();

        expect(wbDeliveries()->pluck('webhook_endpoint_id')->all())->toEqualCanonicalizing([$subscribed->id, $sameBranch->id]);
    });

    it('hanya bereaksi pada transisi: simpan ulang tanpa perubahan status tidak mengirim ulang', function () {
        $t = wbTenants();
        wbEndpoint($t['a'], [WebhookEvents::SALES_ORDER_CONFIRMED, WebhookEvents::CUSTOMER_INVOICE_PAID]);

        $order = wbSalesOrder($t['a'], $t['branchA']);
        $order->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();
        $order->forceFill(['notes' => 'ubah catatan'])->save();
        $order->forceFill(['status' => SalesOrder::STATUS_PARTIALLY_DELIVERED])->save();

        // Catatan kegagalan penagihan tanpa faktur bukan "invoiced".
        SubscriptionBillingRecord::factory()->create(['company_id' => $t['a']->id, 'customer_invoice_id' => null]);

        expect(wbDeliveries('sales_order.confirmed'))->toHaveCount(1)
            ->and(wbDeliveries('subscription.invoiced'))->toHaveCount(0);
    });

    it('tidak melakukan HTTP sinkron saat event terjadi; hanya mengantre job', function () {
        $t = wbTenants();
        wbEndpoint($t['a']);
        Http::fake();

        wbFireAllEvents($t['a'], $t['branchA'], $t['b'], $t['branchB']);

        Http::assertNothingSent();
        Queue::assertPushed(DispatchWebhookDeliveryJob::class);
        expect(wbDeliveries()->every(fn (WebhookDelivery $d) => $d->status === WebhookDelivery::STATUS_PENDING && $d->attempts === 0))->toBeTrue();
    });

    it('menandai job afterCommit agar tidak jalan sebelum transaksi bisnis commit', function () {
        expect((new DispatchWebhookDeliveryJob(1))->afterCommit)->toBeTrue();
    });

    it('kegagalan bridge dilaporkan dan tidak menggagalkan transaksi bisnis', function () {
        $t = wbTenants();
        $dispatcher = Mockery::mock(WebhookDispatcher::class);
        $dispatcher->shouldReceive('dispatchEvent')->andThrow(new RuntimeException('antrean mati'));
        $order = wbSalesOrder($t['a'], $t['branchA']);
        $order->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->saveQuietly();

        (new DomainEventWebhookPublisher($dispatcher))->salesOrderConfirmed($order);

        expect($order->refresh()->status)->toBe('confirmed');
    });

    it('idempoten: kejadian yang sama dua kali tidak membuat delivery ganda', function () {
        $t = wbTenants();
        wbEndpoint($t['a'], [WebhookEvents::SALES_ORDER_CONFIRMED]);
        $order = wbSalesOrder($t['a'], $t['branchA']);
        $order->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();

        app(DomainEventWebhookPublisher::class)->salesOrderConfirmed($order->refresh());

        expect(wbDeliveries('sales_order.confirmed'))->toHaveCount(1);
    });

    it('penagihan milestone proyek (BillProjectAction) mengantre project.milestone_billed untuk perusahaan proyek saja', function () {
        $this->seed(CoaSeeder::class);
        $this->seed(CurrencySeeder::class);
        $t = wbTenants();
        $endpointA = wbEndpoint($t['a'], [WebhookEvents::PROJECT_MILESTONE_BILLED]);
        $endpointB = wbEndpoint($t['b'], [WebhookEvents::PROJECT_MILESTONE_BILLED]);

        $project = wbProject($t['a'], $t['branchA'], ['billing_type' => 'milestone', 'contract_value' => '100000000.00']);
        $milestone = ProjectMilestone::factory()->create(['project_id' => $project->id, 'sequence' => 1, 'status' => 'achieved', 'amount' => '30000000.00']);

        $user = createTestUserWithPermissions(['project', 'project.bill']);
        Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $t['a']->id, 'branch_id' => $t['branchA']->id, 'is_current' => true]);
        Sanctum::actingAs($user, ['*']);

        postJson("/api/projects/{$project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated();

        $delivery = WebhookDelivery::query()->where('event', 'project.milestone_billed')->sole();

        expect($delivery->webhook_endpoint_id)->toBe($endpointA->id)
            ->and($delivery->payload['data']['ulid'])->toBe($milestone->ulid)
            ->and($delivery->payload['data']['status'])->toBe('billed')
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $endpointB->id)->count())->toBe(0)
            ->and(json_encode($delivery->payload))->not->toContain(WB_PII['note']);

        // #2032: setelah drafnya dihapus, tagihan pengganti adalah kejadian baru dengan faktur yang berbeda.
        $firstInvoiceId = $milestone->refresh()->customer_invoice_id;
        app(DeleteDraftCustomerInvoiceAction::class)->execute(CustomerInvoice::query()->findOrFail($firstInvoiceId));
        $secondInvoiceId = postJson("/api/projects/{$project->ulid}/bill", ['invoice_date' => '2026-03-15'])->assertCreated()->json('data.id');

        expect(WebhookDelivery::query()->where('event', 'project.milestone_billed')->orderBy('id')->get()->pluck('payload.data.customer_invoice_id')->all())
            ->toBe([$firstInvoiceId, $secondInvoiceId]);
    });
});

/**
 * @param  list<string>  $scopes
 * @return array{0: ApiKey, 1: array<string, string>}
 */
function wbKey(Company $company, array $scopes, ?Branch $branch = null, array $allowedFields = []): array
{
    [$apiKey, $plain] = ApiKey::factory()->createWithPlain([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'scopes' => $scopes,
        'allowed_fields' => FieldAllowlistFilter::normalizeForScopes($scopes, $allowedFields),
    ]);

    return [$apiKey, ['Authorization' => 'Bearer ' . $plain]];
}

describe('API eksternal v1: subscriptions, production-orders, projects', function () {
    it('menolak 403 tanpa scope resource yang tepat dan 401 tanpa key', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['products:read']);

        foreach (['subscriptions', 'production-orders', 'projects'] as $path) {
            getJson("/api/external/v1/{$path}", $headers)->assertForbidden()->assertJsonPath('error_code', 'api_key.insufficient_scope');
            getJson("/api/external/v1/{$path}")->assertUnauthorized();
        }
    });

    it('scope granular tanpa wildcard: satu scope tidak membuka resource lain', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['projects:read']);

        getJson('/api/external/v1/projects', $headers)->assertOk();
        getJson('/api/external/v1/subscriptions', $headers)->assertForbidden();
        getJson('/api/external/v1/production-orders', $headers)->assertForbidden();
    });

    it('daftar dan detail via ulid hanya untuk perusahaan key; record perusahaan lain 404', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['subscriptions:read', 'manufacturing:read', 'projects:read']);

        $mine = [wbSubscription($t['a'], $t['branchA']), wbProductionOrder($t['a'], $t['branchA']), wbProject($t['a'], $t['branchA'])];
        $other = [wbSubscription($t['b'], $t['branchB']), wbProductionOrder($t['b'], $t['branchB']), wbProject($t['b'], $t['branchB'])];

        foreach (['subscriptions', 'production-orders', 'projects'] as $i => $path) {
            $list = getJson("/api/external/v1/{$path}", $headers)->assertOk();
            expect(collect($list->json('data'))->pluck('ulid')->all())->toBe([$mine[$i]->ulid]);

            getJson("/api/external/v1/{$path}/{$mine[$i]->ulid}", $headers)->assertOk()->assertJsonPath('data.ulid', $mine[$i]->ulid);
            getJson("/api/external/v1/{$path}/" . strtoupper($mine[$i]->ulid), $headers)->assertOk();
            getJson("/api/external/v1/{$path}/{$other[$i]->ulid}", $headers)->assertNotFound();
            getJson("/api/external/v1/{$path}/{$mine[$i]->id}", $headers)->assertNotFound();
        }
    });

    it('key terikat cabang hanya melihat cabangnya; cabang lain di perusahaan sama 404', function () {
        $t = wbTenants();
        $otherBranch = Branch::factory()->create(['company_id' => $t['a']->id]);
        [, $headers] = wbKey($t['a'], ['subscriptions:read', 'manufacturing:read', 'projects:read'], $t['branchA']);

        $mine = [wbSubscription($t['a'], $t['branchA']), wbProductionOrder($t['a'], $t['branchA']), wbProject($t['a'], $t['branchA'])];
        $sibling = [wbSubscription($t['a'], $otherBranch), wbProductionOrder($t['a'], $otherBranch), wbProject($t['a'], $otherBranch)];

        foreach (['subscriptions', 'production-orders', 'projects'] as $i => $path) {
            expect(collect(getJson("/api/external/v1/{$path}", $headers)->assertOk()->json('data'))->pluck('ulid')->all())->toBe([$mine[$i]->ulid]);
            getJson("/api/external/v1/{$path}/{$sibling[$i]->ulid}", $headers)->assertNotFound();
        }
    });

    it('menerapkan allowed_fields: hanya identitas + field yang dipilih', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['subscriptions:read', 'manufacturing:read', 'projects:read'], null, [
            'subscriptions' => ['status'],
            'production_orders' => ['order_number', 'quantity'],
            'projects' => ['project_number'],
        ]);

        $subscription = wbSubscription($t['a'], $t['branchA']);
        $order = wbProductionOrder($t['a'], $t['branchA']);
        $project = wbProject($t['a'], $t['branchA']);

        expect(array_keys(getJson("/api/external/v1/subscriptions/{$subscription->ulid}", $headers)->json('data')))->toBe(['ulid', 'status'])
            ->and(array_keys(getJson("/api/external/v1/production-orders/{$order->ulid}", $headers)->json('data')))->toBe(['ulid', 'order_number', 'quantity'])
            ->and(array_keys(getJson("/api/external/v1/projects/{$project->ulid}", $headers)->json('data')))->toBe(['ulid', 'project_number']);
    });

    it('tidak pernah mengembalikan PII maupun id numerik, dan nilai uang tetap string desimal', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['subscriptions:read', 'manufacturing:read', 'projects:read']);

        wbSubscription($t['a'], $t['branchA']);
        wbProductionOrder($t['a'], $t['branchA']);
        wbProject($t['a'], $t['branchA'], ['contract_value' => '150000000.00']);

        foreach (['subscriptions', 'production-orders', 'projects'] as $path) {
            $body = getJson("/api/external/v1/{$path}", $headers)->assertOk()->getContent();

            foreach (WB_PII as $label => $marker) {
                expect($body)->not->toContain($marker, "{$path} membocorkan {$label}");
            }

            expect($body)->not->toMatch('/"(id|customer_id|branch_id|company_id|nik|npwp\w*|email|phone|address|notes|description|created_by)"\s*:/i');
        }

        expect(getJson('/api/external/v1/projects', $headers)->json('data.0.contract_value'))->toBe('150000000.00')
            ->and(getJson('/api/external/v1/subscriptions', $headers)->json('data.0.unit_price'))->toBe('750000.00');
    });

    it('menyaring status dan paginasi terbatas pada 100 per halaman', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['manufacturing:read']);
        wbProductionOrder($t['a'], $t['branchA'], 'completed');
        wbProductionOrder($t['a'], $t['branchA'], 'in_progress');

        $completed = getJson('/api/external/v1/production-orders?status=completed', $headers)->assertOk();

        expect($completed->json('meta.total'))->toBe(1)
            ->and($completed->json('data.0.status'))->toBe('completed')
            ->and(getJson('/api/external/v1/production-orders?per_page=5000', $headers)->json('meta.per_page'))->toBe(100);
    });

    it('tidak 500 untuk perintah produksi legacy tanpa satuan', function () {
        $t = wbTenants();
        [, $headers] = wbKey($t['a'], ['manufacturing:read']);
        $order = wbProductionOrder($t['a'], $t['branchA']);
        DB::table('production_orders')->where('id', $order->id)->update(['unit_id' => null]);

        getJson("/api/external/v1/production-orders/{$order->ulid}", $headers)
            ->assertOk()->assertJsonPath('data.unit_name', null);
    });

    it('tidak memakai throttle:api (hanya limiter per-key) dan membuat key dengan scope baru valid', function () {
        $route = app('router')->getRoutes()->match(Request::create('/api/external/v1/projects', 'GET'));

        expect($route->gatherMiddleware())->not->toContain('throttle:api')
            ->and($route->gatherMiddleware())->toContain('api.key:projects:read');

        $user = CreatesBranchScopedUser::make(null, ['api_key', 'api_key.create']);
        Employment::query()->where('employee_id', $user->employee->id)
            ->update(['company_id' => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')]);
        Sanctum::actingAs(User::query()->findOrFail($user->id), ['*']);

        $created = postJson('/api/api-keys', [
            'name' => 'Portal Operasional',
            'scopes' => ['subscriptions:read', 'manufacturing:read', 'projects:read'],
            'allowed_fields' => ['subscriptions' => ['status'], 'production_orders' => ['quantity']],
        ])->assertCreated();

        expect($created->json('data.allowed_fields.subscriptions'))->toBe(['ulid', 'status'])
            ->and($created->json('data.allowed_fields.production_orders'))->toBe(['ulid', 'quantity'])
            ->and($created->json('data.allowed_fields.projects'))->toBe(FieldAllowlistFilter::SAFE_FIELDS['projects']);

        postJson('/api/api-keys', ['name' => 'Salah', 'scopes' => ['projects:read'], 'allowed_fields' => ['projects' => ['description']]])
            ->assertUnprocessable();
    });

    it('allowlist resource baru tidak memuat field mirip PII', function () {
        $forbidden = '/nik|npwp|phone|telepon|email|address|alamat|bank|account|rekening|salary|gaji|medical|medis|password|secret|token|notes|description|customer/i';

        foreach (['subscriptions', 'production_orders', 'projects'] as $resource) {
            foreach (FieldAllowlistFilter::SAFE_FIELDS[$resource] as $field) {
                expect(preg_match($forbidden, $field))->toBe(0, "{$resource}.{$field} terlihat seperti PII");
            }
        }
    });
});
