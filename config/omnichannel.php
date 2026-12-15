<?php

use App\Services\Omnichannel\Adapters\EmailChannelAdapter;
use App\Services\Omnichannel\Adapters\WhatsAppCloudAdapter;

return [

    /*
    |--------------------------------------------------------------------------
    | Registri adapter kanal omnichannel
    |--------------------------------------------------------------------------
    |
    | Peta `channel_type => FQCN adapter` (kelas wajib mengimplementasikan
    | App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter).
    | Adapter konkret juga dapat didaftarkan runtime lewat
    | OmnichannelAdapterManager::extend().
    |
    */

    'adapters' => [
        'whatsapp' => WhatsAppCloudAdapter::class,
        'email' => EmailChannelAdapter::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Default adapter
    |--------------------------------------------------------------------------
    |
    | Nilai default netral; kredensial dan konfigurasi operasional tetap dibaca
    | dari kolom terenkripsi `omnichannel_channels.credentials` / `config`.
    |
    */

    'whatsapp' => [
        'api_version' => env('OMNICHANNEL_WHATSAPP_API_VERSION', 'v20.0'),
        'base_url' => env('OMNICHANNEL_WHATSAPP_BASE_URL', 'https://graph.facebook.com'),
    ],

    'email' => [
        'default_subject' => env('OMNICHANNEL_EMAIL_DEFAULT_SUBJECT', 'Omnichannel reply'),
    ],

];
