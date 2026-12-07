<?php

return [

    /*
    |--------------------------------------------------------------------------
    | PII Blind Index Key (UU PDP, #1035)
    |--------------------------------------------------------------------------
    |
    | Kunci HMAC untuk blind index PII (NIK, NPWP, BPJS, rekening). Dipisah dari
    | APP_KEY agar rotasi/penyimpanan kunci enkripsi tidak ikut mengubah indeks.
    | Bila kosong, kunci diturunkan dari APP_KEY via HKDF (lihat PiiMasker::blindIndex).
    | Format: string biasa atau diawali `base64:`.
    |
    */

    'pii_hmac_key' => env('PII_HMAC_KEY'),

];
