<?php

return [
    // Outbound HTTPS webhook for system health status transitions (empty = disabled).
    'alert_webhook_url' => trim((string) env('SYSTEM_HEALTH_ALERT_WEBHOOK_URL', '')),
    'alert_webhook_secret' => trim((string) env('SYSTEM_HEALTH_ALERT_WEBHOOK_SECRET', '')),
    'alert_webhook_timeout_seconds' => max(1, min(10, (int) env('SYSTEM_HEALTH_ALERT_WEBHOOK_TIMEOUT_SECONDS', 10))),
];
