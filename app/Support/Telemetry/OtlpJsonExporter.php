<?php

namespace App\Support\Telemetry;

use App\Services\ApOcr\OnPremiseEndpointUrlGuard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\Health\Checks\Result;
use Stringable;
use Throwable;

/**
 * Best-effort OTLP/HTTP JSON exporter for traces and system-health metrics.
 *
 * The collector endpoint is validated on every export through
 * OnPremiseEndpointUrlGuard (DNS-pinned CURLOPT_RESOLVE, no redirects).
 * Failures are swallowed and logged at most once per 60 seconds so telemetry
 * can never break business transactions.
 */
final class OtlpJsonExporter
{
    private const SCOPE_NAME = 'erp.telemetry';

    private const SCOPE_VERSION = '1.0.0';

    private const MAX_CONNECT_TIMEOUT_SECONDS = 0.5;

    private const MAX_TIMEOUT_SECONDS = 1.5;

    private const WARN_THROTTLE_KEY = 'otel:exporter:warn_throttle';

    private const WARN_THROTTLE_SECONDS = 60;

    public function __construct(
        private readonly ?OnPremiseEndpointUrlGuard $endpointGuard = null,
    ) {}

    public function exportTrace(TelemetrySpanContext $context): bool
    {
        return $this->exportSpans($context->spans(), $context->currentTraceId());
    }

    public function export(TelemetrySpanContext $context): bool
    {
        return $this->exportTrace($context);
    }

    /**
     * @param  array<int, array<string, mixed>>  $spans
     */
    public function exportSpans(array $spans, ?string $traceId = null): bool
    {
        if ($spans === []) {
            return true;
        }

        return $this->send('/v1/traces', $this->buildTracePayload($spans, $traceId));
    }

