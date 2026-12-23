<?php

namespace App\Support\Company;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\Branch\BranchResolverRegistry;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\AssetDepreciationRun;
use App\Models\BankReconciliation;
use App\Models\BomVersion;
use App\Models\Company;
use App\Models\EmployeeHrProfile;
use App\Models\IntercompanyTransaction;
use App\Models\PeriodClosing;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\RecurringJournal;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Batas perusahaan untuk baris yang merujuk dokumen polimorfik (jejak persetujuan, permintaan persetujuan, status
 * pipeline, log audit). Baris mengikuti perusahaan dokumennya, bukan pelakunya: approver bisa berasal dari perusahaan
 * lain dalam grup. Dokumen yang sudah tidak ada dan tipe tanpa perusahaan mengikuti perusahaan pelakunya.
 */
final class DocumentCompanyQueryScope
{
    /**
     * Baris anak tanpa `company_id`; perusahaannya mengikuti relasi induk ini. Model yang memakai
     * DerivesCompanyFromRelation tidak perlu didaftarkan.
     *
     * @var array<class-string<Model>, string>
     */
    private const PARENT_RELATIONS = [
        BomVersion::class => 'header',
        ProjectMember::class => 'project',
        ProjectMilestone::class => 'project',
        ProjectTask::class => 'project',
    ];

    /**
     * `$companyId` null = tanpa batasan.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  string  $documentRelation  relasi morphTo ke dokumen, mis. `approvable`
     * @param  string|Closure  $actor  kolom id user pelaku (kosong = perusahaan default), atau penyaring
     *                                 `(Builder $query, int $companyId)` bila pelakunya tidak selalu user
     * @param  list<class-string<Model>>|null  $types  tipe yang punya perusahaan; null = dokumen persetujuan dan pipeline
     */
    public static function apply(Builder $query, ?int $companyId, string $documentRelation, string|Closure $actor, ?array $types = null): void
    {
        // Hanya ada satu perusahaan: semua baris pasti miliknya. Filter ini memeriksa setiap baris, mahal di log besar.
        if ($companyId === null || Company::query()->whereKeyNot($companyId)->doesntExist()) {
            return;
        }

        $types ??= self::typesWithCompany();
        $typeColumn = $query->qualifyColumn($documentRelation . '_type');

        $query->where(function (Builder $scope) use ($companyId, $documentRelation, $types, $typeColumn, $actor): void {
            $scope->whereHasMorph(
                $documentRelation,
                $types,
                fn (Builder $document, string $type) => self::limitDocument($document, $type, $companyId),
            );

            $scope->orWhere(function (Builder $fallback) use ($companyId, $documentRelation, $types, $typeColumn, $actor): void {
                // Pelaku diperiksa lebih dulu karena jauh lebih murah daripada mencari dokumennya di semua tipe.
                $fallback->where(function (Builder $actorScope) use ($companyId, $actor): void {
                    if ($actor instanceof Closure) {
                        $actor($actorScope, $companyId);

                        return;
                    }

                    $actorColumn = $actorScope->qualifyColumn($actor);
                    $actorScope->whereIn($actorColumn, UserCompanyQueryScope::userIds($companyId));

                    if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
                        $actorScope->orWhereNull($actorColumn);
                    }
                });

                $fallback->where(fn (Builder $missing) => $missing
                    // NULL tidak lolos NOT IN: tanpa ini, baris tanpa dokumen hilang dari semua perusahaan.
                    ->whereNull($typeColumn)
                    ->orWhereNotIn($typeColumn, $types)
                    ->orWhereDoesntHaveMorph($documentRelation, $types, fn (Builder $document) => $document->withoutGlobalScopes()));
            });
        });
    }

    /**
     * Semua tipe yang punya cabang juga punya perusahaan. Tipe tanpa cabang yang tetap punya perusahaan didaftarkan di
     * sini.
     *
     * @return list<class-string<Model>>
     */
    private static function typesWithCompany(): array
    {
        return [
            ...app(BranchResolverRegistry::class)->branchBearingTypes(),
            AssetDepreciationRun::class,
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
        } elseif ($type === User::class) {
            $document->whereIn('users.id', UserCompanyQueryScope::userIds($companyId));
        } elseif ($type === EmployeeHrProfile::class) {
            // Kolom `company_id` profil hanya mencatat perusahaan saat profil dibuat; karyawannya bisa sudah pindah.
            $document->whereHas('employee', fn (Builder $employee) => EmployeeCompanyQueryScope::apply($employee, $companyId));
        } elseif (isset(self::PARENT_RELATIONS[$type])) {
            $document->whereHas(self::PARENT_RELATIONS[$type], fn (Builder $parent) => CompanyQueryScope::apply($parent, $companyId));
        } elseif ($document->hasNamedScope('forCompany')) {
            $document->scopes(['forCompany' => [$companyId]]);
        } else {
            CompanyQueryScope::apply($document, $companyId);
        }
    }
}
