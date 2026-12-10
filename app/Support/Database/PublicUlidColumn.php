<?php

namespace App\Support\Database;

use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Uid\Ulid;

/**
 * Helper migrasi untuk menambah kolom publik `ulid` (char 26, unique) pada tabel
 * yang sudah berisi data (#817/#818).
 *
 * Urutan aman untuk tabel besar:
 *   1. tambah kolom nullable (tanpa mengunci data lama),
 *   2. backfill per chunk memakai `chunkById` (tidak memuat seluruh baris),
 *      ULID dibuat dari `created_at` bila ada sehingga urutan waktu tetap,
 *   3. unique index,
 *   4. not null.
 *
 * Idempoten: kolom yang sudah ada hanya di-backfill untuk baris yang masih null.
 */
class PublicUlidColumn
{
    /** Ukuran potongan backfill. */
    public const CHUNK_SIZE = 1000;

    public static function add(string $table, string $column = 'ulid'): void
    {
        if (! Schema::hasColumn($table, $column)) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->char($column, 26)->nullable()->after('id');
            });
        }

        self::backfill($table, $column);

        if (! Schema::hasIndex($table, [$column], 'unique')) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->unique($column);
            });
        }

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->char($column, 26)->nullable(false)->change();
        });
    }

    /**
     * Kebalikan `add()`: idempoten, hanya menghapus unique index/kolom yang masih ada.
     */
    public static function drop(string $table, string $column = 'ulid'): void
    {
        if (! Schema::hasColumn($table, $column)) {
            return;
        }

        $hasUnique = Schema::hasIndex($table, [$column], 'unique');

        Schema::table($table, function (Blueprint $blueprint) use ($column, $hasUnique): void {
            if ($hasUnique) {
                $blueprint->dropUnique([$column]);
            }

            $blueprint->dropColumn($column);
        });
    }

    /**
     * Isi ULID untuk baris yang belum punya, per chunk berdasarkan PK.
     */
    public static function backfill(string $table, string $column = 'ulid', int $chunkSize = self::CHUNK_SIZE): int
    {
        $filled = 0;

        DB::table($table)
            ->whereNull($column)
            ->orderBy('id')
            ->chunkById($chunkSize, function ($rows) use ($table, $column, &$filled): void {
                foreach ($rows as $row) {
                    $createdAt = self::timestampOf($row);

                    DB::table($table)
                        ->where('id', $row->id)
                        ->whereNull($column)
                        ->update([$column => self::generate($createdAt)]);

                    $filled++;
                }
            }, 'id');

        return $filled;
    }

    /**
     * ULID dari waktu pembuatan baris. Bagian acak tetap menjamin keunikan.
     */
    public static function generate(?DateTimeInterface $at = null): string
    {
        return strtolower(Ulid::generate($at));
    }

    private static function timestampOf(object $row): ?DateTimeImmutable
    {
        $value = $row->created_at ?? null;

        if (! is_string($value) || $value === '') {
            return null;
        }

        return new DateTimeImmutable($value);
    }
}
