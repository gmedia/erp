<?php

declare(strict_types=1);

namespace App\Exceptions\Omnichannel;

use RuntimeException;
use Throwable;

/**
 * Kegagalan adapter omnichannel (konfigurasi tidak lengkap atau penyedia menolak).
 * Pesan tidak pernah memuat token/kredensial mentah.
 */
class OmnichannelAdapterException extends RuntimeException
{
    public static function forChannel(string $channelType, string $reason, ?Throwable $previous = null): self
    {
        return new self("Omnichannel adapter [{$channelType}] failed: {$reason}", 0, $previous);
    }
}
