<?php

namespace App\Http\Requests\Wms;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Validasi amplop batch pemindaian RF WMS offline (Track 7C PR2, #1587).
 *
 * Menerima `{ "operations": [...] }`, alias `{ "scans": [...] }`, atau array JSON langsung.
 * Validasi detail tiap operasi dilakukan per item oleh controller agar satu item gagal tidak
 * membatalkan item independen lainnya.
 */
class WmsOfflineBatchScanRequest extends AuthorizedFormRequest
{
    public const MAX_OPERATIONS = 100;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'operations' => ['required', 'array', 'min:1', 'max:' . self::MAX_OPERATIONS],
            'operations.*' => ['array'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $all = $this->all();

        if (array_is_list($all)) {
            $this->merge(['operations' => $all]);

            return;
        }

        if (! $this->has('operations') && $this->has('scans')) {
            $this->merge(['operations' => $this->input('scans')]);
        }
    }
}
