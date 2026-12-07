<?php

namespace App\Http\Requests\Manufacturing;

use Illuminate\Http\Request;

/**
 * Validasi query ledakan BOM (T4B-PR2, #1080): jumlah target, versi opsional, dan gudang untuk harga pokok.
 */
class ExplodeBomRequest
{
    /**
     * @return array<string, mixed>
     */
    public static function validate(Request $request): array
    {
        return $request->validate([
            'quantity' => ['bail', 'sometimes', 'required', 'regex:/\A\d{1,11}(\.\d{1,4})?\z/', 'numeric', 'gt:0'],
            'version_ulid' => ['bail', 'sometimes', 'string', 'size:26'],
            'warehouse_id' => ['bail', 'sometimes', 'integer', 'exists:warehouses,id'],
        ]);
    }
}
