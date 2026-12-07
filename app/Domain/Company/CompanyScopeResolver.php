<?php

namespace App\Domain\Company;

use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Menentukan perusahaan aktif sebuah request (T4D-PR3a, #1082). Stateless dan aman untuk Octane:
 * tanpa properti statis/singleton; hasil hanya disimpan di `$request->attributes`, yang dibuang
 * bersama request.
 *
 * Urutan resolusi: atribut request `active_company_id` -> header `X-Company-Id` / query
 * `company_id` -> perusahaan aktif milik user (employment) -> perusahaan default (`is_default`)
 * -> id terkecil. Permintaan perusahaan lain tanpa izin `view_all_companies` ditolak 403
 * (fail-closed, tidak pernah fallback diam-diam).
 */
class CompanyScopeResolver
{
    public const ATTRIBUTE = 'active_company_id';

    public const HEADER = 'X-Company-Id';

    /**
     * @return int|null null hanya bila tabel `companies` kosong dan tidak ada perusahaan yang diminta
     *
     * @throws ApiErrorException 403 bila perusahaan diminta di luar cakupan user
     */
    public function resolve(Request $request, ?User $user = null, bool $includeQuery = true): ?int
    {
        $resolved = $this->resolveUncached($request, $user, $includeQuery);

        // Satu sumber kebenaran per request: Action tanpa Request (activeOrDefaultCompanyId) membaca
        // atribut yang sama dengan controller, sehingga `?company_id=` tidak memecah konteks (split-brain).
        if ($resolved !== null) {
            $request->attributes->set(self::ATTRIBUTE, $resolved);
        }

        return $resolved;
    }

    public function userCanViewAllCompanies(?User $user): bool
    {
        return $user?->employee?->hasPermission('view_all_companies') ?? false;
    }

    public function userCompanyId(?User $user): ?int
    {
        $employment = $user?->employee?->currentEmployment;
        // Baris employment lama bisa belum punya company_id: turunkan dari cabangnya.
        $companyId = $employment?->getAttribute('company_id') ?? $employment?->branch?->company_id;

        return $companyId !== null ? (int) $companyId : null;
    }

    /**
     * Perusahaan default; id terkecil bila tidak ada yang ditandai default. Null bila tabel kosong.
     */
    public function defaultCompanyId(): ?int
    {
        $id = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Perusahaan aktif request berjalan bila sudah di-resolve middleware, selain itu perusahaan default.
     * Untuk Action/seeder yang tidak menerima Request.
     */
    public function activeOrDefaultCompanyId(): ?int
    {
        $attribute = app()->bound('request') ? app('request')->attributes->get(self::ATTRIBUTE) : null;

        return is_int($attribute) ? $attribute : $this->defaultCompanyId();
    }

    private function resolveUncached(Request $request, ?User $user, bool $includeQuery): ?int
    {
        $requested = $this->requestedCompanyId($request, $includeQuery);

        if ($requested === null) {
            $resolved = $request->attributes->get(self::ATTRIBUTE);
            if (is_int($resolved)) {
                return $resolved;
            }
        }

        $user ??= $request->user('sanctum');
        $own = $this->userCompanyId($user) ?? $this->defaultCompanyId();

        if ($requested === null) {
            return $own;
        }

        if ($requested === 0 || ! Company::query()->whereKey($requested)->where('is_active', true)->exists()) {
            throw $this->forbidden();
        }

        if ($requested === $own || $this->userCanViewAllCompanies($user)) {
            return $requested;
        }

        throw $this->forbidden();
    }

    private function requestedCompanyId(Request $request, bool $includeQuery): ?int
    {
        $raw = $request->headers->get(self::HEADER);

        if ($raw === null || $raw === '') {
            $raw = $includeQuery ? $request->query('company_id') : null;
        }

        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_string($raw) || ! preg_match('/^[1-9]\d{0,17}\z/', $raw)) {
            return 0;
        }

        return (int) $raw;
    }

    private function forbidden(): ApiErrorException
    {
        return ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }
}
