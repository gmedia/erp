<?php

use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Models\Branch;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use App\Support\DomainEvents\ErpDomainEvent;
use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('bpa-rules');

afterEach(function (): void {
    Carbon::setTestNow();
    Cache::flush();
});

/**
 * @return array{0: Company, 1: Branch}
 */
function bpaTestTenant(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

it('membentuk amplop ErpDomainEvent readonly dengan default hopDepth 0 dan occurredAt', function () {
    $event = new ErpDomainEvent(
        eventName: WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        companyId: 7,
        branchId: 3,
        subjectType: SupplierBill::class,
        subjectId: 42,
        subjectUlid: '01hzzzzzzzzzzzzzzzzzzzzzzz',
        payload: ['status' => 'confirmed'],
        idempotencyKey: 'supplier_bill.confirmed:01hzzzzzzzzzzzzzzzzzzzzzzz',
    );

    expect((new ReflectionClass($event))->isReadOnly())->toBeTrue()
        ->and($event->hopDepth)->toBe(0)
        ->and($event->occurredAt)->toBeInstanceOf(CarbonImmutable::class)
        ->and($event->toArray())->toMatchArray([
            'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
            'company_id' => 7,
            'branch_id' => 3,
            'subject_type' => SupplierBill::class,
            'subject_id' => 42,
            'subject_ulid' => '01hzzzzzzzzzzzzzzzzzzzzzzz',
            'payload' => ['status' => 'confirmed'],
            'idempotency_key' => 'supplier_bill.confirmed:01hzzzzzzzzzzzzzzzzzzzzzzz',
            'hop_depth' => 0,
        ]);
});

it('memancarkan supplier_bill.confirmed hanya saat journal_entry_id transisi null menjadi terisi', function () {
    Event::fake([ErpDomainEvent::class]);
    [$company, $branch] = bpaTestTenant();

    $bill = SupplierBill::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'status' => 'draft',
        'journal_entry_id' => null,
    ]);

    Event::assertNotDispatched(ErpDomainEvent::class);

    $bill->forceFill(['notes' => 'Perubahan non-jurnal'])->save();
    Event::assertNotDispatched(ErpDomainEvent::class);

    $journal = JournalEntry::factory()->create();
    $bill->forceFill(['journal_entry_id' => $journal->id])->save();

    Event::assertDispatched(ErpDomainEvent::class, function (ErpDomainEvent $event) use ($company, $branch, $bill, $journal): bool {
        return $event->eventName === WebhookEvents::SUPPLIER_BILL_CONFIRMED
            && $event->companyId === $company->id
            && $event->branchId === $branch->id
            && $event->subjectType === SupplierBill::class
            && $event->subjectId === $bill->id
            && $event->subjectUlid === $bill->ulid
            && $event->idempotencyKey === 'supplier_bill.confirmed:' . $bill->ulid
            && (int) ($event->payload['journal_entry_id'] ?? 0) === $journal->id
            && ($event->payload['status'] ?? null) === 'draft';
    });
});

it('tidak memancarkan ErpDomainEvent untuk transaksi bisnis yang di-rollback', function () {
    Event::fake([ErpDomainEvent::class]);
    [$company, $branch] = bpaTestTenant();

    $bill = SupplierBill::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'status' => 'draft',
        'journal_entry_id' => null,
    ]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $order = PurchaseOrder::factory()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'status' => 'draft',
    ]);

    try {
        DB::transaction(function () use ($bill, $order): void {
            $bill->forceFill(['journal_entry_id' => JournalEntry::factory()->create()->id])->save();
            $order->forceFill(['status' => 'confirmed'])->save();

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
        // Transaksi sengaja dibatalkan.
    }

    Event::assertNotDispatched(ErpDomainEvent::class);

    DB::transaction(function () use ($bill): void {
        $bill->forceFill(['journal_entry_id' => JournalEntry::factory()->create()->id])->save();
    });

    Event::assertDispatched(ErpDomainEvent::class, fn (ErpDomainEvent $event): bool => $event->eventName === WebhookEvents::SUPPLIER_BILL_CONFIRMED);
});

