<?php

namespace App\Models;

use App\Contracts\HasOwningCompany;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\PermissionPresetFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * Paket izin siap pakai (#2039). Hanya cetakan: izin yang berlaku tetap `employee_permission`.
 *
 * Paket bawaan (`is_system`) tampil di semua perusahaan dan hanya bisa dibaca. Paket lain milik satu perusahaan.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property bool $is_system
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Collection<int, Permission> $permissions
 *
 * @method static \Database\Factories\PermissionPresetFactory factory($count = null, $state = [])
 * @method static Builder<static>|PermissionPreset query()
 * @method static Builder<static>|PermissionPreset visibleToCompany(int $companyId)
 *
 * @mixin \Eloquent
 */
class PermissionPreset extends Model implements HasOwningCompany
{
    /** @use HasFactory<PermissionPresetFactory> */
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'code',
        'name',
        'description',
        'is_system',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_system' => 'boolean',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsToMany<Permission, $this>
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'permission_preset_permission');
    }

    /**
     * Null = paket bawaan, boleh dibuka semua perusahaan. Paket yang perusahaannya sudah dihapus menjadi 0, jadi tidak
     * cocok dengan perusahaan mana pun dan tidak berubah menjadi paket bersama.
     */
    public function owningCompanyId(): ?int
    {
        return $this->is_system ? null : (int) $this->company_id;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeVisibleToCompany(Builder $query, int $companyId): void
    {
        $query->where(fn (Builder $visible) => $visible
            ->where($this->qualifyColumn('is_system'), true)
            ->orWhere($this->qualifyColumn('company_id'), $companyId));
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
