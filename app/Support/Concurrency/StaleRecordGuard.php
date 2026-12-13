<?php

namespace App\Support\Concurrency;

use App\Exceptions\ApiErrorException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Deteksi konflik versi optimistik (T5C2-PR1, #1368).
 *
 * Klien antrean offline menyertakan `expected_updated_at` (`updated_at` yang terakhir dilihatnya).
 * Bila record sudah berubah sejak itu, mutasi ditolak 409 `stale_record.conflict` dan klien menandai
 * item antrean `conflict` untuk resolusi manual (payload tetap disimpan, tidak ditimpa diam-diam).
 *
 * Perbandingan pada detik: `updated_at` di DB berpresisi detik (MySQL/MariaDB `timestamp`), dan
 * klien hanya menyimpan string yang dikembalikan server. Bila klien tidak mengirim field, guard
 * tidak aktif (perilaku lama tidak berubah).
 */
final class StaleRecordGuard
{
    public const FIELD = 'expected_updated_at';

    /**
     * @param  array<string, mixed>  $validated  payload tervalidasi; field `expected_updated_at` opsional
     */
    public static function assertNotStale(Model $record, array $validated): void
    {
        $expected = $validated[self::FIELD] ?? null;

        if ($expected === null || $expected === '') {
            return;
        }

        $expectedAt = self::parse($expected);
        $currentAt = self::currentUpdatedAt($record);

        if ($expectedAt === null || $currentAt === null) {
            // Format tidak dapat dibaca: jangan asumsikan konflik. Validasi FormRequest yang menangani format.
            return;
        }

        if ($currentAt->timestamp !== $expectedAt->timestamp) {
            throw ApiErrorException::translated(409, 'stale_record.conflict', 'stale_record.conflict');
        }
    }

    private static function currentUpdatedAt(Model $record): ?Carbon
    {
        $value = $record->getAttribute('updated_at');

        return $value instanceof Carbon ? $value : null;
    }

    private static function parse(mixed $value): ?Carbon
    {
        if (! is_string($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
