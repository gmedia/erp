<?php

return [

    /*
    |--------------------------------------------------------------------------
    | LLM driver
    |--------------------------------------------------------------------------
    |
    | "openai_compatible" memanggil endpoint chat-completions berformat
    | OpenAI-compatible yang di-host sendiri. "fake" memakai FakeLlmClient
    | deterministik (dipakai CI dan testing).
    |
    */

    'driver' => env('ASSISTANT_DRIVER', 'openai_compatible'),

    /*
    |--------------------------------------------------------------------------
    | Cloud access (O5)
    |--------------------------------------------------------------------------
    |
    | Default false: hanya host self-hosted / lokal / privat yang diizinkan.
    | Aktifkan secara eksplisit bila host publik memang disetujui.
    |
    */

    'allow_cloud' => (bool) env('ASSISTANT_ALLOW_CLOUD', false),

    /*
    |--------------------------------------------------------------------------
    | API key (Opsi A, fallback)
    |--------------------------------------------------------------------------
    |
    | Kunci ini TIDAK PERNAH ditulis ke log, exception, atau respons.
    |
    */

    'api_key' => env('ASSISTANT_API_KEY'),

    /*
    |--------------------------------------------------------------------------
    | Endpoint & model
    |--------------------------------------------------------------------------
    |
    | Tidak ada default penyedia atau model. Isi di .env sesuai host self-hosted,
    | mis. ASSISTANT_BASE_URL=http://127.0.0.1:11434/v1 dan ASSISTANT_MODEL=model-contoh.
    |
    */

    'base_url' => env('ASSISTANT_BASE_URL'),

    'model' => env('ASSISTANT_MODEL'),

    /*
    |--------------------------------------------------------------------------
    | Lock store (F0b-3, temuan B2)
    |--------------------------------------------------------------------------
    |
    | Kosong = ikuti cache store default aplikasi (CACHE_STORE). Default
    | .env.example adalah "database", sehingga tidak ada hardcode store.
    | Set ke "redis" hanya bila Valkey/Redis dikonfigurasi di cache.stores.
    | Null/kosong sama-sama memakai default cache store runtime
    | (Cache::getDefaultDriver()).
    |
    */

    'lock_store' => env('ASSISTANT_LOCK_STORE', ''),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    */

    'queue_connection' => env('ASSISTANT_QUEUE_CONNECTION', 'assistant'),
    'queue' => env('ASSISTANT_QUEUE', 'assistant'),

    /*
    |--------------------------------------------------------------------------
    | Timeouts & limits (detik / langkah)
    |--------------------------------------------------------------------------
    */

    'timeout_connect' => (int) env('ASSISTANT_TIMEOUT_CONNECT', 5),
    'timeout_total' => (int) env('ASSISTANT_TIMEOUT_TOTAL', 90),
    'max_tool_steps' => (int) env('ASSISTANT_MAX_TOOL_STEPS', 4),

    /*
    |--------------------------------------------------------------------------
    | Slot instalasi lock giliran (minimum 4)
    |--------------------------------------------------------------------------
    */

    'max_installation_slots' => (int) env('ASSISTANT_MAX_INSTALLATION_SLOTS', 4),

    /*
    |--------------------------------------------------------------------------
    | Retention percakapan (hari, assistant:prune, temuan B11)
    |--------------------------------------------------------------------------
    */

    'retention_days' => (int) env('ASSISTANT_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | SSE streaming (opt-in, F0d / T2D-PR3)
    |--------------------------------------------------------------------------
    |
    | Default false: klien tetap memakai JSON polling. Saat diaktifkan, hold
    | SSE di-clamp ke 1..3 detik dan interval poll ke 50..1000 ms oleh
    | AssistantSseStreamResponder, agar worker Octane tidak pernah tertahan lama.
    |
    */

    'sse_enabled' => (bool) env('ASSISTANT_SSE_ENABLED', false),
    'sse_max_hold_seconds' => (int) env('ASSISTANT_SSE_MAX_HOLD_SECONDS', 3),
    'sse_poll_interval_ms' => (int) env('ASSISTANT_SSE_POLL_INTERVAL_MS', 150),

];
