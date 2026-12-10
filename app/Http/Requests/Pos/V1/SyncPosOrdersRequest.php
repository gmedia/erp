<?php

namespace App\Http\Requests\Pos\V1;

use App\Http\Middleware\EnsurePosTerminalContext;
use App\Http\Requests\Pos\V1\Concerns\HasPosOrderRules;
use App\Http\Requests\Pos\V1\Concerns\HasPosPaymentRules;
use App\Models\PosOrder;
use App\Models\PosTerminal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Validasi sinkronisasi batch pesanan offline POS native (T6C-POS-PR8, #1259).
 *
 * Satu pesan boleh membawa `orders` berisi 1..50 pesanan dari antrean Drift; payload pesanan
 * tunggal (tanpa pembungkus `orders`) dinormalisasi otomatis. Aturan baris/pembayaran dipakai
 * bersama checkout online agar kontrak payload tetap identik.
 *
 * Retry idempoten: token bukti bayar tidak divalidasi ulang untuk pesanan yang
 * `client_idempotency_key`-nya sudah tercatat (atau diulang di batch yang sama), karena aksi akan
 * mengembalikan pesanan pemenang tanpa mempromosikan berkas lagi. Dua pesanan baru berbeda dalam
 * satu batch dilarang memakai `upload_id` yang sama (mencegah RuntimeException saat promosi).
 */
class SyncPosOrdersRequest extends FormRequest
{
    use HasPosOrderRules, HasPosPaymentRules;

    /** @var array<int, true>|null */
    private ?array $replayIndexes = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'orders' => ['required', 'array', 'min:1', 'max:50'],
            'orders.*.client_idempotency_key' => ['required', 'bail', 'regex:/\A[A-Za-z0-9._:-]{8,100}\z/'],
            'orders.*.client_ref_id' => ['nullable', 'string', 'max:100'],
            'orders.*.mode' => ['nullable', 'in:checkout,open_bill'],
            'orders.*.transacted_at' => ['required', 'date_format:Y-m-d H:i:s'],
            'orders.*.pos_shift_id' => ['nullable', 'integer', 'min:1'],
            'orders.*.initiate_only' => ['nullable', 'boolean'],
        ];

        foreach ($this->posOrderFieldsRules() as $key => $rule) {
            $rules['orders.*.' . $key] = $rule;
        }

        foreach ($this->posOrderItemRules() as $key => $rule) {
            $rules['orders.*.' . $key] = $rule;
        }

        $replayIndexes = $this->replayedOrderIndexes();

        // Batasi pembentukan aturan per indeks ke 50 pesanan pertama; aturan `orders.max:50` yang
        // menolak batch berlebih, jadi tidak perlu membangun ribuan aturan dari input raksasa.
        foreach (array_slice(array_keys($this->orderRows()), 0, 50) as $index) {
            $validateUploadTokens = ! isset($replayIndexes[$index]);

            foreach ($this->posPaymentRules(required: false, validateUploadTokens: $validateUploadTokens) as $key => $rule) {
                $rules["orders.{$index}.{$key}"] = $rule;
            }
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $replayIndexes = $this->replayedOrderIndexes();
            $seenUploads = [];

            foreach (array_slice($this->orderRows(), 0, 50, true) as $index => $order) {
                if (isset($replayIndexes[$index])) {
                    continue;
                }

                foreach ((array) ($order['payments'] ?? []) as $paymentIndex => $payment) {
                    $uploadId = is_array($payment) ? ($payment['upload_id'] ?? null) : null;

                    if (! is_string($uploadId) || $uploadId === '') {
                        continue;
                    }

                    if (isset($seenUploads[$uploadId])) {
                        $validator->errors()->add(
                            "orders.{$index}.payments.{$paymentIndex}.upload_id",
                            __('pos.upload_id_duplicate_batch'),
                        );

                        continue;
                    }

                    $seenUploads[$uploadId] = true;
                }
            }
        });
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('orders')) {
            $this->merge(['orders' => [$this->all()]]);
        }
    }

    /**
     * Indeks pesanan yang merupakan replay idempoten: kuncinya sudah tercatat di perusahaan terminal
     * atau sudah muncul sebelumnya di batch yang sama. Replay tidak mempromosikan upload lagi.
     *
     * @return array<int, true>
     */
    private function replayedOrderIndexes(): array
    {
        if ($this->replayIndexes !== null) {
            return $this->replayIndexes;
        }

        $terminal = $this->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);
        $keys = [];

        foreach (array_slice($this->orderRows(), 0, 50, true) as $index => $order) {
            $key = (string) ($order['client_idempotency_key'] ?? '');

            if ($key !== '') {
                $keys[$index] = $key;
            }
        }

        $existing = [];

        if ($terminal instanceof PosTerminal && $keys !== []) {
            $existing = PosOrder::query()
                ->where('company_id', $terminal->company_id)
                ->whereIn('client_idempotency_key', array_values(array_unique($keys)))
                ->pluck('client_idempotency_key')
                ->mapWithKeys(static fn (mixed $key): array => [(string) $key => true])
                ->all();
        }

        $replay = [];
        $seen = [];

        foreach ($keys as $index => $key) {
            if (isset($existing[$key]) || isset($seen[$key])) {
                $replay[$index] = true;
            }

            $seen[$key] = true;
        }

        return $this->replayIndexes = $replay;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function orderRows(): array
    {
        $orders = $this->input('orders');

        if (! is_array($orders)) {
            return [];
        }

        // Pertahankan indeks asli agar path error `orders.{index}` tetap cocok.
        return array_filter($orders, static fn (mixed $order): bool => is_array($order));
    }
}
