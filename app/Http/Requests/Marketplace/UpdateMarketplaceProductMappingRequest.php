<?php

namespace App\Http\Requests\Marketplace;

/**
 * Validasi pembaruan pemetaan produk marketplace (T6C-MKT-PR3, #1462).
 */
class UpdateMarketplaceProductMappingRequest extends SaveMarketplaceProductMappingRequest
{
    protected function isCreate(): bool
    {
        return false;
    }
}
