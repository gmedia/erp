<?php

namespace App\Actions\CustomerDownPayments\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\CustomerDownPayment;

/**
 * Status dibaca dari baris yang sudah dikunci, supaya dua permintaan bersamaan tidak sama-sama lolos. Panggil di dalam
 * transaksi.
 */
trait LocksCustomerDownPayment
{
    private function lockDownPayment(CustomerDownPayment $downPayment): CustomerDownPayment
    {
        return CustomerDownPayment::query()->whereKey($downPayment->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @throws ApiErrorException 422 bila dokumen bukan draf lagi
     */
    private function lockDraft(CustomerDownPayment $downPayment): CustomerDownPayment
    {
        $locked = $this->lockDownPayment($downPayment);

        if ($locked->status !== CustomerDownPayment::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'customer_down_payment.not_draft', 'customer_down_payment.not_draft');
        }

        return $locked;
    }
}
