<?php

/*
|--------------------------------------------------------------------------
| AP OCR (T8A-PR3a, #1646)
|--------------------------------------------------------------------------
|
| Driver default nonaktif. `base_url` dan `allow_cloud` hanya dibaca dari
| konfigurasi ini oleh OnPremiseEndpointUrlGuard (tidak pernah dari input
| request/pengguna). Mode on-premise mengizinkan loopback, RFC1918, dan ULA;
| mode cloud mewajibkan HTTPS dan menolak alamat internal.
|
*/

return [
    'driver' => env('AP_OCR_DRIVER', 'disabled'),
    'allow_cloud' => (bool) env('AP_OCR_ALLOW_CLOUD', false),
    'base_url' => env('AP_OCR_BASE_URL'),
    'api_key' => env('AP_OCR_API_KEY'),
    'model' => env('AP_OCR_MODEL'),
    'timeout_connect' => (int) env('AP_OCR_TIMEOUT_CONNECT', 5),
    'timeout_total' => (int) env('AP_OCR_TIMEOUT_TOTAL', 60),
];
