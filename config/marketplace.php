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

];
