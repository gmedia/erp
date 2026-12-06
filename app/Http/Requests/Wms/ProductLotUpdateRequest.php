<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Wms\Concerns\ValidatesProductLotPayload;
use App\Models\ProductLot;
use Illuminate\Validation\Validator;

/**
 * Validasi ubah lot produk (T2B-PR3, #1014).
 *
 * Identitas dan kuantitas lot bersifat immutable: field tersebut ditolak `missing`. Hanya tanggal,
 * status (active/quarantine), dan catatan yang boleh diubah. Status `depleted` dikunci di controller.
 * Cabang diperiksa controller sebelum validasi ini berjalan (404 seragam).
 */
class ProductLotUpdateRequest extends AuthorizedFormRequest
{
    use ValidatesProductLotPayload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'manufacture_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'required', 'in:active,quarantine'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'product_id' => ['missing'],
            'warehouse_id' => ['missing'],
            'lot_number' => ['missing'],
            ...$this->rejectSystemFields(),
        ];
    }

    /**
     * Pasangan tanggal efektif (nilai baru, atau nilai tersimpan bila tidak dikirim) harus konsisten.
     * Dipanggil controller setelah lot dimuat, sehingga nilai tersimpan ikut dibandingkan.
     */
    public function assertEffectiveDates(Validator $validator, ProductLot $lot): void
    {
        $manufacture = $this->exists('manufacture_date')
            ? $this->input('manufacture_date')
            : $lot->manufacture_date?->toDateString();

        $expiry = $this->exists('expiry_date')
            ? $this->input('expiry_date')
            : $lot->expiry_date?->toDateString();

        $this->assertExpiryNotBeforeManufacture($validator, $manufacture, $expiry);
    }
}
