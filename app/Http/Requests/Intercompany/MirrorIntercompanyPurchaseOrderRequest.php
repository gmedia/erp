<?php

namespace App\Http\Requests\Intercompany;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Input mirror Purchase Order ke draft Sales Order (#2310). Dokumen dirujuk lewat ULID publik.
 */
class MirrorIntercompanyPurchaseOrderRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'purchase_order_ulid' => ['bail', 'required', 'string', 'max:40'],
        ];
    }
}
