<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Middleware\EnsurePosTerminalContext;
use App\Http\Requests\Pos\V1\Concerns\AssertsPosRouteScope;
use App\Models\PosPayment;
use App\Models\PosTerminal;
use App\Support\Uploads\UploadTokenRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validasi unggahan bukti bayar POS fase kedua (T6C-POS-PR7, #1256).
 */
class AttachPosPaymentProofRequest extends FormRequest
{
    use AssertsPosRouteScope;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // Retry idempoten setelah bukti tersimpan tidak perlu (dan tidak boleh) memakai token yang
        // sudah terpakai; aksi mengembalikan baris yang sama tanpa mempromosikan berkas lagi.
        if ($this->proofAlreadyUploaded()) {
            return ['upload_id' => ['required', 'bail', 'string', 'max:64']];
        }

        return [
            'upload_id' => ['required', 'bail', 'string', 'max:64', new UploadTokenRule('pos_payment_proof')],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->assertPosPaymentInScope();
    }

    private function proofAlreadyUploaded(): bool
    {
        $terminal = $this->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);
        $ulid = $this->route('posPayment');

        if (! $terminal instanceof PosTerminal || ! is_string($ulid)) {
            return false;
        }

        return PosPayment::query()
            ->where('ulid', $ulid)
            ->where('company_id', $terminal->company_id)
            ->where('branch_id', $terminal->branch_id)
            ->where('proof_status', PosPayment::PROOF_UPLOADED)
            ->whereNotNull('proof_upload_path')
            ->exists();
    }
}
