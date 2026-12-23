<?php

namespace App\Support\Company;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Branch\BranchResolverRegistry;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\BankReconciliation;
use App\Models\IntercompanyTransaction;
use App\Models\PeriodClosing;
use App\Models\RecurringJournal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Batas perusahaan untuk baris yang merujuk dokumen polimorfik (jejak persetujuan, permintaan persetujuan, status
 * pipeline). Baris mengikuti perusahaan dokumennya, bukan pelakunya: approver bisa berasal dari perusahaan lain dalam
 * grup. Dokumen yang sudah tidak ada dan tipe tanpa perusahaan mengikuti perusahaan pelakunya.
 */
final class DocumentCompanyQueryScope
{
    /**
     * `$companyId` null = tanpa batasan.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  string  $documentRelation  relasi morphTo ke dokumen, mis. `approvable`
     * @param  string  $actorColumn  kolom id user pelaku; kosong = perusahaan default
     */
    public static function apply(Builder $query, ?int $companyId, string $documentRelation, string $actorColumn): void
    {
        if ($companyId === null) {
            return;
        }

        $types = self::typesWithCompany();
        $typeColumn = $query->qualifyColumn($documentRelation . '_type');
        $actorColumn = $query->qualifyColumn($actorColumn);

        $query->where(function (Builder $scope) use ($companyId, $documentRelation, $types, $typeColumn, $actorColumn): void {
            $scope->whereHasMorph(
                $documentRelation,
                $types,
                fn (Builder $document, string $type) => self::limitDocument($document, $type, $companyId),
            );

            $scope->orWhere(function (Builder $fallback) use ($companyId, $documentRelation, $types, $typeColumn, $actorColumn): void {
                $fallback->where(fn (Builder $missing) => $missing
                    ->whereNotIn($typeColumn, $types)
                    ->orWhereDoesntHaveMorph($documentRelation, $types, fn (Builder $document) => $document->withoutGlobalScopes()));

                $fallback->where(function (Builder $actor) use ($companyId, $actorColumn): void {
                    $actor->whereIn($actorColumn, UserCompanyQueryScope::userIds($companyId));

                    if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
                        $actor->orWhereNull($actorColumn);
                    }
                });
            });
        });
    }

    /**
     * Semua tipe yang punya cabang juga punya perusahaan. Tipe tanpa cabang yang tetap punya perusahaan didaftarkan di
     * sini; AssetDepreciationRun tidak, karena satu run mencakup aset semua perusahaan.
     *
     * @return list<class-string<Model>>
     */
    private static function typesWithCompany(): array
    {
        return [
            ...app(BranchResolverRegistry::class)->branchBearingTypes(),
            BankReconciliation::class,
            PeriodClosing::class,
            RecurringJournal::class,
        ];
    }

    /**
     * Aturan perusahaannya sama dengan halaman dokumen itu sendiri.
     *
     * @param  Builder<Model>  $document
     */
    private static function limitDocument(Builder $document, string $type, int $companyId): void
    {
        // Dokumen di tempat sampah masih ada, jadi tetap milik perusahaannya.
        $document->withoutGlobalScopes();

        if ($type === BankReconciliation::class) {
            $reconciliations = BankReconciliation::query()->select('id');
            app(ReconciliationCompanyResolver::class)->limitQuery($reconciliations, $companyId);
            $document->whereIn('bank_reconciliations.id', $reconciliations);
        } elseif ($type === IntercompanyTransaction::class) {
            $document->scopes(['involvingCompany' => [$companyId]]);
        } else {
            CompanyQueryScope::apply($document, $companyId);
        }
    }
}
