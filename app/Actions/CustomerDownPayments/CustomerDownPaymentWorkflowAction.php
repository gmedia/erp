<?php

namespace App\Actions\CustomerDownPayments;

use App\Actions\AccountingPosting\PostCustomerDownPaymentJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\CustomerDownPayments\Concerns\LocksCustomerDownPayment;
use App\Exceptions\ApiErrorException;
use App\Models\CustomerDownPayment;
use App\Support\Database\TransactionRetrier;

/**
 * Perpindahan status uang muka: konfirmasi (posting jurnal), void (membalik jurnal), dan hapus draf.
 */
class CustomerDownPaymentWorkflowAction
{
    use LocksCustomerDownPayment;

    public function __construct(
        private readonly AssertDownPaymentBankAccountAction $assertBankAccount,
        private readonly PostCustomerDownPaymentJournalAction $postJournal,
        private readonly ReverseDocumentJournalAction $reverseJournal,
    ) {}

    /**
     * @throws ApiErrorException 422 bila bukan draf atau akun bank tidak lagi memenuhi syarat
     */
    public function confirm(CustomerDownPayment $downPayment, ?int $userId): CustomerDownPayment
    {
        return TransactionRetrier::run(function () use ($downPayment, $userId): CustomerDownPayment {
            $locked = $this->lockDraft($downPayment);
            $this->assertBankAccount->execute($locked->bank_account_id, $locked->dp_date->toDateString());

            $locked->update([
                'status' => CustomerDownPayment::STATUS_CONFIRMED,
                'confirmed_by' => $userId,
                'confirmed_at' => now(),
            ]);
            $this->postJournal->execute($locked);

            return $locked;
        }, 'concurrency.conflict');
    }

    /**
     * @throws ApiErrorException 422 bila sudah dipakai atau statusnya bukan terkonfirmasi
     */
    public function void(CustomerDownPayment $downPayment, string $reason, ?int $userId): CustomerDownPayment
    {
        return TransactionRetrier::run(function () use ($downPayment, $reason, $userId): CustomerDownPayment {
            $locked = $this->lockDownPayment($downPayment);

            if (bccomp($locked->applied_amount, '0', 2) > 0) {
                throw ApiErrorException::translated(422, 'customer_down_payment.already_applied', 'customer_down_payment.already_applied');
            }

            if ($locked->status !== CustomerDownPayment::STATUS_CONFIRMED) {
                throw ApiErrorException::translated(422, 'customer_down_payment.not_confirmed', 'customer_down_payment.not_confirmed');
            }

            $locked->update([
                'status' => CustomerDownPayment::STATUS_VOID,
                'voided_by' => $userId,
                'voided_at' => now(),
                'void_reason' => $reason,
            ]);
            $this->reverseJournal->execute($locked, (string) $locked->dp_number, 'Customer Down Payment');

            return $locked;
        }, 'concurrency.conflict');
    }

    /**
     * @throws ApiErrorException 422 bila bukan draf
     */
    public function delete(CustomerDownPayment $downPayment): void
    {
        TransactionRetrier::run(fn (): ?bool => $this->lockDraft($downPayment)->delete(), 'concurrency.conflict');
    }
}
