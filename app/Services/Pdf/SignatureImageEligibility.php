<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\Models\ArReceipt;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use Illuminate\Database\Eloquent\Model;

/**
 * Menentukan apakah PDF dokumen boleh memuat gambar tanda tangan perusahaan (#2081).
 *
 * Gambar hanya untuk dokumen yang sudah disetujui atau diterbitkan. Daftarnya allowlist: status atau jenis dokumen yang
 * tidak tercantum di sini tidak pernah memuat gambar.
 */
final class SignatureImageEligibility
{
    public function allows(Model $document): bool
    {
        return in_array($document->getAttribute('status'), $this->approvedStatuses($document), true);
    }

    /**
     * @return list<string>
     */
    private function approvedStatuses(Model $document): array
    {
        return match (true) {
            $document instanceof SalesQuotation => [
                SalesQuotation::STATUS_APPROVED,
                SalesQuotation::STATUS_SENT,
                SalesQuotation::STATUS_ACCEPTED,
                SalesQuotation::STATUS_CONVERTED,
            ],
            $document instanceof SalesOrder => [
                SalesOrder::STATUS_CONFIRMED,
                SalesOrder::STATUS_PARTIALLY_DELIVERED,
                SalesOrder::STATUS_DELIVERED,
                SalesOrder::STATUS_PARTIALLY_BILLED,
                SalesOrder::STATUS_COMPLETED,
            ],
            $document instanceof CustomerInvoice => ['sent', 'partially_paid', 'paid', 'overdue'],
            $document instanceof PurchaseOrder => ['confirmed', 'partially_received', 'fully_received', 'closed'],
            $document instanceof DeliveryOrder => [DeliveryOrder::STATUS_DISPATCHED, DeliveryOrder::STATUS_DELIVERED],
            $document instanceof ArReceipt => ['confirmed', 'reconciled'],
            default => [],
        };
    }
}
