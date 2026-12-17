<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\WmsOfflineScanOperation;
use Closure;
use Illuminate\Validation\Rule;

/**
 * Validasi operasi pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * Aturan dibuat longgar untuk field yang dapat diwarisi dari operasi `supersedes_operation_id`
 * atau dikirim ulang saat replay idempoten; kelengkapan field efektif divalidasi di Action
 * setelah operasi lama dimuat. Field biaya (`unit_cost`/`cogs_*`) sengaja tidak pernah
 * diterima karena valuasi selalu dihitung server.
 */
class WmsOfflineScanRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function operationRules(): array
    {
        return [
            'client_operation_id' => ['required', 'string', 'min:1', 'max:64'],
            'operation_type' => ['nullable', 'string', Rule::in(WmsOfflineScanOperation::OPERATION_TYPES)],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_bin_id' => ['nullable', 'integer', 'min:1'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'product_lot_id' => ['nullable', 'integer', 'min:1'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            'target_ulid' => ['nullable', 'string', 'max:64'],
            'pick_task_id' => ['nullable', self::identifierRule()],
            'pick_task_ulid' => ['nullable', 'string', 'max:64'],
            'reservation_id' => ['nullable', self::identifierRule()],
            'reservation_ulid' => ['nullable', 'string', 'max:64'],
            'alternate_warehouse_bin_id' => ['nullable', 'integer', 'min:1'],
            'alternate_product_lot_id' => ['nullable', 'integer', 'min:1'],
            'resolution_strategy' => [
                'nullable',
                'string',
                Rule::in(WmsOfflineScanOperation::RESOLUTION_STRATEGIES),
            ],
            'supersedes_operation_id' => ['nullable', self::identifierRule()],
            'scanned_barcode' => ['nullable', 'string', 'max:255'],
            'scanned_at' => ['nullable', 'date'],
        ];
    }

    private static function identifierRule(): Closure
    {
        // Nilai null/'' tidak pernah sampai ke closure: aturan non-implisit dilewati Laravel untuk nilai kosong.
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value) && ! is_string($value)) {
                $fail(__('wms_offline.identifier_invalid'));

                return;
            }

            $text = trim((string) $value);

            if ($text === '' || strlen($text) > 64 || preg_match('/^[A-Za-z0-9._:-]+$/', $text) !== 1) {
                $fail(__('wms_offline.identifier_invalid'));
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::operationRules();
    }
}
