<?php

namespace App\Domain\Company;

use App\Exceptions\ApiErrorException;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
     * Cache perusahaan default per request HTTP (bukan per proses): dibuang bersama request sehingga
     * aman untuk Octane dan tidak basi di worker antrean (yang tidak pernah men-resolve konteks HTTP).
     */
    public const DEFAULT_ATTRIBUTE = 'default_company_id';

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
        $request = app()->bound('request') ? app('request') : null;
        // Hanya request HTTP yang sudah di-resolve konteks perusahaannya yang boleh memakai cache.
        $cacheable = $request !== null && $request->attributes->has(self::ATTRIBUTE);

        if ($cacheable && $request->attributes->has(self::DEFAULT_ATTRIBUTE)) {
            $cached = $request->attributes->get(self::DEFAULT_ATTRIBUTE);

            return is_int($cached) ? $cached : null;
        }

        $id = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');
        $id = $id !== null ? (int) $id : null;

        if ($cacheable) {
            $request->attributes->set(self::DEFAULT_ATTRIBUTE, $id);
        }

        return $id;
    }

    /**
     * Perusahaan aktif request berjalan; null bila belum di-resolve middleware (mis. command, job, atau sebelum login).
     */
    public function activeCompanyId(): ?int
    {
        $attribute = app()->bound('request') ? app('request')->attributes->get(self::ATTRIBUTE) : null;

        return is_int($attribute) ? $attribute : null;
    }

    /**
     * Perusahaan aktif request berjalan bila sudah di-resolve middleware, selain itu perusahaan default.
     * Untuk Action/seeder yang tidak menerima Request.
     */
    public function activeOrDefaultCompanyId(): ?int
    {
        return $this->activeCompanyId() ?? $this->defaultCompanyId();
    }

    /**
     * Baris legacy tanpa `company_id` dianggap milik perusahaan default, selaras CompanyQueryScope.
     */
    public function normalizeCompanyId(?int $companyId): ?int
    {
        return $companyId ?? $this->defaultCompanyId();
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
        $own = $this->resolveOwnCompanyId($user, $request);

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

    private function resolveOwnCompanyId(?User $user, Request $request): ?int
    {
        if ($user === null) {
            return $this->defaultCompanyId();
        }

        $employee = $user->employee;

        if ($employee === null) {
            return $this->defaultCompanyId();
        }

        if ($employee->relationLoaded('currentEmployment')) {
            $employment = $employee->currentEmployment;

            if ($employment === null) {
                return $this->defaultCompanyId();
            }

            $companyId = $employment->getAttribute('company_id');

            if ($companyId !== null) {
                return (int) $companyId;
            }

            if ($employment->relationLoaded('branch')) {
                $branchCompanyId = $employment->branch?->company_id;

                if ($branchCompanyId !== null) {
                    return (int) $branchCompanyId;
                }
            }
        }

        /** @var object{company_id: int|string|null, default_company_id: int|string|null}|null $row */
        $row = DB::selectOne(
            'SELECT COALESCE(
                (SELECT COALESCE(e.company_id, b.company_id)
                   FROM employments e
                   LEFT JOIN branches b ON b.id = e.branch_id
                  WHERE e.employee_id = ? AND e.is_current = 1
                  ORDER BY e.id ASC
                  LIMIT 1),
                (SELECT id FROM companies ORDER BY is_default DESC, id ASC LIMIT 1)
            ) AS company_id,
            (SELECT id FROM companies ORDER BY is_default DESC, id ASC LIMIT 1) AS default_company_id',
            [$employee->id],
        );
        $id = $row !== null ? $row->company_id : null;

        // Perusahaan default ikut terbaca di query yang sama: filter legacy (company_id NULL) tidak
        // perlu query `companies` tambahan (anggaran query laporan neraca).
        $defaultId = $row !== null ? $row->default_company_id : null;
        $request->attributes->set(self::DEFAULT_ATTRIBUTE, $defaultId !== null ? (int) $defaultId : null);

        return $id !== null ? (int) $id : null;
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
