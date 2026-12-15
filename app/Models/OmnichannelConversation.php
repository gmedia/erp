<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Percakapan omnichannel (T6C-PR1, #1452): utas dengan satu kontak pada satu kanal,
 * opsional terhubung ke prospek, peluang, atau pelanggan CRM.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int|null $branch_id
 * @property int $omnichannel_channel_id
 * @property string|null $contact_name
 * @property string $contact_handle
 * @property int|null $crm_lead_id
 * @property int|null $crm_opportunity_id
 * @property int|null $customer_id
 * @property int|null $assigned_user_id
 * @property string $status
 * @property int $unread_count
 * @property Carbon|null $last_message_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch|null $branch
 * @property-read OmnichannelChannel $channel
 * @property-read CrmLead|null $lead
 * @property-read CrmOpportunity|null $opportunity
 * @property-read Customer|null $customer
 * @property-read User|null $assignee
 * @property-read Collection<int, OmnichannelMessage> $messages
 *
 * @method static \Database\Factories\OmnichannelConversationFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class OmnichannelConversation extends Model
{
    use HasFactory, HasPublicUlid;

    public const STATUS_OPEN = 'open';

    public const STATUS_PENDING = 'pending';

    public const STATUS_CLOSED = 'closed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_PENDING,
        self::STATUS_CLOSED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'branch_id',
        'omnichannel_channel_id',
        'contact_name',
        'contact_handle',
        'crm_lead_id',
        'crm_opportunity_id',
        'customer_id',
        'assigned_user_id',
        'status',
        'unread_count',
        'last_message_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'omnichannel_channel_id' => 'integer',
        'crm_lead_id' => 'integer',
        'crm_opportunity_id' => 'integer',
        'customer_id' => 'integer',
        'assigned_user_id' => 'integer',
        'unread_count' => 'integer',
        'last_message_at' => 'datetime',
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
     * @return BelongsTo<OmnichannelChannel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(OmnichannelChannel::class, 'omnichannel_channel_id');
    }

    /**
     * @return BelongsTo<CrmLead, $this>
     */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(CrmLead::class, 'crm_lead_id');
    }

    /**
     * @return BelongsTo<CrmOpportunity, $this>
     */
    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(CrmOpportunity::class, 'crm_opportunity_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * @return HasMany<OmnichannelMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(OmnichannelMessage::class, 'omnichannel_conversation_id');
    }
}
