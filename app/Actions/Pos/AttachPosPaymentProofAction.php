<?php

namespace App\Actions\Pos;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\PosPayment;
use App\Models\PosTerminal;
use Illuminate\Support\Facades\DB;

/**
 * Fase kedua *Deferred Proof Upload* bukti bayar POS (T6C-POS-PR7, #1256).
 *
 * Dipakai worker/kasir setelah transaksi tersimpan dengan `proof_status = pending_upload`. Token
 * chunked upload divalidasi `UploadTokenRule('pos_payment_proof')` di FormRequest; berkas dipindahkan
 * lewat PromoteChunkedUploadAction di dalam transaksi yang sama. Pembayaran milik perusahaan/cabang
 * lain selalu 404 (anti-IDOR), dan unggahan ulang idempoten mengembalikan baris yang sudah ada.
 */
class AttachPosPaymentProofAction
{
    public function execute(PosTerminal $terminal, PosPayment $payment, string $uploadId): PosPayment
    {
        return DB::transaction(function () use ($terminal, $payment, $uploadId): PosPayment {
            $locked = PosPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ((int) $locked->company_id !== (int) $terminal->company_id
                || (int) $locked->branch_id !== (int) $terminal->branch_id) {
                throw ApiErrorException::translated(404, 'pos.resource_not_found', 'pos.resource_not_found');
            }

            if ($locked->proof_status === PosPayment::PROOF_UPLOADED && $locked->proof_upload_path !== null) {
                return $locked;
            }

            $path = app(PromoteChunkedUploadAction::class)->execute($uploadId, 'pos_payment_proof');

            $locked->forceFill([
                'proof_upload_path' => $path,
                'proof_status' => PosPayment::PROOF_UPLOADED,
            ])->save();

            return $locked->refresh();
        });
    }
}
