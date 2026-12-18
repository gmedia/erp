<?php

namespace App\Support\Telemetry;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Optional OpenTelemetry request middleware.
 *
 * Short-circuits with zero overhead when `opentelemetry.enabled` is false.
 * When enabled, it initializes a W3C trace context, records the root HTTP span,
 * attaches the `traceparent` response header, and exports during termination.
 */
final class OtlpRequestMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('opentelemetry.enabled', false)) {
            return $next($request);
        }

        $context = app(TelemetrySpanContext::class);
        $root = $context->beginRequest($request->header('traceparent'));
        $startedAt = TelemetrySpanContext::nowUnixNano();
        $method = strtoupper($request->method());
        $path = TelemetryRedactor::url($request->getRequestUri());

        if ($path === '') {
            $path = '/';
        }

        $attributes = [
            'http.request.method' => $method,
            'url.path' => $path,
        ];

        foreach (TelemetryRedactor::headers($request->headers->all()) as $headerName => $headerValue) {
            $attributes['http.request.header.' . $headerName] = $headerValue;
        }

        $rootIndex = $context->addSpan([
            'name' => $method . ' ' . $path,
            'kind' => 2,
            'span_id' => $root['span_id'],
            'parent_span_id' => $root['parent_span_id'],
            'start_time_unix_nano' => $startedAt,
            'end_time_unix_nano' => $startedAt,
            'attributes' => $attributes,
            'status' => ['code' => 0],
        ]);

        $response = null;
        $statusCode = 500;

        try {
            $response = $next($request);
            $statusCode = $response->getStatusCode();

            return $response;
        } catch (Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                $statusCode = $exception->getStatusCode();
            }

            throw $exception;
        } finally {
            $endedAt = TelemetrySpanContext::nowUnixNano();

            if ($response !== null) {
                $response->headers->set('traceparent', $root['traceparent']);
            }

            if ($rootIndex !== null) {
                $finalAttributes = $attributes;
                $finalAttributes['http.response.status_code'] = $statusCode;

                $context->updateSpan($rootIndex, [
                    'end_time_unix_nano' => $endedAt,
                    'attributes' => $finalAttributes,
                    'status' => ['code' => $statusCode >= 500 ? 2 : 1],
                ]);
            }
        }
    }

    public function terminate(Request $request, Response $response): void
    {
        if (! config('opentelemetry.enabled', false)) {
            return;
        }

        try {
            app(OtlpJsonExporter::class)->exportTrace(app(TelemetrySpanContext::class));
        } catch (Throwable) {
            // Export is best-effort and must never fail the response lifecycle.
        }
    }
}
