<?php

namespace App\Support;

use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\Asset;
use App\Models\CashAdvance;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\ExpenseClaim;
use App\Models\GoodsReceipt;
use App\Models\IntercompanyTransaction;
use App\Models\LeaveRequest;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\PettyCashTransaction;
use App\Models\ProductionOrder;
use App\Models\ProjectTimesheet;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\SupplierBill;
use App\Models\VehicleLoan;

/**
 * Resolves a human-readable document number for polymorphic references
 * (pipeline/approval audit trails) instead of showing raw database ids.
 */
class DocumentNumberResolver
{
    private const ATTRIBUTES = [
        PurchaseRequest::class => 'pr_number',
        PurchaseOrder::class => 'po_number',
        GoodsReceipt::class => 'gr_number',
        SupplierBill::class => 'bill_number',
        ApPayment::class => 'payment_number',
        CustomerInvoice::class => 'invoice_number',
        ArReceipt::class => 'receipt_number',
        CreditNote::class => 'credit_note_number',
        StockTransfer::class => 'transfer_number',
        StockAdjustment::class => 'adjustment_number',
        Asset::class => 'asset_code',
        VehicleLoan::class => 'code',
        LeaveRequest::class => 'request_number',
        PettyCashTransaction::class => 'transaction_number',
        OvertimeRequest::class => 'request_number',
        PayrollRun::class => 'document_number',
        CashAdvance::class => 'advance_number',
        ExpenseClaim::class => 'claim_number',
        ProductionOrder::class => 'order_number',
        ProjectTimesheet::class => 'timesheet_number',
        IntercompanyTransaction::class => 'transaction_number',
    ];

    /**
     * @var array<string, array<string, string|null>>
     */
    private array $resolved = [];

    public function resolve(string|int|null $type, string|int|null $id): ?string
    {
        if (! $type || $id === null || $id === '') {
            return null;
        }

        $attribute = self::ATTRIBUTES[$type] ?? null;

        if ($attribute === null || ! class_exists($type)) {
            return null;
        }

        $key = (string) $id;

        if (array_key_exists($key, $this->resolved[$type] ?? [])) {
            return $this->resolved[$type][$key];
        }

        $value = $type::query()->whereKey($id)->value($attribute);

        $this->resolved[$type][$key] = is_string($value) ? $value : null;

        return $this->resolved[$type][$key];
    }

    /**
     * Preload document numbers for many (type, id) pairs with one query per type.
     *
     * @param  iterable<array{0: string|int|null, 1: string|int|null}>  $references
     */
    public function preload(iterable $references): void
    {
        $idsByType = [];

        foreach ($references as [$type, $id]) {
            if (! $type || $id === null || $id === '' || ! isset(self::ATTRIBUTES[$type])) {
                continue;
            }

            $idsByType[$type][(string) $id] = $id;
        }

        foreach ($idsByType as $type => $idMap) {
            $ids = array_values($idMap);
            $attribute = self::ATTRIBUTES[$type];
            $unresolved = array_diff_key($idMap, $this->resolved[$type] ?? []);

            if ($unresolved === [] || ! class_exists($type)) {
                continue;
            }

            $numbers = $type::query()
                ->whereKey($ids)
                ->pluck($attribute, (new $type)->getKeyName());

            foreach ($unresolved as $key => $id) {
                $value = $numbers->get((int) $id) ?? $numbers->get((string) $id);
                $this->resolved[$type][$key] = is_string($value) ? $value : null;
            }
        }
    }
}
