<?php

namespace App\Http\Requests\Marketplace;

/**
 * Validasi pembuatan pemetaan produk marketplace (T6C-MKT-PR3, #1462).
 */
class StoreMarketplaceProductMappingRequest extends SaveMarketplaceProductMappingRequest
{
    protected function isCreate(): bool
    {
        return true;
    }
}
