<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Prospek CRM (T2C-PR1, #994). Kolom publik `ulid` dipakai sebagai route key.
 *
 * @property int $id
 * @property string $ulid
 * @property string $lead_number
 * @property int $branch_id
 * @property int|null $company_id
 * @property int|null $owner_id
 * @property string $source
 * @property string $company_name
 * @property string $contact_name
 * @property string|null $email
 * @property string|null $phone
 * @property string|null $address
 * @property string $estimated_value
 * @property string $currency
 * @property string $status
 * @property int|null $converted_customer_id
 * @property int|null $converted_opportunity_id
 * @property Carbon|null $converted_at
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read User|null $owner
 * @property-read User|null $creator
 * @property-read Customer|null $convertedCustomer
 * @property-read CrmOpportunity|null $convertedOpportunity
 * @property-read Collection<int, CrmActivity> $activities
 *
 * @method static \Database\Factories\CrmLeadFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CrmLead extends Model
{
    use HasFactory, HasPublicUlid;

    public const SOURCE_REFERRAL = 'referral';

    public const SOURCE_WEBSITE = 'website';

    public const SOURCE_EXHIBITION = 'exhibition';

    public const SOURCE_COLD_CALL = 'cold_call';

    public const SOURCE_WHATSAPP = 'whatsapp';

    public const SOURCE_EMAIL = 'email';

    public const SOURCE_OMNICHANNEL = 'omnichannel';

    public const SOURCE_OTHER = 'other';

    /**
     * @var list<string>
     */
    public const SOURCES = [
        self::SOURCE_REFERRAL,
        self::SOURCE_WEBSITE,
        self::SOURCE_EXHIBITION,
        self::SOURCE_COLD_CALL,
        self::SOURCE_WHATSAPP,
        self::SOURCE_EMAIL,
        self::SOURCE_OMNICHANNEL,
        self::SOURCE_OTHER,
    ];

    public const STATUS_NEW = 'new';

    public const STATUS_CONTACTED = 'contacted';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_DISQUALIFIED = 'disqualified';

    public const STATUS_CONVERTED = 'converted';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_NEW,
        self::STATUS_CONTACTED,
        self::STATUS_QUALIFIED,
        self::STATUS_DISQUALIFIED,
        self::STATUS_CONVERTED,
    ];

    /**
     * Relasi yang dimuat sebelum resource dikembalikan (cegah N+1).
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = ['branch:id,name', 'company:id,name', 'owner:id,name', 'creator:id,name', 'convertedCustomer:id,name', 'convertedOpportunity:id,opportunity_number,ulid'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'lead_number',
        'branch_id',
        'company_id',
        'owner_id',
        'source',
        'company_name',
        'contact_name',
        'email',
        'phone',
        'address',
        'estimated_value',
        'currency',
        'status',
        'converted_customer_id',
        'converted_opportunity_id',
        'converted_at',
        'notes',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'owner_id' => 'integer',
        'estimated_value' => 'decimal:2',
        'converted_customer_id' => 'integer',
        'converted_opportunity_id' => 'integer',
        'converted_at' => 'datetime',
        'created_by' => 'integer',
    ];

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
     * @return BelongsTo<Customer, $this>
     */
    public function convertedCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'converted_customer_id');
    }

    /**
     * @return BelongsTo<CrmOpportunity, $this>
     */
    public function convertedOpportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'converted_opportunity_id');
    }

    /**
     * @return MorphMany<CrmActivity, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(CrmActivity::class, 'subject');
    }
}
