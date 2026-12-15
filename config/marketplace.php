<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Registri adapter marketplace
    |--------------------------------------------------------------------------
    |
    | Peta `provider => FQCN adapter` (kelas wajib mengimplementasikan
    | App\Services\Marketplace\Contracts\MarketplaceAdapter).
    | Adapter konkret per marketplace dipasang sebagai paket opsional (PR2) dan
    | juga dapat didaftarkan runtime lewat MarketplaceAdapterManager::extend().
    |
    */

    'adapters' => [],

    /*
    |--------------------------------------------------------------------------
    | Ukuran batch sinkronisasi stok/harga
    |--------------------------------------------------------------------------
    |
    | Jumlah maksimum pemetaan produk yang didorong per pemanggilan
    | MarketplaceStockSyncService / MarketplacePriceSyncService.
    |
    */

    'sync_batch_size' => 50,

];
