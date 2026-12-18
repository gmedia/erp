<?php

namespace App\Support\Telemetry;

/**
 * Request-scoped telemetry span buffer (Octane/Swoole safe; no mutable static state).
 */
final class TelemetrySpanContext
{
    public const MAX_SPANS_HARD_CAP = 128;

    private const TRACEPARENT_PATTERN = '/\A00-(?!0{32})([0-9a-f]{32})-(?!0{16})([0-9a-f]{16})-([0-9a-f]{2})\z/';

    private ?string $traceId = null;

    private ?string $rootSpanId = null;

    private ?string $parentSpanId = null;

    private string $traceFlags = '01';

    /** @var list<array<string, mixed>> */
    private array $spans = [];

    private int $droppedSpanCount = 0;

    public static function nowUnixNano(): int
    {
        [$microseconds, $seconds] = explode(' ', microtime());

        return ((int) $seconds) * 1_000_000_000
            + ((int) round(((float) $microseconds) * 1_000_000)) * 1000;
    }

    /**
     * @return array{trace_id: string, span_id: string, parent_span_id: ?string, trace_flags: string, traceparent: string}
     */
    public function beginRequest(?string $traceparent): array
    {
        $this->reset();

        $parsed = $this->parseTraceparent($traceparent);

        if ($parsed !== null) {
            $this->traceId = $parsed['trace_id'];
            $this->parentSpanId = $parsed['parent_span_id'];
            $this->traceFlags = $parsed['trace_flags'];
        } else {
            $this->traceId = bin2hex(random_bytes(16));
            $this->parentSpanId = null;
            $this->traceFlags = '01';
        }

        $this->rootSpanId = bin2hex(random_bytes(8));

        return [
            'trace_id' => $this->traceId,
            'span_id' => $this->rootSpanId,
            'parent_span_id' => $this->parentSpanId,
            'trace_flags' => $this->traceFlags,
            'traceparent' => $this->traceparent() ?? '',
        ];
    }

    /**
     * @return array{trace_id: string, parent_span_id: string, trace_flags: string}|null
     */
    public function parseTraceparent(?string $traceparent): ?array
    {
        if ($traceparent === null || preg_match(self::TRACEPARENT_PATTERN, $traceparent, $matches) !== 1) {
            return null;
        }

        return [
            'trace_id' => $matches[1],
            'parent_span_id' => $matches[2],
            'trace_flags' => $matches[3],
        ];
    }

    public function traceparent(): ?string
    {
        if ($this->traceId === null || $this->rootSpanId === null) {
            return null;
        }

        return sprintf('00-%s-%s-%s', $this->traceId, $this->rootSpanId, $this->traceFlags);
    }

    public function currentTraceId(): ?string
    {
        return $this->traceId;
    }

    public function currentSpanId(): ?string
    {
        return $this->rootSpanId;
    }

    public function parentSpanId(): ?string
    {
        return $this->parentSpanId;
    }

    public function newSpanId(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * @param  array<string, mixed>  $span
     * @return int|null Index of the stored span, or null when the ring buffer is full.
     */
    public function addSpan(array $span): ?int
    {
        $maxSpans = max(1, min(self::MAX_SPANS_HARD_CAP, (int) config('opentelemetry.max_spans_per_batch', self::MAX_SPANS_HARD_CAP)));

        if (count($this->spans) >= $maxSpans) {
            $this->droppedSpanCount++;

            return null;
        }

        $this->spans[] = $span;

        return array_key_last($this->spans);
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function updateSpan(int $index, array $changes): void
    {
        if (! array_key_exists($index, $this->spans)) {
            return;
        }

        $this->spans[$index] = array_merge($this->spans[$index], $changes);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function spans(): array
    {
        return $this->spans;
    }

    public function droppedSpanCount(): int
    {
        return $this->droppedSpanCount;
    }

    public function reset(): void
    {
        $this->traceId = null;
        $this->rootSpanId = null;
        $this->parentSpanId = null;
        $this->traceFlags = '01';
        $this->spans = [];
        $this->droppedSpanCount = 0;
    }
}
