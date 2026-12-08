<?php

namespace App\Support\Company;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilderContract;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilderContract;
use Illuminate\Database\Eloquent\Builder;

/**
 * Batas perusahaan untuk query (T4D-PR3b, #1121). Tanpa state (aman untuk Octane).
 *
 * `$companyId` null = tanpa batasan (caller lama/command/job tetap identik). Baris tanpa `company_id`
 * (data legacy sebelum backfill) dianggap milik perusahaan default, selaras dengan write-hook
 * `AssignsCompanyId` dan backfill T4D-PR2: ikut tampil hanya saat perusahaan aktif = default.
 */
final class CompanyQueryScope
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public static function apply(Builder $query, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        self::applyColumn($query, $query->getModel()->qualifyColumn('company_id'), $companyId);
    }

    /**
     * Varian untuk query builder / join: $column sudah berkualifikasi tabel (mis. `journal_entries.company_id`).
     */
    public static function applyColumn(EloquentBuilderContract|QueryBuilderContract $query, string $column, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
            $query->where(fn ($inner) => $inner->where($column, $companyId)->orWhereNull($column));

            return;
        }

        $query->where($column, $companyId);
    }
}