it('memancarkan purchase_order.approved saat status menjadi confirmed atau approved', function () {
    Event::fake([ErpDomainEvent::class]);
    [$company, $branch] = bpaTestTenant();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

    $order = PurchaseOrder::factory()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'status' => 'draft',
    ]);

    Event::assertNotDispatched(ErpDomainEvent::class);

    $order->forceFill(['status' => 'confirmed'])->save();

    Event::assertDispatched(ErpDomainEvent::class, function (ErpDomainEvent $event) use ($company, $branch, $order): bool {
        return $event->eventName === WebhookEvents::PURCHASE_ORDER_APPROVED
            && $event->companyId === $company->id
            && $event->branchId === $branch->id
            && $event->subjectType === PurchaseOrder::class
            && $event->subjectId === $order->id
            && $event->subjectUlid === $order->ulid
            && $event->idempotencyKey === 'purchase_order.approved:' . $order->ulid;
    });
});

it('memancarkan stock.below_reorder saat saldo turun melewati min_qty dan dedup dalam satu hari', function () {
    Event::fake([ErpDomainEvent::class]);
    Carbon::setTestNow('2026-12-17 10:00:00');
    [$company, $branch] = bpaTestTenant();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create();

    WarehouseReorderPoint::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => '10.0000',
        'is_active' => true,
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => 15,
        'quantity_out' => 0,
        'balance_after' => 15,
        'moved_at' => Carbon::parse('2026-12-17 09:00:00'),
    ]);
    Event::assertNotDispatched(ErpDomainEvent::class);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'quantity_in' => 0,
        'quantity_out' => 10,
        'balance_after' => 5,
        'moved_at' => Carbon::parse('2026-12-17 09:30:00'),
    ]);

    Event::assertDispatchedTimes(ErpDomainEvent::class, 1);
    Event::assertDispatched(ErpDomainEvent::class, function (ErpDomainEvent $event) use ($company, $branch, $warehouse, $product): bool {
        return $event->eventName === WebhookEvents::STOCK_BELOW_REORDER
            && $event->companyId === $company->id
            && $event->branchId === $branch->id
            && $event->idempotencyKey === "stock.below_reorder:{$company->id}:{$warehouse->id}:{$product->id}:2026-12-17"
            && ($event->payload['product_id'] ?? null) === $product->id
            && ($event->payload['warehouse_id'] ?? null) === $warehouse->id
            && (float) ($event->payload['balance_after'] ?? 0) === 5.0
            && (float) ($event->payload['min_qty'] ?? 0) === 10.0;
    });

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => 7,
        'quantity_out' => 0,
        'balance_after' => 12,
        'moved_at' => Carbon::parse('2026-12-17 09:45:00'),
    ]);
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'quantity_in' => 0,
        'quantity_out' => 4,
        'balance_after' => 8,
        'moved_at' => Carbon::parse('2026-12-17 09:50:00'),
    ]);

    Event::assertDispatchedTimes(ErpDomainEvent::class, 1);
});

it('meneruskan kontrak array erp.domain_event ke ErpDomainEvent dengan payload skalar saja', function () {
    Event::fake([ErpDomainEvent::class]);
    [$company, $branch] = bpaTestTenant();

    Event::dispatch('erp.domain_event', [
        WebhookEvents::SUPPLIER_BILL_MATCH_EXCEPTION,
        $company->id,
        $branch->id,
        [
            'supplier_bill_id' => 99,
            'match_status' => 'exception',
            'variance_amount' => '1500.00',
            'nested' => ['tidak' => 'boleh lolos'],
            'notes' => 'tidak boleh bocor',
        ],
        'supplier_bill.match_exception:99',
    ]);

    Event::assertDispatched(ErpDomainEvent::class, function (ErpDomainEvent $event) use ($company, $branch): bool {
        return $event->eventName === WebhookEvents::SUPPLIER_BILL_MATCH_EXCEPTION
            && $event->companyId === $company->id
            && $event->branchId === $branch->id
            && $event->idempotencyKey === 'supplier_bill.match_exception:99'
            && $event->payload === [
                'supplier_bill_id' => 99,
                'match_status' => 'exception',
                'variance_amount' => '1500.00',
            ];
    });

    Event::dispatch('erp.domain_event', [
        WebhookEvents::FINANCIAL_ANOMALY_DETECTED,
        $company->id,
        $branch->id,
        [
            'anomaly_type' => 'duplicate_payment',
            'severity' => 'high',
            'entity_type' => 'supplier_bill',
            'entity_id' => 55,
        ],
        'financial_anomaly.detected:55',
    ]);

    Event::assertDispatched(ErpDomainEvent::class, fn (ErpDomainEvent $event): bool => $event->eventName === WebhookEvents::FINANCIAL_ANOMALY_DETECTED
        && ($event->payload['anomaly_type'] ?? null) === 'duplicate_payment'
        && $event->idempotencyKey === 'financial_anomaly.detected:55');
});

