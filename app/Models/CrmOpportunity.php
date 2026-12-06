<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Traits\HasPipeline;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Peluang penjualan CRM (T2C-PR1, #994). State dikelola lewat pipeline
 * `crm_opportunity_lifecycle` (HasPipeline); kolom `stage` adalah cache tampilan.
 *
 * @property int $id
 * @property string $ulid
 * @property string $opportunity_number
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $crm_lead_id
 * @property int|null $customer_id
 * @property int|null $owner_id
 * @property string $title
 * @property string $stage
 * @property int $probability
 * @property string $expected_amount
 * @property string $currency
 * @property Carbon|null $expected_close_date
 * @property Carbon|null $closed_at
 * @property string|null $lost_reason
 * @property string $status
 * @property int|null $sales_quotation_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read CrmLead|null $lead
 * @property-read Customer|null $customer
 * @property-read User|null $owner
 * @property-read User|null $creator
 * @property-read SalesQuotation|null $salesQuotation
 * @property-read Collection<int, SalesQuotation> $salesQuotations
 * @property-read Collection<int, CrmActivity> $activities
 *
 * @method static \Database\Factories\CrmOpportunityFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CrmOpportunity extends Model
{
    use HasFactory, HasPipeline, HasPublicUlid;

    public const PIPELINE_CODE = 'crm_opportunity_lifecycle';

    public const STAGE_QUALIFICATION = 'qualification';

    public const STAGE_NEEDS_ANALYSIS = 'needs_analysis';

    public const STAGE_PROPOSAL = 'proposal';

    public const STAGE_NEGOTIATION = 'negotiation';

    public const STAGE_WON = 'won';

    public const STAGE_LOST = 'lost';

    /**
     * @var list<string>
     */
    public const STAGES = [
        self::STAGE_QUALIFICATION,
        self::STAGE_NEEDS_ANALYSIS,
        self::STAGE_PROPOSAL,
        self::STAGE_NEGOTIATION,
        self::STAGE_WON,
        self::STAGE_LOST,
    ];

    public const STATUS_OPEN = 'open';

    public const STATUS_WON = 'won';

    public const STATUS_LOST = 'lost';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_WON,
        self::STATUS_LOST,
    ];

    /**
     * Peta transisi tahap yang sah (sama dengan CrmPipelineSeeder). Tahap final tidak punya transisi.
     *
     * @var array<string, list<string>>
     */
    public const TRANSITIONS = [
        self::STAGE_QUALIFICATION => [self::STAGE_NEEDS_ANALYSIS, self::STAGE_LOST],
        self::STAGE_NEEDS_ANALYSIS => [self::STAGE_PROPOSAL, self::STAGE_LOST],
        self::STAGE_PROPOSAL => [self::STAGE_NEGOTIATION, self::STAGE_LOST],
        self::STAGE_NEGOTIATION => [self::STAGE_WON, self::STAGE_LOST],
    ];

    /**
     * Probabilitas default per tahap (dipakai saat tahap berubah tanpa nilai eksplisit).
     *
     * @var array<string, int>
     */
    public const STAGE_PROBABILITIES = [
        self::STAGE_QUALIFICATION => 10,
        self::STAGE_NEEDS_ANALYSIS => 25,
        self::STAGE_PROPOSAL => 50,
        self::STAGE_NEGOTIATION => 75,
        self::STAGE_WON => 100,
        self::STAGE_LOST => 0,
    ];

    /**
     * Relasi yang dimuat sebelum resource dikembalikan (cegah N+1).
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = [
        'branch:id,name',
        'company:id,name',
        'lead:id,ulid,lead_number,company_name',
        'customer:id,name',
        'owner:id,name',
        'creator:id,name',
        'salesQuotation:id,ulid,quotation_number,status',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'opportunity_number',
        'branch_id',
        'company_id',
        'crm_lead_id',
        'customer_id',
        'owner_id',
        'title',
        'stage',
        'probability',
        'expected_amount',
        'currency',
        'expected_close_date',
        'closed_at',
        'lost_reason',
        'status',
        'sales_quotation_id',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'crm_lead_id' => 'integer',
        'customer_id' => 'integer',
        'owner_id' => 'integer',
        'probability' => 'integer',
        'expected_amount' => 'decimal:2',
        'expected_close_date' => 'date',
        'closed_at' => 'datetime',
        'sales_quotation_id' => 'integer',
        'created_by' => 'integer',
    ];

    /**
     * @return BelongsTo<CrmLead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(CrmLead::class, 'crm_lead_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Penawaran yang dipilih sebagai representasi utama peluang (kolom sales_quotation_id).
     *
     * @return BelongsTo<SalesQuotation, $this>
     */
    public function salesQuotation(): BelongsTo
    {
        return $this->belongsTo(SalesQuotation::class, 'sales_quotation_id');
    }

    /**
     * Seluruh penawaran yang menautkan peluang ini (kolom sales_quotations.crm_opportunity_id).
     *
     * @return HasMany<SalesQuotation, $this>
     */
    public function salesQuotations(): HasMany
    {
        return $this->hasMany(SalesQuotation::class, 'crm_opportunity_id');
    }

    /**
     * @return MorphMany<CrmActivity, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(CrmActivity::class, 'subject');
    }
}
