<?php

declare(strict_types=1);

namespace App\Support\SalesOrders;

use App\Models\Setting;

/**
 * Pengaturan pesanan yang melebihi stok (#2261), berlaku untuk seluruh perusahaan di instalasi ini.
 *
 * Hanya menentukan apakah konfirmasi boleh menyisakan kekurangan. Kekurangan yang sudah ada tetap diisi walau dimatikan.
 */
final class SalesBackorderSettings
{
    public static function enabled(): bool
    {
        return (bool) Setting::get('sales_backorder_enabled', false);
    }
}