it('membuat BpaRule dan BpaRuleExecution ber-ULID dengan keunikan aturan dan idempotency key', function () {
    [$company, $branch] = bpaTestTenant();

    $rule = BpaRule::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Tagihan melebihi plafon',
        'description' => 'Aturan contoh untuk pengujian',
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'conditions_json' => ['field' => 'grand_total', 'operator' => '>', 'value' => 1000000],
        'actions_json' => [['type' => 'notify', 'target' => 'finance']],
        'priority' => 10,
        'is_active' => true,
    ]);

    $execution = BpaRuleExecution::query()->create([
        'company_id' => $company->id,
        'bpa_rule_id' => $rule->id,
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'event_idempotency_key' => 'supplier_bill.confirmed:abc',
        'subject_type' => SupplierBill::class,
        'subject_ulid' => $rule->ulid,
        'status' => BpaRuleExecution::STATUS_EXECUTED,
        'actions_summary_json' => ['notified' => 1],
        'executed_at' => now(),
    ]);

    expect(Str::isUlid($rule->ulid))->toBeTrue()
        ->and(strlen($rule->ulid))->toBe(26)
        ->and($rule->ulid)->toBe(strtolower($rule->ulid))
        ->and($rule->getRouteKeyName())->toBe('ulid')
        ->and($rule->conditions_json)->toBe(['field' => 'grand_total', 'operator' => '>', 'value' => 1000000])
        ->and($rule->actions_json)->toBe([['type' => 'notify', 'target' => 'finance']])
        ->and(Str::isUlid($execution->ulid))->toBeTrue()
        ->and(strlen($execution->ulid))->toBe(26)
        ->and($execution->getRouteKeyName())->toBe('ulid')
        ->and($execution->actions_summary_json)->toBe(['notified' => 1])
        ->and($execution->bpaRule->is($rule))->toBeTrue();

    expect(fn () => BpaRuleExecution::query()->create([
        'company_id' => $company->id,
        'bpa_rule_id' => $rule->id,
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'event_idempotency_key' => 'supplier_bill.confirmed:abc',
        'status' => BpaRuleExecution::STATUS_QUEUED,
    ]))->toThrow(QueryException::class);
});

it('meng-upsert izin bpa_rule beserta anaknya melalui migrasi dan seeder drop-in', function () {
    $names = ['bpa_rule', 'bpa_rule.create', 'bpa_rule.edit', 'bpa_rule.delete'];

    expect(Permission::query()->whereIn('name', $names)->count())->toBe(4);

    $parent = Permission::query()->where('name', 'bpa_rule')->firstOrFail();

    expect($parent->display_name)->not->toBeEmpty()
        ->and($parent->parent_id)->toBeNull();

    foreach (['create', 'edit', 'delete'] as $action) {
        $child = Permission::query()->where('name', "bpa_rule.{$action}")->firstOrFail();

        expect($child->parent_id)->toBe($parent->id)
            ->and($child->display_name)->not->toBeEmpty();
    }

    $definitions = require database_path('seeders/permissions/bpa-rules.php');

    expect($definitions)->toBe([
        [
            'name' => 'bpa_rule',
            'display_name' => 'BPA Rule',
            'child' => [
                ['name' => 'bpa_rule.create', 'display_name' => 'Create BPA Rule', 'child' => []],
                ['name' => 'bpa_rule.edit', 'display_name' => 'Edit BPA Rule', 'child' => []],
                ['name' => 'bpa_rule.delete', 'display_name' => 'Delete BPA Rule', 'child' => []],
            ],
        ],
    ]);
});
