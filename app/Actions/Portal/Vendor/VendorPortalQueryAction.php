<?php

namespace App\Actions\Portal\Vendor;

use App\Actions\ApPayments\SyncApPaymentAllocationsAction;
use App\Models\ApPayment;
use App\Models\PortalAccount;
use App\Models\PurchaseOrder;
use App\Models\SupplierBill;
use App\Support\Portal\PortalMoney;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Kueri baca portal vendor (T5B-PR4, #1295).
 *
 * Setiap kueri dikunci ke `(company_id, supplier_id)` milik akun portal; ULID hanya kunci URL,
 * bukan kontrol akses. Draft tagihan internal tidak pernah terlihat vendor — hanya draft yang
 * diajukan akun portal ini sendiri.
 */
class VendorPortalQueryAction
{
    public const PO_VISIBLE_STATUSES = ['confirmed', 'partially_received', 'fully_received', 'closed'];

    public const PO_OPEN_STATUSES = ['confirmed', 'partially_received'];

    /** PO yang masih boleh ditagih vendor; `closed` hanya boleh dilihat, tidak untuk billing. */
    public const PO_BILLABLE_STATUSES = ['confirmed', 'partially_received', 'fully_received'];

    public const BILL_PAYABLE_STATUSES = ['confirmed', 'partially_paid', 'overdue'];

    public const BILL_VOID_STATUSES = ['cancelled', 'void'];

    /**
     * @return array{open_purchase_orders_count: int, submitted_bills_count: int, pending_payment_amount: string, paid_amount_ytd: string}
     */
    public function summary(PortalAccount $account): array
    {
        $companyId = (int) $account->company_id;
        $supplierId = (int) $account->supplier_id;

        $pendingAmount = SupplierBill::query()
            ->where('company_id', $companyId)
            ->where('supplier_id', $supplierId)
            ->whereIn('status', self::BILL_PAYABLE_STATUSES)
            ->pluck('amount_due')
            ->reduce(
                static fn (string $carry, mixed $amount): string => PortalMoney::add($carry, (string) $amount),
                '0.00',
            );

        $paidAmount = ApPayment::query()
            ->where('company_id', $companyId)
            ->where('supplier_id', $supplierId)
            ->whereIn('status', SyncApPaymentAllocationsAction::POSTED_STATUSES)
            ->whereBetween('payment_date', [now()->startOfYear()->toDateString(), now()->endOfYear()->toDateString()])
            ->pluck('total_amount')
            ->reduce(
                static fn (string $carry, mixed $amount): string => PortalMoney::add($carry, (string) $amount),
                '0.00',
            );

        return [
            'open_purchase_orders_count' => PurchaseOrder::query()
                ->where('company_id', $companyId)
                ->where('supplier_id', $supplierId)
                ->whereIn('status', self::PO_OPEN_STATUSES)
                ->count(),
            'submitted_bills_count' => SupplierBill::query()
                ->where('company_id', $companyId)
                ->where('supplier_id', $supplierId)
                ->where('portal_account_id', $account->id)
                ->count(),
            'pending_payment_amount' => $pendingAmount,
            'paid_amount_ytd' => $paidAmount,
        ];
    }

    public function purchaseOrders(PortalAccount $account, Request $request): LengthAwarePaginator
    {
        return $this->purchaseOrdersQuery($account)
            ->withCount('items')
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));
    }

    public function purchaseOrder(PortalAccount $account, string $ulid): PurchaseOrder
    {
        return $this->purchaseOrdersQuery($account)
            ->with(['items.product:id,name', 'items.unit:id,name'])
            ->where('ulid', strtolower($ulid))
            ->firstOrFail();
    }

    public function bills(PortalAccount $account, Request $request): LengthAwarePaginator
    {
        return $this->visibleBillsQuery($account)
            ->with(['purchaseOrder:id,ulid,po_number'])
            ->orderByDesc('bill_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));
    }

    public function bill(PortalAccount $account, string $ulid): SupplierBill
    {
        return $this->visibleBillsQuery($account)
            ->with([
                'purchaseOrder:id,ulid,po_number',
                'items.product:id,name',
                'items.purchaseOrderItem:id,quantity,unit_price',
            ])
            ->where('ulid', strtolower($ulid))
            ->firstOrFail();
    }

    public function payments(PortalAccount $account, Request $request): LengthAwarePaginator
    {
        return $this->paymentsQuery($account)
            ->with(['allocations.supplierBill:id,ulid,bill_number'])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));
    }

    public function payment(PortalAccount $account, string $ulid): ApPayment
    {
        return $this->paymentsQuery($account)
            ->with(['allocations.supplierBill:id,ulid,bill_number'])
            ->where('ulid', strtolower($ulid))
            ->firstOrFail();
    }

    /**
     * @return Builder<PurchaseOrder>
     */
    private function purchaseOrdersQuery(PortalAccount $account): Builder
    {
        return PurchaseOrder::query()
            ->where('company_id', (int) $account->company_id)
            ->where('supplier_id', (int) $account->supplier_id)
            ->whereIn('status', self::PO_VISIBLE_STATUSES);
    }

    /**
     * @return Builder<SupplierBill>
     */
    private function visibleBillsQuery(PortalAccount $account): Builder
    {
        return SupplierBill::query()
            ->where('company_id', (int) $account->company_id)
            ->where('supplier_id', (int) $account->supplier_id)
            ->where(function (Builder $query) use ($account): void {
                $query->where('status', '!=', 'draft')
                    ->orWhere('portal_account_id', $account->id);
            });
    }

    /**
     * Hanya pembayaran yang sudah diposting (`confirmed`/`reconciled`) yang boleh terlihat vendor.
     * `pending_approval`, `draft`, `cancelled`, dan `void` tidak pernah diekspos.
     *
     * @return Builder<ApPayment>
     */
    private function paymentsQuery(PortalAccount $account): Builder
    {
        return ApPayment::query()
            ->where('company_id', (int) $account->company_id)
            ->where('supplier_id', (int) $account->supplier_id)
            ->whereIn('status', SyncApPaymentAllocationsAction::POSTED_STATUSES);
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, (int) $request->query('per_page', 15)));
    }
}
