<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;

/**
 * Kunjungan Field Sales (T6C-FS-PR1, #1456): check-in/check-out dengan koordinat GPS,
 * foto kunjungan, persetujuan (consent), dan batas retensi data pribadi (UU PDP).
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int $branch_id
 * @property int $sales_user_id
 * @property int|null $customer_id
 * @property int|null $crm_lead_id
 * @property Carbon $check_in_at
 * @property string $check_in_lat
 * @property string $check_in_lng
 * @property string|null $check_in_accuracy_m
 * @property Carbon|null $check_out_at
 * @property string|null $check_out_lat
 * @property string|null $check_out_lng
 * @property string $status
 * @property string|null $purpose
 * @property string|null $notes
 * @property Carbon|null $consent_given_at
 * @property Carbon|null $retention_until
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch $branch
 * @property-read User $salesUser
 * @property-read Customer|null $customer
 * @property-read CrmLead|null $crmLead
 * @property-read Collection<int, FieldSalesVisitPhoto> $photos
 * @property-read Collection<int, CrmActivity> $activities
 *
 * @method static \Database\Factories\FieldSalesVisitFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class FieldSalesVisit extends Model
{
    use HasFactory, HasPublicUlid;

    public const STATUS_PLANNED = 'planned';

    public const STATUS_CHECKED_IN = 'checked_in';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_CHECKED_IN,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Relasi yang dimuat sebelum resource dikembalikan (cegah N+1).
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = [
        'branch:id,name',
        'company:id,name',
        'salesUser:id,name',
        'salesUser.employee:id,user_id',
        'salesUser.employee.currentEmployment:id,employee_id,company_id,branch_id',
        'salesUser.employee.currentEmployment.branch:id,company_id',
        'customer:id,ulid,name',
        'crmLead:id,ulid,lead_number',
        'photos',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'sales_user_id',
        'customer_id',
        'crm_lead_id',
        'check_in_at',
        'check_in_lat',
        'check_in_lng',
        'check_in_accuracy_m',
        'check_out_at',
        'check_out_lat',
        'check_out_lng',
        'status',
        'purpose',
        'notes',
        'consent_given_at',
        'retention_until',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'sales_user_id' => 'integer',
        'customer_id' => 'integer',
        'crm_lead_id' => 'integer',
        'check_in_at' => 'datetime',
        'check_in_lat' => 'decimal:7',
        'check_in_lng' => 'decimal:7',
        'check_in_accuracy_m' => 'decimal:2',
        'check_out_at' => 'datetime',
        'check_out_lat' => 'decimal:7',
        'check_out_lng' => 'decimal:7',
        'consent_given_at' => 'datetime',
        'retention_until' => 'date',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function salesUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sales_user_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<CrmLead, $this>
     */
    public function crmLead(): BelongsTo
    {
        return $this->belongsTo(CrmLead::class, 'crm_lead_id');
    }

    /**
     * @return HasMany<FieldSalesVisitPhoto, $this>
     */
    public function photos(): HasMany
    {
        return $this->hasMany(FieldSalesVisitPhoto::class, 'field_sales_visit_id');
    }

    /**
     * Jejak aktivitas CRM untuk kunjungan ini (check-in, check-out, pembatalan).
     *
     * @return MorphMany<CrmActivity, $this>
     */
    public function activities(): MorphMany
    {
        return $this->morphMany(CrmActivity::class, 'subject');
    }
}
