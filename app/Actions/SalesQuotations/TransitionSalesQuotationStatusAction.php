<?php

namespace App\Actions\SalesQuotations;

use App\Models\SalesQuotation;
use Illuminate\Validation\ValidationException;

/**
 * Transisi status dasar penawaran (T1B-PR4). Peta transisi yang sah:
 *
 * - draft            -> pending_approval | approved | sent | cancelled
 * - approved         -> sent | accepted | rejected | expired | cancelled
 * - sent             -> accepted | rejected | expired | cancelled
 *
 * Transisi ke `approved` HANYA lewat POST /approve (izin `sales_quotation.approve`).
 * Endpoint /transition menolak target `approved` agar izin tidak bisa dilewati.
 */
class TransitionSalesQuotationStatusAction
{
    /**
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        SalesQuotation::STATUS_DRAFT => [
            SalesQuotation::STATUS_PENDING_APPROVAL,
            SalesQuotation::STATUS_APPROVED,
            SalesQuotation::STATUS_SENT,
            SalesQuotation::STATUS_CANCELLED,
        ],
        SalesQuotation::STATUS_APPROVED => [
            SalesQuotation::STATUS_SENT,
            SalesQuotation::STATUS_ACCEPTED,
            SalesQuotation::STATUS_REJECTED,
            SalesQuotation::STATUS_EXPIRED,
            SalesQuotation::STATUS_CANCELLED,
        ],
        SalesQuotation::STATUS_SENT => [
            SalesQuotation::STATUS_ACCEPTED,
            SalesQuotation::STATUS_REJECTED,
            SalesQuotation::STATUS_EXPIRED,
            SalesQuotation::STATUS_CANCELLED,
        ],
    ];

    public function execute(SalesQuotation $quotation, string $target): SalesQuotation
    {
        $allowed = self::TRANSITIONS[$quotation->status] ?? [];

        if (! in_array($target, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => [__('Invalid status transition from :from to :to.', [
                    'from' => $quotation->status,
                    'to' => $target,
                ])],
            ]);
        }

        $quotation->forceFill(['status' => $target])->save();

        return $quotation;
    }
}
