<?php

namespace App\Support\Concurrency;

use App\Exceptions\ApiErrorException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
     * Jalankan `$write` atas record yang sudah dikunci (`lockForUpdate`) dan diverifikasi versinya
     * di dalam transaksi yang sama. Ini menutup celah TOCTOU: dua penulis yang membawa versi sama
     * tidak bisa sama-sama lolos cek, karena penulis kedua menunggu kunci lalu melihat `updated_at` baru.
     *
     * Bila klien tidak mengirim `expected_updated_at`, perilaku lama (last-write-wins) dipertahankan.
     *
     * @template TModel of Model
     *
     * @param  TModel  $record  record yang akan diubah (instance dari route model binding)
     * @param  array<string, mixed>  $validated  payload tervalidasi
     * @param  callable(TModel): mixed  $write  mutasi; dipanggil hanya bila versi cocok
     */
    public static function updateIfCurrent(Model $record, array $validated, callable $write): mixed
    {
        $expected = $validated[self::FIELD] ?? null;

        if ($expected === null || $expected === '') {
            return $write($record);
        }

        return DB::transaction(function () use ($record, $expected, $write) {
            $locked = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();

            if ($locked === null) {
                throw (new ModelNotFoundException)->setModel($record::class, [$record->getKey()]);
            }

            self::assertVersion($locked, $expected);

            $result = $write($locked);

            // `updated_at` berpresisi detik: tulis berurutan dalam detik yang sama akan menghasilkan
            // nilai identik dan penulis kedua yang membawa versi lama lolos. Majukan minimal 1 detik.
            $current = self::currentUpdatedAt($locked);
            $expectedAt = self::parse($expected);
            if ($current !== null && $expectedAt !== null && $current->timestamp <= $expectedAt->timestamp) {
                $locked->forceFill(['updated_at' => $expectedAt->copy()->addSecond()])->saveQuietly();
            }

            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $validated  payload tervalidasi; field `expected_updated_at` opsional
     */
    public static function assertNotStale(Model $record, array $validated): void
    {
        $expected = $validated[self::FIELD] ?? null;

        if ($expected === null || $expected === '') {
            return;
        }

        self::assertVersion($record, $expected);
    }

    private static function assertVersion(Model $record, mixed $expected): void
    {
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
