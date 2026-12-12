<?php

namespace App\Actions\Portal\Vendor;

use App\Models\PortalAccount;
use App\Models\PurchaseOrder;
use Illuminate\Validation\ValidationException;

/**
 * Acknowledge PO oleh vendor (T5B-PR4, #1295).
 *
 * Hanya PO milik `(company_id, supplier_id)` akun yang dapat dikonfirmasi, dan hanya pada
 * status terbuka (`confirmed` / `partially_received`). Status pipeline internal tidak diubah;
 * jejak konfirmasi disimpan terpisah agar alur persetujuan internal tetap utuh.
 */
class AcknowledgePurchaseOrderAction
{
    public function execute(PortalAccount $account, string $ulid): PurchaseOrder
    {
        $purchaseOrder = PurchaseOrder::query()
            ->where('company_id', (int) $account->company_id)
            ->where('supplier_id', (int) $account->supplier_id)
            ->whereIn('status', VendorPortalQueryAction::PO_VISIBLE_STATUSES)
            ->where('ulid', strtolower($ulid))
            ->firstOrFail();

        if (! in_array($purchaseOrder->status, VendorPortalQueryAction::PO_OPEN_STATUSES, true)) {
            throw ValidationException::withMessages([
                'purchase_order' => __('portal.purchase_order_not_acknowledgeable'),
            ]);
        }

        if ($purchaseOrder->supplier_acknowledged_at === null) {
            $purchaseOrder->update([
                'supplier_acknowledged_at' => now(),
                'supplier_acknowledged_by_portal_account_id' => $account->id,
            ]);
        }

        return $purchaseOrder->refresh()->load(['items.product:id,name', 'items.unit:id,name']);
    }
}
