<?php

return [
    // Retensi log pemakaian API key (hari). Dipangkas harian oleh `api-keys:prune-usage-logs`.
    'usage_log_retention_days' => (int) env('API_KEY_USAGE_LOG_RETENTION_DAYS', 90),

    // Batas request per menit per key (limiter khusus; `throttle:api` dikecualikan di /api/external/v1).
    'default_rate_limit_per_minute' => 60,
    'max_rate_limit_per_minute' => 600,
];
