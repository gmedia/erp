<?php

namespace App\Models\Concerns;

use App\Contracts\HasOwningCompany;
use App\Domain\Company\CompanyScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Implementasi {@see HasOwningCompany} untuk model yang perusahaannya mengikuti satu relasi ber-`company_id`.
 * Pemilik yang sudah dihapus (soft delete) tetap dihitung agar riwayatnya terlihat; tanpa pemilik = perusahaan default.
 */
trait DerivesCompanyFromRelation
{
    /**
     * Batasi daftar atau ekspor ke satu perusahaan. `$companyId` null = tanpa batasan.
     *
     * @param  Builder<static>  $query
     */
    public function scopeForCompany(Builder $query, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $relation = $this->companyOwnerRelation();
        $isDefaultCompany = $companyId === app(CompanyScopeResolver::class)->defaultCompanyId();

        $query->where(function ($scope) use ($relation, $companyId, $isDefaultCompany): void {
            $scope->whereHas($relation, function ($owner) use ($companyId): void {
                $owner->withoutGlobalScopes();
                CompanyQueryScope::apply($owner, $companyId);
            });

            if ($isDefaultCompany) {
                $scope->orWhereDoesntHave($relation, fn ($owner) => $owner->withoutGlobalScopes());
            }
        });
    }

    public function owningCompanyId(): ?int
    {
        $companyId = $this->{$this->companyOwnerRelation()}()->withoutGlobalScopes()->first()?->getAttribute('company_id');

        return app(CompanyScopeResolver::class)->normalizeCompanyId($companyId !== null ? (int) $companyId : null);
    }

    /**
     * Nama relasi pemilik yang punya `company_id`, mis. `asset`, `branch`, atau `warehouse`.
     */
    abstract protected function companyOwnerRelation(): string;
}
