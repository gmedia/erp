<?php

namespace App\Http\Controllers\TelemetryStatus;

use App\Http\Controllers\Controller;
use App\Support\Telemetry\TelemetryRedactor;
use Illuminate\Http\JsonResponse;

/**
 * Read-only, redacted status for the optional OpenTelemetry exporter.
 *
 * Only configuration-derived metadata is returned. Header values, endpoint
 * credentials, query strings, and fragments are never exposed.
 */
class TelemetryStatusController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $endpoint = trim((string) config('opentelemetry.endpoint', ''));
        $allowCloud = (bool) config('opentelemetry.allow_cloud', false);
        $allowPrivateNetwork = (bool) config(
            'opentelemetry.allow_private_network',
            ! $allowCloud,
        );

        return response()->json([
            'enabled' => (bool) config('opentelemetry.enabled', false),
            'service_name' => (string) config(
                'opentelemetry.service_name',
                config('app.name', 'erp'),
            ),
            'exporter_protocol' => 'otlp_http_json',
            'endpoint_configured' => $endpoint !== '',
            'endpoint_host' => $this->sanitizeEndpoint($endpoint),
            'allow_private_network' => $allowPrivateNetwork,
            'sample_rate' => min(
                1.0,
                max(0.0, (float) config('opentelemetry.sample_rate', 1.0)),
            ),
            'max_spans_per_batch' => max(
                1,
                min(128, (int) config('opentelemetry.max_spans_per_batch', 128)),
            ),
            'connect_timeout_seconds' => min(
                0.5,
                max(0.01, (float) config('opentelemetry.connect_timeout_seconds', 0.5)),
            ),
            'timeout_seconds' => min(
                1.5,
                max(0.01, (float) config('opentelemetry.timeout_seconds', 1.5)),
            ),
            'configured_header_names' => $this->configuredHeaderNames(),
            'octane_safe' => true,
            'redaction_rules' => [
                'url_query_string',
                'sql_bindings',
                'sensitive_headers',
            ],
        ]);
    }

    /**
     * Strip query strings, fragments, and userinfo while keeping
     * scheme + host + port + path only.
     */
    private function sanitizeEndpoint(string $endpoint): ?string
    {
        $sanitized = trim(TelemetryRedactor::url(trim($endpoint)));

        if ($sanitized === '') {
            return null;
        }

        $parts = parse_url($sanitized);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) $parts['scheme']);
        $host = (string) $parts['host'];

        if (str_contains($host, ':')) {
            $host = '[' . trim($host, '[]') . ']';
        }

        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = $parts['path'] ?? '';

        return $scheme . '://' . $host . $port . $path;
    }

    /**
     * @return list<string>
     */
    private function configuredHeaderNames(): array
    {
        $names = array_keys(TelemetryRedactor::parseHeaders(
            (string) config('opentelemetry.headers', ''),
        ));

        return array_map(static fn (int|string $name): string => (string) $name, $names);
    }
}
