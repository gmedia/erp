<?php

/*
|--------------------------------------------------------------------------
| OpenTelemetry (T9C-PR3, #1678)
|--------------------------------------------------------------------------
|
| Zero-lock-in, optional OTLP/HTTP JSON exporter. Disabled by default so
| on-premise installations pay zero overhead until explicitly enabled.
| Endpoint and headers are read only from this configuration (never from
| request/user input); OtlpJsonExporter validates the endpoint through
| OnPremiseEndpointUrlGuard before sending telemetry.
|
*/

$connectTimeout = (float) env('OTEL_CONNECT_TIMEOUT', 0.5);
$timeout = (float) env('OTEL_TIMEOUT', 1.5);
$maxSpans = (int) env('OTEL_MAX_SPANS_PER_BATCH', 128);
$allowCloud = (bool) env('OTEL_ALLOW_CLOUD_ENDPOINT', false);
$allowPrivate = (bool) env('OTEL_ALLOW_PRIVATE_ENDPOINT', ! $allowCloud);
$cloudMode = $allowCloud || ! $allowPrivate;
$sampleRate = (float) env('OTEL_TRACES_SAMPLER_ARG', 1.0);

return [
    'enabled' => (bool) env('OTEL_ENABLED', false),
    'service_name' => (string) env('OTEL_SERVICE_NAME', env('APP_NAME', 'erp')),
    'environment' => (string) env('OTEL_ENVIRONMENT', env('APP_ENV', 'production')),
    'endpoint' => (string) env('OTEL_EXPORTER_OTLP_ENDPOINT', ''),
    'allow_cloud' => $cloudMode,
    'allow_private_network' => ! $cloudMode,
    'headers' => (string) env('OTEL_EXPORTER_OTLP_HEADERS', ''),
    'connect_timeout_seconds' => min(0.5, max(0.01, $connectTimeout)),
    'timeout_seconds' => min(1.5, max(0.01, $timeout)),
    'max_spans_per_batch' => max(1, min(128, $maxSpans)),
    'sample_rate' => min(1.0, max(0.0, $sampleRate)),
    'slow_query_threshold_ms' => max(0.0, (float) env('OTEL_SLOW_QUERY_MS', 50.0)),
];
