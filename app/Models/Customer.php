<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\ScopesByCompanyOrGlobalBranch;
use Database\Factories\CustomerFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $company_id
 * @property string $ulid
 * @property string|null $code
 * @property string $name
 * @property string $email
 * @property string|null $phone
 * @property string $address
 * @property int $branch_id
 * @property int $category_id
 * @property string $status
 * @property string|null $notes
 * @property string|null $npwp_16
 * @property string|null $nik
 * @property string|null $nitku_22
 * @property bool $is_pkp
 * @property string|null $pkp_number
 * @property Carbon|null $pkp_registered_at
 * @property string|null $tax_address
 * @property string $credit_limit
 * @property int $payment_terms_days
 * @property bool $credit_hold
 * @property bool $payment_reminders_enabled
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read CustomerCategory $category
 *
 * @method static \Database\Factories\CustomerFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereAddress($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereBranchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereCategoryId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereEmail($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer wherePhone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereStatus($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Customer whereUpdatedAt($value)
 *
 * @mixin \Eloquent
 */
class Customer extends Model
{
    /** @use HasFactory<CustomerFactory> */
    use AssignsCompanyId, HasFactory, HasPublicUlid, ScopesByCompanyOrGlobalBranch;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'code',
        'name',
        'email',
        'phone',
        'address',
        'branch_id',
        'category_id',
        'status',
        'notes',
        'npwp_16',
        'nik',
        'nitku_22',
        'is_pkp',
        'pkp_number',
        'pkp_registered_at',
        'tax_address',
        'credit_limit',
        'payment_terms_days',
        'credit_hold',
        'payment_reminders_enabled',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'category_id' => 'integer',
        'is_pkp' => 'boolean',
        'pkp_registered_at' => 'date',
        'credit_limit' => 'decimal:2',
        'payment_terms_days' => 'integer',
        'credit_hold' => 'boolean',
        'payment_reminders_enabled' => 'boolean',
    ];

    /**
     * Get the branch that the customer belongs to.
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Get the category that the customer belongs to.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(CustomerCategory::class, 'category_id');
    }
}