    /**
     * @param  iterable<mixed>  $results
     */
    public function exportHealthMetrics(iterable $results): bool
    {
        $payload = $this->buildMetricsPayload($results);
        $dataPoints = $payload['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0]['gauge']['dataPoints'] ?? [];

        if ($dataPoints === []) {
            return true;
        }

        return $this->send('/v1/metrics', $payload);
    }

    /**
     * @param  iterable<mixed>  $results
     */
    public function exportMetrics(iterable $results): bool
    {
        return $this->exportHealthMetrics($results);
    }

    /**
     * @param  array<int, mixed>  $spans
     * @return array<string, mixed>
     */
    public function buildTracePayload(array $spans, ?string $traceId = null): array
    {
        $fallbackTraceId = is_string($traceId) && preg_match('/\A[0-9a-f]{32}\z/', $traceId) === 1
            ? $traceId
            : bin2hex(random_bytes(16));

        $otlpSpans = [];

        foreach ($spans as $span) {
            if (! is_array($span)) {
                continue;
            }

            $spanTraceId = $span['trace_id'] ?? $fallbackTraceId;

            if (! is_string($spanTraceId) || preg_match('/\A[0-9a-f]{32}\z/', $spanTraceId) !== 1) {
                $spanTraceId = $fallbackTraceId;
            }

            $spanId = $span['span_id'] ?? bin2hex(random_bytes(8));
            $start = (int) ($span['start_time_unix_nano'] ?? TelemetrySpanContext::nowUnixNano());
            $end = (int) ($span['end_time_unix_nano'] ?? $start);

            if ($end < $start) {
                $end = $start;
            }

            $entry = [
                'traceId' => $spanTraceId,
                'spanId' => (string) $spanId,
                'name' => (string) ($span['name'] ?? 'unknown'),
                'kind' => (int) ($span['kind'] ?? 1),
                'startTimeUnixNano' => (string) $start,
                'endTimeUnixNano' => (string) $end,
                'attributes' => $this->encodeAttributes((array) ($span['attributes'] ?? [])),
            ];

            $parentSpanId = $span['parent_span_id'] ?? null;

            if (is_string($parentSpanId) && $parentSpanId !== '') {
                $entry['parentSpanId'] = $parentSpanId;
            }

            if (isset($span['status']) && is_array($span['status'])) {
                $entry['status'] = $span['status'];
            }

            $otlpSpans[] = $entry;
        }

        return [
            'resourceSpans' => [[
                'resource' => [
                    'attributes' => $this->encodeAttributes($this->resourceAttributes()),
                ],
                'scopeSpans' => [[
                    'scope' => [
                        'name' => self::SCOPE_NAME,
                        'version' => self::SCOPE_VERSION,
                    ],
                    'spans' => $otlpSpans,
                ]],
            ]],
        ];
    }

    /**
     * @param  iterable<mixed>  $results
     * @return array<string, mixed>
     */
    public function buildMetricsPayload(iterable $results): array
    {
        $dataPoints = [];

        foreach ($results as $result) {
            if (! $result instanceof Result) {
                continue;
            }

            $status = (string) $result->status;
            $check = isset($result->check) ? $result->check : null;
            $name = $check !== null ? (string) $check->getName() : 'unknown';
            $label = $check !== null ? (string) $check->getLabel() : $name;
            $endedAt = $result->ended_at ?? now();
            $timeUnixNano = ((int) $endedAt->format('U')) * 1_000_000_000
                + ((int) $endedAt->format('u')) * 1000;

            $dataPoints[] = [
                'attributes' => $this->encodeAttributes([
                    'health.check.name' => $name,
                    'health.check.label' => $label,
                    'health.check.status' => $status,
                ]),
                'timeUnixNano' => (string) $timeUnixNano,
                'asInt' => (string) $this->healthStatusValue($status),
            ];
        }

        $metrics = [];

        if ($dataPoints !== []) {
            $metrics[] = [
                'name' => 'erp.health.check.status',
                'description' => 'System health check status (0=ok, 1=warning, 2=failed, 3=crashed, 4=skipped).',
                'unit' => '1',
                'gauge' => [
                    'dataPoints' => $dataPoints,
                ],
            ];
        }

        return [
            'resourceMetrics' => [[
                'resource' => [
                    'attributes' => $this->encodeAttributes($this->resourceAttributes()),
                ],
                'scopeMetrics' => [[
                    'scope' => [
                        'name' => self::SCOPE_NAME,
                        'version' => self::SCOPE_VERSION,
                    ],
                    'metrics' => $metrics,
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function send(string $pathSuffix, array $payload): bool
    {
        try {
            $endpoint = (string) config('opentelemetry.endpoint', '');
            $allowCloud = (bool) config('opentelemetry.allow_cloud', false);
            $target = $this->guard()->validateEndpoint($endpoint, $allowCloud, $pathSuffix);

            $timeout = min(
                self::MAX_TIMEOUT_SECONDS,
                max(0.01, (float) config('opentelemetry.timeout_seconds', self::MAX_TIMEOUT_SECONDS)),
            );
            $connectTimeout = min(
                self::MAX_CONNECT_TIMEOUT_SECONDS,
                $timeout,
                max(0.01, (float) config('opentelemetry.connect_timeout_seconds', self::MAX_CONNECT_TIMEOUT_SECONDS)),
            );

            $request = Http::acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->connectTimeout($connectTimeout)
                ->withOptions([
                    'allow_redirects' => $target['allow_redirects'],
                    'curl' => $target['curl'],
                ]);

            $headers = TelemetryRedactor::parseHeaders((string) config('opentelemetry.headers', ''));

            if ($headers !== []) {
                $request = $request->withHeaders($headers);
            }

            $response = $request->post($target['url'], $payload);

            if (! $response->successful()) {
                $this->warnOnce('opentelemetry.export_failed', [
                    'status' => $response->status(),
                ]);

                return false;
            }

            return true;
        } catch (Throwable $exception) {
            $this->warnOnce('opentelemetry.export_failed', [
                'exception' => $exception::class,
                'message' => $this->sanitizeLogMessage($exception->getMessage()),
            ]);

            return false;
        }
    }

    private function guard(): OnPremiseEndpointUrlGuard
    {
        return $this->endpointGuard ?? new OnPremiseEndpointUrlGuard;
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceAttributes(): array
    {
        $attributes = [
            'service.name' => (string) config('opentelemetry.service_name', config('app.name', 'erp')),
            'deployment.environment' => (string) config('opentelemetry.environment', config('app.env', 'production')),
        ];

        $version = config('app.version');

        if (is_scalar($version) && trim((string) $version) !== '') {
            $attributes['service.version'] = (string) $version;
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<array{key: string, value: array<string, mixed>}>
     */
    private function encodeAttributes(array $attributes): array
    {
        $encoded = [];

        foreach ($attributes as $key => $value) {
            $encodedValue = $this->encodeValue($value);

            if ($encodedValue === null) {
                continue;
            }

            $encoded[] = [
                'key' => (string) $key,
                'value' => $encodedValue,
            ];
        }

        return $encoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function encodeValue(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return ['boolValue' => $value];
        }

        if (is_int($value)) {
            return ['intValue' => (string) $value];
        }

        if (is_float($value)) {
            return ['doubleValue' => $value];
        }

        if (is_string($value)) {
            return ['stringValue' => $value];
        }

        if (is_array($value)) {
            $values = [];

            foreach ($value as $item) {
                $encoded = $this->encodeValue($item);

                if ($encoded !== null) {
                    $values[] = $encoded;
                }
            }

            return ['arrayValue' => ['values' => $values]];
        }

        if ($value instanceof Stringable) {
            return ['stringValue' => (string) $value];
        }

        return null;
    }

    private function healthStatusValue(string $status): int
    {
        return match (strtolower($status)) {
            'ok' => 0,
            'warning' => 1,
            'failed' => 2,
            'crashed' => 3,
            'skipped' => 4,
            default => 5,
        };
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function warnOnce(string $message, array $context): void
    {
        try {
            if (! Cache::add(self::WARN_THROTTLE_KEY, 1, self::WARN_THROTTLE_SECONDS)) {
                return;
            }

            Log::warning($message, $context);
        } catch (Throwable) {
            // Logging or cache failures must never break business transactions.
        }
    }

    private function sanitizeLogMessage(string $message): string
    {
        $sanitized = TelemetryRedactor::url($message);
        $sanitized = preg_replace(
            '/\b(password|secret|token|key|authorization|cookie)\s*[=:]\s*\S+/i',
            '$1=[REDACTED]',
            $sanitized,
        ) ?? $sanitized;

        return substr($sanitized, 0, 500);
    }
}
