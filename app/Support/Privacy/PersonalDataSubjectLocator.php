<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Employee;
use App\Models\Employment;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Mencari subjek permintaan data pribadi di satu perusahaan, dan satu cabang bila pengguna dibatasi (#2263).
 */
final class PersonalDataSubjectLocator
{
    /** Penempatan yang menentukan perusahaan dan cabang: yang aktif, atau yang terakhir bila sudah berhenti. */
    private const LAST_EMPLOYMENT = 'from employments e left join branches b on b.id = e.branch_id where e.employee_id = employees.id order by e.is_current desc, e.id desc limit 1';

    public function __construct(private readonly CompanyScopeResolver $companies) {}

    /**
     * Pencarian teks pada nama, email, dan telepon.
     *
     * @param  Builder<Model>  $query
     */
    public static function search(Builder $query, string $search): void
    {
        $query->whereAny(['name', 'email', 'phone'], 'like', '%' . addcslashes($search, '%_\\') . '%');
    }

    /**
     * @return Builder<Model>
     */
    public function query(string $subjectType, int $companyId, ?int $branchId = null): Builder
    {
        $model = PersonalDataMap::SUBJECTS[$subjectType];
        /** @var Builder<Model> $query */
        $query = $model::query();

        if ($model !== Employee::class) {
            CompanyQueryScope::apply($query, $companyId);

            return $query->when($branchId !== null, fn (Builder $rows) => $rows->where('branch_id', $branchId));
        }

        // EmployeeCompanyQueryScope tidak dipakai: mantan karyawan tanpa penempatan aktif di sana dianggap milik perusahaan
        // default, sehingga datanya terlihat oleh perusahaan yang salah.
        $default = $this->companies->defaultCompanyId();

        return $query
            ->whereRaw('coalesce((select coalesce(e.company_id, b.company_id, ?) ' . self::LAST_EMPLOYMENT . '), ?) = ?', [$default, $default, $companyId])
            ->when($branchId !== null, fn (Builder $rows) => $rows->whereRaw('(select e.branch_id ' . self::LAST_EMPLOYMENT . ') = ?', [$branchId]));
    }

    public function find(string $subjectType, int $subjectId, int $companyId, ?int $branchId = null): ?Model
    {
        return $this->query($subjectType, $companyId, $branchId)->whereKey($subjectId)->first();
    }

    public function branchId(string $subjectType, Model $subject): ?int
    {
        $branchId = $subjectType === PersonalDataMap::EMPLOYEE
            ? Employment::query()->where('employee_id', $subject->getKey())->orderByDesc('is_current')->orderByDesc('id')->value('branch_id')
            : $subject->getAttribute('branch_id');

        return $branchId !== null ? (int) $branchId : null;
    }
}
