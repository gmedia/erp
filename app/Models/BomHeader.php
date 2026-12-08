<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Header BOM multi-level berversi (T4B-PR2, #1080). Satu header = satu produk jadi; komponen ada di versi.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int $finished_product_id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property bool $is_active
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Product $finishedProduct
 * @property-read Branch|null $branch
 * @property-read Collection<int, BomVersion> $versions
 * @property-read BomVersion|null $activeVersion
 *
 * @mixin \Eloquent
 */
class BomHeader extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    /** @var list<string> */
    public const RESOURCE_RELATIONS = ['finishedProduct.unit', 'branch', 'versions.lines.rawMaterial', 'versions.lines.unit'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'finished_product_id',
        'code',
        'name',
        'description',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /**
     * Perusahaan untuk sebuah cabang; tanpa cabang memakai perusahaan pertama (instalasi satu perusahaan).
     */
    public static function resolveCompanyId(?int $branchId): ?int
    {
        $fromBranch = $branchId !== null ? Branch::query()->whereKey($branchId)->value('company_id') : null;

        if ($fromBranch !== null) {
            return (int) $fromBranch;
        }

        $default = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        return $default !== null ? (int) $default : null;
    }

    public function finishedProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'finished_product_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(BomVersion::class)->orderBy('version_number');
    }

    public function activeVersion(): HasOne
    {
        return $this->hasOne(BomVersion::class)->where('status', BomVersion::STATUS_ACTIVE);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
