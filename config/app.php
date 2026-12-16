<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME', 'Laravel'),

    /*
    |--------------------------------------------------------------------------
    | Application Version
    |--------------------------------------------------------------------------
    |
    | Versi rilis aplikasi (mis. tag build). Ditampilkan di halaman Kesehatan Sistem.
    |
    */

    'version' => env('APP_VERSION', 'dev'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    // Proxy/LB tepercaya untuk header X-Forwarded-* (topologi HA multi-node, #1283).
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost')),
    'endpoint' => env('APP_ENDPOINT', 'http://localhost'),

    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost')),

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => env('APP_LOCALE', 'en'),

    'fallback_locale' => env('APP_FALLBACK_LOCALE', 'en'),

    'faker_locale' => env('APP_FAKER_LOCALE', 'en_US'),

    'available_locales' => ['en', 'id'],

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [
        ...array_filter(
            explode(',', env('APP_PREVIOUS_KEYS', ''))
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => env('APP_MAINTENANCE_DRIVER', 'file'),
        'store' => env('APP_MAINTENANCE_STORE', 'database'),
    ],

    /*
     |--------------------------------------------------------------------------
     | Admin Email
     |--------------------------------------------------------------------------
     |
     | This email address is used to identify the admin user of the application.
     | It is used to send notifications and other important messages to the admin.
     |
     */

    'admin' => env('APP_ADMIN', 'admin@example.com'),

    /*
    |--------------------------------------------------------------------------
    | Base Currency & Supported Transaction Currencies
    |--------------------------------------------------------------------------
    |
    | `base_currency` is the canonical currency for all aggregated reports,
    | dashboards, and journal entries until a full FX subsystem ships
    | (see Oracle H3 — task.handoff-archive.md).
    |
    | `supported_transaction_currencies` is the whitelist applied at the
    | FormRequest layer for transactional `currency` fields on:
    | purchase_orders, supplier_bills, customer_invoices, ap_payments,
    | ar_receipts, assets. Only values in this list may be persisted.
    |
    | TODO(H3-Wave2): widen this list when the full FX subsystem
    | (currency_rates table + exchange_rate columns + ConvertsCurrency trait)
    | ships. Until then, mixed-currency aggregations would silently miscount.
    |
    */

    'base_currency' => env('APP_BASE_CURRENCY', 'IDR'),

    'supported_transaction_currencies' => ['IDR'],

    /*
    |--------------------------------------------------------------------------
    | Rate Limiting Override
    |--------------------------------------------------------------------------
    |
    | Set to true (via DISABLE_RATE_LIMITING env var) to bypass all rate
    | limiting. Primarily used during E2E testing to prevent 429 errors
    | when Playwright runs parallel tests against the dev server.
    |
    */

    'disable_rate_limiting' => env('DISABLE_RATE_LIMITING', false),

    // Default `throttle:api` budget per user per minute. The SPA loads many
    // endpoints per page, so 240/min avoids 429s while still bounding abuse.
    'api_rate_limit_per_minute' => (int) env('API_RATE_LIMIT_PER_MINUTE', 240),

];
