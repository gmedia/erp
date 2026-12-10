<?php

use App\Services\PaymentGateway\Drivers\DuitkuPaymentGatewayDriver;
use App\Services\PaymentGateway\Drivers\XenditPaymentGatewayDriver;

return [

    /*
    |--------------------------------------------------------------------------
    | Registri driver
    |--------------------------------------------------------------------------
    |
    | Peta `driver key => FQCN adapter` (kelas wajib mengimplementasikan
    | App\Contracts\PaymentGateway\PaymentGatewayDriver). Inti ERP netral
    | terhadap penyedia; adapter konkret didaftarkan di sini oleh PR adapter
    | masing-masing atau lewat PaymentGatewayManager::extend().
    |
    */

    'drivers' => [
        'duitku' => DuitkuPaymentGatewayDriver::class,
        'xendit' => XenditPaymentGatewayDriver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Masa berlaku instruksi pembayaran
    |--------------------------------------------------------------------------
    |
    | Default `expires_at` payment intent (menit) bila penyedia tidak
    | mengembalikan batas waktu sendiri. 1440 menit = 24 jam.
    |
    */

    'default_intent_ttl_minutes' => 1440,

    /*
    |--------------------------------------------------------------------------
    | Kategori kanal domestik (khusus IDR)
    |--------------------------------------------------------------------------
    |
    | Kanal pada kategori ini hanya memproses Rupiah, sehingga tagihan
    | bermata uang selain IDR ditolak saat payment intent dibuat.
    |
    */

    'domestic_idr_only_categories' => ['virtual_account', 'qris', 'ewallet'],

];
