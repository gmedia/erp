<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\CompanyFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Entitas perusahaan (badan hukum). Sejak T4D-PR1 (#1069) mendukung hierarki induk-anak,
 * metode konsolidasi, dan mata uang fungsional. Route key publik: `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property string|null $code
 * @property string $name
 * @property string|null $legal_name
 * @property string|null $tax_id
 * @property bool $is_pkp
 * @property int|null $base_currency_id
 * @property int|null $parent_company_id
 * @property string $ownership_percentage
 * @property string $consolidation_method
 * @property Carbon|null $acquisition_date
 * @property string|null $acquisition_exchange_rate
 * @property string|null $logo_path
 * @property string|null $address
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $website
 * @property string|null $pdf_signer_name
 * @property string|null $pdf_signer_title
 * @property string|null $pdf_signature_path
 * @property bool $is_default
 * @property bool $is_active
 * @property bool $portal_enabled
 * @property string $budget_control_mode
 * @property bool|null $sales_backorder_enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $parentCompany
 * @property-read Currency|null $baseCurrency
 * @property-read Collection<int, Company> $subsidiaries
 * @property-read Collection<int, Branch> $branches
 * @property-read Collection<int, Employment> $employments
 *
 * @method static \Database\Factories\CompanyFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Company newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Company newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Company query()
 *
 * @mixin \Eloquent
 */
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const CONSOLIDATION_FULL = 'full';

    public const CONSOLIDATION_EQUITY = 'equity';

    public const CONSOLIDATION_NONE = 'none';

    /**
     * @var list<string>
     */
    public const CONSOLIDATION_METHODS = [
        self::CONSOLIDATION_FULL,
        self::CONSOLIDATION_EQUITY,
        self::CONSOLIDATION_NONE,
    ];

    public const BUDGET_CONTROL_OFF = 'off';

    public const BUDGET_CONTROL_WARN = 'warn';

    public const BUDGET_CONTROL_BLOCK = 'block';

    /**
     * @var list<string>
     */
    public const BUDGET_CONTROL_MODES = [
        self::BUDGET_CONTROL_OFF,
        self::BUDGET_CONTROL_WARN,
        self::BUDGET_CONTROL_BLOCK,
    ];

    /**
     * Default selaras kolom DB agar respons 201 langsung memuat nilai tepat.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
        'is_default' => false,
        'is_pkp' => false,
        'portal_enabled' => false,
        'budget_control_mode' => self::BUDGET_CONTROL_OFF,
        'ownership_percentage' => '100.00',
        'consolidation_method' => self::CONSOLIDATION_FULL,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'code',
        'name',
        'legal_name',
        'tax_id',
        'is_pkp',
        'base_currency_id',
        'parent_company_id',
        'ownership_percentage',
        'consolidation_method',
        'acquisition_date',
        'acquisition_exchange_rate',
        'logo_path',
        'address',
        'phone',
        'email',
        'website',
        'pdf_signer_name',
        'pdf_signer_title',
        'pdf_signature_path',
        'is_default',
        'is_active',
        'portal_enabled',
        'budget_control_mode',
        'sales_backorder_enabled',
    ];

    /**
     * Desimal tetap string (BCMath murni, tanpa cast float).
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_pkp' => 'boolean',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
        'portal_enabled' => 'boolean',
        'sales_backorder_enabled' => 'boolean',
        'base_currency_id' => 'integer',
        'parent_company_id' => 'integer',
        'ownership_percentage' => 'decimal:2',
        'acquisition_exchange_rate' => 'decimal:6',
        'acquisition_date' => 'date',
    ];

    /**
     * Telusuri rantai induk dari $startId ke atas; true bila menemui $targetId (siklus).
     * Set `visited` mencegah loop tak berujung bila data lama sudah melingkar. Untuk keamanan
     * terhadap perubahan induk bersamaan, pemanggil memegang row lock sebelum memanggil ini.
     */
    public static function parentChainReaches(int $startId, int $targetId): bool
    {
        $visited = [];
        $cursor = $startId;

        while ($cursor !== null) {
            if ($cursor === $targetId) {
                return true;
            }

            if (isset($visited[$cursor])) {
                return false;
            }

            $visited[$cursor] = true;
            $parent = static::query()->whereKey($cursor)->value('parent_company_id');
            $cursor = $parent === null ? null : (int) $parent;
        }

        return false;
    }

    public function parentCompany(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_company_id');
    }

    public function subsidiaries(): HasMany
    {
        return $this->hasMany(self::class, 'parent_company_id');
    }

    public function baseCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'base_currency_id');
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    public function employments(): HasMany
    {
        return $this->hasMany(Employment::class);
    }
}
