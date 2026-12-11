<?php

use App\Services\Banking\Drivers\StandardCorporateCsvDisbursementDriver;

return [

    /*
    |--------------------------------------------------------------------------
    | Registri driver ekspor instruksi pembayaran AP (Bank Host-to-Host)
    |--------------------------------------------------------------------------
    |
    | Peta `driver key => FQCN adapter` (kelas wajib mengimplementasikan
    | App\Contracts\Banking\BankDisbursementExportDriver). Inti ERP netral
    | terhadap bank/format; format spesifik bank ditambahkan sebagai adapter
    | baru di sini atau lewat BankDisbursementExportManager::extend().
    |
    */

    'drivers' => [
        'standard_corporate_csv' => StandardCorporateCsvDisbursementDriver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Folder berkas instruksi pada disk privat
    |--------------------------------------------------------------------------
    |
    | Berkas berisi nomor rekening pemasok dan nominal pembayaran sehingga
    | hanya ditulis ke disk privat (App\Support\ExportStorage::privateDiskName()).
    |
    */

    'storage_folder' => 'bank-disbursements',

];
