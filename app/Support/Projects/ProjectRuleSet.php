<?php

namespace App\Support\Projects;

use Illuminate\Validation\ValidationException;

/**
 * Aturan validasi & pemeriksaan bersama modul Proyek (T4C-PR1, #1073).
 *
 * - Nominal DECIMAL(18,2): maksimal 16 digit bulat + 2 desimal, menolak notasi ilmiah (`1e5`).
 * - Persentase DECIMAL(5,2): 0..100.
 * - FK memakai `integer:strict` agar boolean/array/string tidak dikonversi diam-diam; `bail` selalu
 *   mendahului `exists:` agar input array tidak pernah memicu HTTP 500.
 */
final class ProjectRuleSet
{
    public const MONEY_REGEX = 'regex:/\A\d{1,16}(\.\d{1,2})?\z/';

    public const PERCENT_REGEX = 'regex:/\A(100(\.0{1,2})?|\d{1,2}(\.\d{1,2})?)\z/';

    public const DATE_FORMAT = 'date_format:Y-m-d';

    /**
     * @param  list<string>  $extra
     * @return list<string>
     */
    public static function money(bool $isCreate = true, array $extra = []): array
    {
        return [...($isCreate ? ['bail', 'nullable'] : ['bail', 'sometimes', 'nullable']), 'numeric', ...$extra, self::MONEY_REGEX];
    }

    /**
     * Persentase DECIMAL(5,2) 0..100, menolak notasi ilmiah.
     *
     * @return list<string>
     */
    public static function percent(): array
    {
        return ['bail', 'sometimes', 'nullable', 'numeric', self::PERCENT_REGEX];
    }

    /**
     * Buang `null` eksplisit untuk kolom NOT NULL ber-default agar tidak memicu galat DB (HTTP 500).
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    public static function dropNulls(array $data, array $columns): array
    {
        foreach ($columns as $column) {
            if (array_key_exists($column, $data) && $data[$column] === null) {
                unset($data[$column]);
            }
        }

        return $data;
    }

    /**
     * @return list<string>
     */
    public static function date(bool $isCreate = true): array
    {
        return [...($isCreate ? ['bail', 'nullable'] : ['bail', 'sometimes', 'nullable']), self::DATE_FORMAT];
    }

    /**
     * Rentang tanggal harus berurutan (Y-m-d dibandingkan sebagai string leksikografis).
     */
    public static function assertOrdered(?string $start, ?string $end, string $field, string $messageKey = 'projects.date_range_invalid'): void
    {
        if ($start !== null && $end !== null && $end < $start) {
            throw ValidationException::withMessages([$field => [__($messageKey)]]);
        }
    }
}
