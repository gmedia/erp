<?php

namespace App\Actions\ThreeWayMatch;

use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Exceptions\ApiErrorException;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierBillMatchException;
use App\Models\User;
use App\Support\Database\TransactionRetrier;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * Override selisih 3-way match dengan Segregation of Duties (T8A-PR2, #1640).
 *
 * Pembuat tagihan tidak boleh menyetujui selisihnya sendiri. Bila disetujui oleh
 * pengguna lain yang berwenang, seluruh exception terbuka ditandai approved,
 * baris tagihan menjadi approved_override, lalu tagihan ditransisikan ke confirmed,
 * sisa utang dipulihkan, dan jurnal GL diposting atomik dalam transaksi yang sama.
 */
class ApproveSupplierBillMatchVarianceAction
{
    public function __construct(private readonly PostSupplierBillJournalAction $postJournal) {}

    public function execute(SupplierBill $supplierBill, string $overrideReason, User $approver): SupplierBill
    {
        $overrideReason = trim($overrideReason);

        if (mb_strlen($overrideReason) < 10 || mb_strlen($overrideReason) > 1000) {
            throw ValidationException::withMessages([
                'override_reason' => [__('three_way_match.override_reason_invalid')],
            ]);
        }

        return TransactionRetrier::run(function () use ($supplierBill, $overrideReason, $approver): SupplierBill {
            /** @var SupplierBill $bill */
            $bill = SupplierBill::query()->whereKey($supplierBill->getKey())->lockForUpdate()->firstOrFail();

            if ($bill->status !== 'pending_match_approval') {
                throw ApiErrorException::translated(
                    422,
                    'three_way_match.not_pending_approval',
                    'three_way_match.not_pending_approval',
                );
            }

            if ($this->approverIsBillAuthor($bill, $approver)) {
                throw ApiErrorException::translated(
                    422,
                    'three_way_match.sod_violation',
                    'three_way_match.sod_violation',
                );
            }

            $approvedAt = now();
            $itemIds = [];

            $openExceptions = SupplierBillMatchException::query()
                ->where('supplier_bill_id', $bill->id)
                ->where('status', SupplierBillMatchException::STATUS_OPEN)
                ->lockForUpdate()
                ->get();

            foreach ($openExceptions as $exception) {
                $exception->update([
                    'status' => 'approved',
                    'approved_by' => (int) $approver->getKey(),
                    'approved_at' => $approvedAt,
                    'override_reason' => $overrideReason,
                ]);

                if ($exception->supplier_bill_item_id !== null) {
                    $itemIds[] = (int) $exception->supplier_bill_item_id;
                }
            }

            $itemIds = array_values(array_unique($itemIds));

            if ($itemIds !== []) {
                SupplierBillItem::query()
                    ->whereIn('id', $itemIds)
                    ->update(['match_status' => 'approved_override']);
            }

            $paid = bcadd(
                (string) ($bill->amount_paid ?? '0'),
                (string) ($bill->withholding_tax_amount ?? '0'),
                2,
            );
            $amountDue = bcsub((string) $bill->grand_total, $paid, 2);

            if (bccomp($amountDue, '0', 2) < 0) {
                $amountDue = '0.00';
            }

            $bill->update([
                'status' => 'confirmed',
                'amount_due' => $amountDue,
                'confirmed_by' => (int) $approver->getKey(),
                'confirmed_at' => $approvedAt,
            ]);

            $this->postJournal->execute($bill->refresh());

            return $bill->refresh()->load('items');
        });
    }

    /**
     * SoD: pembuat dokumen dan aktor terakhir yang mengubah/mengajukan tagihan tidak boleh
     * menyetujui selisihnya sendiri. Aktor terakhir dibaca dari jejak audit `activity_log`
     * (causer) agar pengguna kedua yang menyunting draft pembuat lain tidak dapat self-approve.
     */
    private function approverIsBillAuthor(SupplierBill $bill, User $approver): bool
    {
        if ((int) $bill->created_by === (int) $approver->getKey()) {
            return true;
        }

        $latestActor = Activity::query()
            ->where('subject_type', $bill->getMorphClass())
            ->where('subject_id', $bill->getKey())
            ->whereNotNull('causer_id')
            ->orderByDesc('id')
            ->first(['causer_id', 'causer_type']);

        if ($latestActor === null) {
            return false;
        }

        return (string) $latestActor->causer_type === $approver->getMorphClass()
            && (int) $latestActor->causer_id === (int) $approver->getKey();
    }
}
