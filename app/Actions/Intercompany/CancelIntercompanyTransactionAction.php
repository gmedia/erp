<?php

namespace App\Actions\Intercompany;

use App\Actions\Approvals\CancelApprovalRequestsForEntityAction;
use App\Exceptions\ApiErrorException;
use App\Models\IntercompanyTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Batalkan transaksi antar perusahaan yang belum diposting (T4D-PR4, #1093): draft, pending_approval,
 * atau approved -> cancelled. Dokumen `posted` dibatalkan lewat pembalikan (reverse), bukan cancel.
 */
class CancelIntercompanyTransactionAction
{
    private const CANCELLABLE = [
        IntercompanyTransaction::STATUS_DRAFT,
        IntercompanyTransaction::STATUS_PENDING_APPROVAL,
        IntercompanyTransaction::STATUS_APPROVED,
    ];

    public function __construct(
        private readonly CancelApprovalRequestsForEntityAction $cancelApprovals,
    ) {}

    public function execute(IntercompanyTransaction $transaction): IntercompanyTransaction
    {
        return DB::transaction(function () use ($transaction): IntercompanyTransaction {
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if (! in_array($locked->status, self::CANCELLABLE, true)) {
                throw ApiErrorException::translated(422, 'intercompany.not_cancellable', 'intercompany.not_cancellable');
            }

            $this->cancelApprovals->execute(IntercompanyTransaction::class, (int) $locked->id);
            $locked->update(['status' => IntercompanyTransaction::STATUS_CANCELLED]);

            return $locked->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        });
    }
}
