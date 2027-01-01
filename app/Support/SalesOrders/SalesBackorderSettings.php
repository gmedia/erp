<?php

declare(strict_types=1);

namespace App\Support\SalesOrders;

use App\Models\Company;
use App\Models\Setting;

/**
 * Pengaturan pesanan yang melebihi stok (#2261, #2281), dapat ditimpa per perusahaan dengan fallback global.
 *
 * Hanya menentukan apakah konfirmasi boleh menyisakan kekurangan. Kekurangan yang sudah ada tetap diisi walau dimatikan.
 */
final class SalesBackorderSettings
{
    public static function enabled(?int $companyId = null): bool
    {
        if ($companyId !== null) {
            $override = Company::query()->whereKey($companyId)->value('sales_backorder_enabled');

            if ($override !== null) {
                return (bool) $override;
            }
        }

        return (bool) Setting::get('sales_backorder_enabled', false);
    }
}
