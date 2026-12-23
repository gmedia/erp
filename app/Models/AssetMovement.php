<?php

namespace App\Models;

use App\Contracts\HasOwningCompany;
use App\Models\Concerns\DerivesCompanyFromRelation;
use App\Models\Concerns\HasAssetAndCreatorRelations;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\AssetMovementFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $ulid
 * @property int $asset_id
 * @property string $movement_type
 * @property Carbon $moved_at
 * @property int|null $from_branch_id
 * @property int|null $to_branch_id
 * @property int|null $from_location_id
 * @property int|null $to_location_id
 * @property int|null $from_department_id
 * @property int|null $to_department_id
 * @property int|null $from_employee_id
 * @property int|null $to_employee_id
 * @property string|null $reference
 * @property string|null $notes
 * @property string|null $document_path
 * @property string|null $document_name
 * @property string|null $status_before_disposal
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Asset $asset
 * @property-read User|null $createdBy
 * @property-read Branch|null $fromBranch
 * @property-read Department|null $fromDepartment
 * @property-read Employee|null $fromEmployee
 * @property-read AssetLocation|null $fromLocation
 * @property-read Branch|null $toBranch
 * @property-read Department|null $toDepartment
 * @property-read Employee|null $toEmployee
 * @property-read AssetLocation|null $toLocation
 *
 * @method static \Database\Factories\AssetMovementFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement forCompany(?int $companyId)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement involvingBranch(?int $branchId)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereAssetId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereCreatedBy($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereFromBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereFromDepartmentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereFromEmployeeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereFromLocationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereMovedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereMovementType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereReference($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereToBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereToDepartmentId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereToEmployeeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereToLocationId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AssetMovement whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class AssetMovement extends Model implements HasOwningCompany
{
    /** @use HasFactory<AssetMovementFactory> */
    use DerivesCompanyFromRelation, HasAssetAndCreatorRelations, HasFactory, HasPublicUlid;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'asset_id',
        'movement_type',
        'moved_at',
        'from_branch_id',
        'to_branch_id',
        'from_location_id',
        'to_location_id',
        'from_department_id',
        'to_department_id',
        'from_employee_id',
        'to_employee_id',
        'reference',
        'notes',
        'document_path',
        'document_name',
        'status_before_disposal',
        'sale_amount',
        'sale_account_id',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'moved_at' => 'datetime',
        'sale_amount' => 'decimal:2',
        'sale_account_id' => 'integer',
        'asset_id' => 'integer',
        'from_branch_id' => 'integer',
        'to_branch_id' => 'integer',
        'from_location_id' => 'integer',
        'to_location_id' => 'integer',
        'from_department_id' => 'integer',
        'to_department_id' => 'integer',
        'from_employee_id' => 'integer',
        'to_employee_id' => 'integer',
        'created_by' => 'integer',
    ];

    public function fromBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'from_branch_id');
    }

    public function toBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'to_branch_id');
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(AssetLocation::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(AssetLocation::class, 'to_location_id');
    }

    public function fromDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'from_department_id');
    }

    public function toDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'to_department_id');
    }

    public function fromEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'from_employee_id');
    }

    public function toEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'to_employee_id');
    }

    /**
     * Mutasi antar cabang milik cabang asal dan cabang tujuan. `$branchId` null = tanpa batasan.
     *
     * @param  Builder<static>  $query
     */
    public function scopeInvolvingBranch(Builder $query, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        $query->where(fn (Builder $sides) => $sides
            ->where('from_branch_id', $branchId)
            ->orWhere('to_branch_id', $branchId));
    }

    protected function companyOwnerRelation(): string
    {
        return 'asset';
    }
}
