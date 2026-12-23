<?php

namespace App\Models;

use App\Contracts\HasOwningCompany;
use App\Domain\Company\CompanyScopeResolver;
use App\Models\Concerns\HasPublicUlid;
use App\Support\Company\EmployeeCompanyQueryScope;
use Carbon\Carbon;
use Database\Factories\VehicleDriverFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $ulid
 * @property int $employee_id
 * @property string|null $license_number
 * @property string|null $license_type
 * @property Carbon|null $license_expiry
 * @property bool $is_active
 * @property-read Employee $employee
 *
 * @method static \Database\Factories\VehicleDriverFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|VehicleDriver forCompany(?int $companyId)
 *
 * @mixin \Eloquent
 */
class VehicleDriver extends Model implements HasOwningCompany
{
    /** @use HasFactory<VehicleDriverFactory> */
    use HasFactory;
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'license_number',
        'license_type',
        'license_expiry',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'license_expiry' => 'date',
        'is_active' => 'boolean',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function loans(): HasMany
    {
        return $this->hasMany(VehicleLoan::class, 'driver_id');
    }

    /**
     * Batasi daftar ke pengemudi yang karyawannya bekerja di satu perusahaan. `$companyId` null = tanpa batasan.
     *
     * @param  Builder<static>  $query
     */
    public function scopeForCompany(Builder $query, ?int $companyId): void
    {
        $query->whereHas('employee', fn (Builder $employee) => EmployeeCompanyQueryScope::apply($employee, $companyId));
    }

    /**
     * Perusahaan penempatan aktif karyawannya, lalu cabang penempatan itu, lalu perusahaan default (selaras
     * EmployeeCompanyQueryScope). Relasi `employee` tidak dimuat ke model supaya respons update tidak memakai karyawan lama.
     */
    public function owningCompanyId(): ?int
    {
        $employment = Employment::query()
            ->with('branch:id,company_id')
            ->where('employee_id', $this->employee_id)
            ->where('is_current', true)
            ->orderBy('id')
            ->first();
        $companyId = $employment?->getAttribute('company_id') ?? $employment?->branch?->company_id;

        return app(CompanyScopeResolver::class)->normalizeCompanyId($companyId !== null ? (int) $companyId : null);
    }
}
