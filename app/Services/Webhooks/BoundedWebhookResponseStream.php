<?php

namespace App\Services\Webhooks;

use App\Models\WebhookDelivery;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Stringable;

/**
 * Sink respons webhook berbatas (#1091): menjaga cURL tetap dipakai (CURLOPT_RESOLVE / PROTOCOLS / MAXREDIRS)
 * sekaligus mencegah body respons tak berbatas menghabiskan memori atau disk.
 *
 * - Hanya `RESPONSE_BODY_LIMIT + 4` byte pertama disimpan (cukup untuk memotong rapi di batas UTF-8).
 * - Byte berikutnya sampai batas kawat dibuang diam-diam (respons sah yang besar tetap sukses).
 * - Total byte melewati batas kawat: `write()` mengembalikan 0 sehingga cURL memutus koneksi (CURLE_WRITE_ERROR).
 */
class BoundedWebhookResponseStream implements StreamInterface, Stringable
{
    public const WIRE_LIMIT = 1_048_576;

    private string $buffer = '';

    private int $total = 0;

    private int $position = 0;

    private bool $closed = false;

    public static function keepLimit(): int
    {
        return WebhookDelivery::RESPONSE_BODY_LIMIT + 4;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        $this->closed = true;

        return null;
    }

    public function getSize(): ?int
    {
        return strlen($this->buffer);
    }

    public function tell(): int
    {
        return $this->position;
    }

    public function eof(): bool
    {
        return $this->position >= strlen($this->buffer);
    }

    public function isSeekable(): bool
    {
        return true;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        $size = strlen($this->buffer);

        $target = match ($whence) {
            SEEK_SET => $offset,
            SEEK_CUR => $this->position + $offset,
            SEEK_END => $size + $offset,
            default => throw new RuntimeException('Invalid whence'),
        };

        if ($target < 0) {
            throw new RuntimeException('Unable to seek to a negative position');
        }

        $this->position = min($target, $size);
    }

    public function rewind(): void
    {
        $this->position = 0;
    }

    public function isWritable(): bool
    {
        return ! $this->closed;
    }

    public function write(string $string): int
    {
        $length = strlen($string);

        if ($this->closed || $length === 0) {
            return $this->closed ? 0 : $length;
        }

        if ($this->total + $length > self::WIRE_LIMIT) {
            // 0 byte tertulis => cURL membatalkan transfer (CURLE_WRITE_ERROR).
            return 0;
        }

        $this->total += $length;

        $room = self::keepLimit() - strlen($this->buffer);

        if ($room > 0) {
            $this->buffer .= substr($string, 0, $room);
        }

        return $length;
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function read(int $length): string
    {
        if ($length <= 0 || $this->closed) {
            return '';
        }

        $chunk = substr($this->buffer, $this->position, $length);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $rest = substr($this->buffer, $this->position);
        $this->position = strlen($this->buffer);

        return $rest;
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }

    public function __toString(): string
    {
        return $this->buffer;
    }
}
