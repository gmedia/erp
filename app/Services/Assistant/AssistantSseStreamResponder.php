<?php

namespace App\Services\Assistant;

use App\Models\AssistantMessage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Transport SSE opt-in untuk giliran Asisten (F0d, T2D-PR3).
 *
 * Layanan ini stateless: tidak menyimpan state per-request pada instance, sehingga
 * aman di bawah Octane. Hold dibatasi ke 1..3 detik agar worker selalu dilepas
 * dalam batas waktu singkat; klien yang masih menunggu akan menyambung ulang
 * lewat event `reconnect` (atau JSON polling bila SSE tidak tersedia).
 */
class AssistantSseStreamResponder
{
    public const MIN_HOLD_SECONDS = 1;

    public const MAX_HOLD_SECONDS = 3;

    public const MIN_POLL_INTERVAL_MS = 50;

    public const MAX_POLL_INTERVAL_MS = 1000;

    public const RECONNECT_RETRY_MS = 500;

    private const TERMINAL_STATUSES = [
        AssistantMessage::STATUS_DONE,
        AssistantMessage::STATUS_FAILED,
        AssistantMessage::STATUS_CANCELLED,
    ];

    /**
     * Tipe event yang hanya boleh dipancarkan oleh stream (frame otoritatif).
     */
    private const CONTROL_EVENT_TYPES = ['done', 'reconnect'];

    public function __construct(
        private readonly AssistantTurnStreamBuffer $buffer,
    ) {}

    public function respond(AssistantMessage $message, int $afterSeq): StreamedResponse
    {
        $maxHoldNs = $this->clampedMaxHoldSeconds() * 1_000_000_000;
        $pollIntervalUs = $this->clampedPollIntervalMs() * 1_000;
        $ulid = (string) $message->ulid;
        $messageId = $message->getKey();

        return new StreamedResponse(function () use ($messageId, $ulid, $afterSeq, $maxHoldNs, $pollIntervalUs): void {
            $startNs = hrtime(true);
            $lastSeq = $afterSeq;

            while (true) {
                $lastSeq = $this->emitPending($ulid, $lastSeq);

                $current = AssistantMessage::query()->whereKey($messageId)->first();

                if ($current === null) {
                    $this->emit('done', [
                        'message_ulid' => $ulid,
                        'status' => AssistantMessage::STATUS_CANCELLED,
                        'content' => null,
                        'finish_reason' => 'cancelled',
                        'error_code' => null,
                        'tokens_in' => 0,
                        'tokens_out' => 0,
                        'tokens_estimated' => false,
                        'last_seq' => $lastSeq,
                        'finished' => true,
                    ], $this->idLine($lastSeq));

                    return;
                }

                if (in_array($current->status, self::TERMINAL_STATUSES, true)) {
                    // Status baru dibaca setelah event terakhir sudah diemit; drain sekali lagi
                    // agar delta/tool yang ditulis sebelum status terminal tidak tercecer.
                    $lastSeq = $this->emitPending($ulid, $lastSeq);

                    $this->emit('done', [
                        'message_ulid' => $ulid,
                        'status' => $current->status,
                        'content' => $current->content,
                        'finish_reason' => $current->finish_reason,
                        'error_code' => $current->error_code,
                        'tokens_in' => $current->tokens_in,
                        'tokens_out' => $current->tokens_out,
                        'tokens_estimated' => $current->tokens_estimated,
                        'last_seq' => $lastSeq,
                        'finished' => true,
                    ], $this->idLine($lastSeq));

                    return;
                }

                if (connection_aborted() !== 0) {
                    return;
                }

                $elapsedNs = hrtime(true) - $startNs;

                if ($elapsedNs >= $maxHoldNs) {
                    $this->emit('reconnect', [
                        'message_ulid' => $ulid,
                        'status' => $current->status,
                        'last_seq' => $lastSeq,
                        'finished' => false,
                        'retry_after_ms' => self::RECONNECT_RETRY_MS,
                    ], 'retry: ' . self::RECONNECT_RETRY_MS);

                    return;
                }

                // Jangan pernah tidur melebihi sisa budget hold.
                $remainingUs = intdiv($maxHoldNs - $elapsedNs, 1_000);
                usleep((int) min($pollIntervalUs, max(1_000, $remainingUs)));
            }
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /**
     * Hold dalam detik, di-clamp ke rentang 1..3 walau config/env diset lebih besar.
     */
    public function clampedMaxHoldSeconds(): int
    {
        return max(self::MIN_HOLD_SECONDS, min(self::MAX_HOLD_SECONDS, (int) config('assistant.sse_max_hold_seconds', self::MAX_HOLD_SECONDS)));
    }

    /**
     * Interval poll dalam milidetik, di-clamp ke rentang 50..1000.
     */
    public function clampedPollIntervalMs(): int
    {
        return max(self::MIN_POLL_INTERVAL_MS, min(self::MAX_POLL_INTERVAL_MS, (int) config('assistant.sse_poll_interval_ms', 150)));
    }

    /**
     * Emit semua event dengan seq > $lastSeq dan kembalikan seq terakhir yang terkirim.
     */
    private function emitPending(string $ulid, int $lastSeq): int
    {
        foreach ($this->buffer->since($ulid, $lastSeq) as $event) {
            $seq = (int) $event['seq'];
            $type = $this->sanitizeEventType((string) $event['type']);

            // Event buffer bertipe control (done/reconnect) dilewati: frame otoritatif
            // dikirim oleh stream sendiri. Seq tetap dimajukan agar tidak diulang.
            if (! in_array($type, self::CONTROL_EVENT_TYPES, true)) {
                $this->emitRaw(
                    'id: ' . $seq,
                    $type,
                    [...$event['payload'], 'seq' => $seq],
                );
            }

            $lastSeq = max($lastSeq, $seq);
        }

        return $lastSeq;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function emit(string $type, array $data, ?string $prefixLine = null): void
    {
        $this->emitRaw($prefixLine, $this->sanitizeEventType($type), $data);
    }

    private function idLine(int $seq): ?string
    {
        return $seq > 0 ? 'id: ' . $seq : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function emitRaw(?string $idOrRetryLine, string $type, array $data): void
    {
        $frame = ($idOrRetryLine !== null ? $idOrRetryLine . "\n" : '')
            . 'event: ' . $type . "\n"
            . 'data: ' . $this->encode($data) . "\n\n";

        echo $frame;

        if (ob_get_level() > 0) {
            @ob_flush();
        }

        flush();
    }

    /**
     * Nama event hanya boleh huruf, angka, titik, garis bawah, atau strip; mencegah injeksi newline.
     */
    private function sanitizeEventType(string $type): string
    {
        $clean = (string) preg_replace('/[^a-zA-Z0-9._-]/', '', $type);

        return $clean !== '' ? $clean : 'message';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encode(array $data): string
    {
        $encoded = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        return is_string($encoded) ? $encoded : '{}';
    }
}
