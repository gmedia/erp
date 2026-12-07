<?php

namespace App\Actions\Intercompany;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\IntercompanyTransaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Ajukan transaksi antar perusahaan: draft -> pending_approval (T4D-PR4, #1093).
 *
 * Bila ada ApprovalFlow aktif untuk tipe dokumen, request approval dibuat. Bila tidak ada, dokumen
 * tetap `pending_approval` dan disetujui lewat aksi `approve` langsung, yang tetap menegakkan SoD
 * (pengaju/pembuat tidak boleh menyetujui).
 */
class SubmitIntercompanyTransactionAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
    ) {}

    public function execute(IntercompanyTransaction $transaction): IntercompanyTransaction
    {
        return DB::transaction(function () use ($transaction): IntercompanyTransaction {
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== IntercompanyTransaction::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'intercompany.not_draft', 'intercompany.not_draft');
            }

            $locked->update([
                'status' => IntercompanyTransaction::STATUS_PENDING_APPROVAL,
                'submitted_by' => Auth::id(),
                'submitted_at' => now(),
            ]);

            $this->triggerApproval->execute($locked, []);

            return $locked->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        });
    }
}
