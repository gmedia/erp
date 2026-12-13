<?php

namespace App\Http\Requests\GoodsReceipts;

use App\Http\Requests\Concerns\ValidatesStatusTransition;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Contracts\Validation\Validator;

class UpdateGoodsReceiptRequest extends AbstractGoodsReceiptRequest
{
    use ValidatesStatusTransition;

    /**
     * Klien offline menyertakan `updated_at` yang terakhir dilihat (T5C2-PR2, #1369).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            StaleRecordGuard::FIELD => ['sometimes', 'nullable', 'date'],
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            $this->validateResultStatusTransition($validator, $this->route('goodsReceipt')?->status);
        });
    }

    /** Hanya draft yang boleh dikonfirmasi; cancelled dicapai dari draft atau confirmed. */
    protected function resultStatusSources(): array
    {
        return [
            'confirmed' => ['draft'],
            'cancelled' => ['draft', 'confirmed'],
        ];
    }

    protected function usesSometimes(): bool
    {
        return true;
    }
}
