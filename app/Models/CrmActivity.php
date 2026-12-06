<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Aktivitas CRM (T2C-PR1, #994): panggilan, rapat, email, atau tugas yang menempel
 * pada prospek (CrmLead) atau peluang (CrmOpportunity) lewat morph `subject`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property int|null $company_id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $activity_type
 * @property string $title
 * @property string|null $description
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $completed_at
 * @property string $status
 * @property int|null $assigned_to
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $subject
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read User|null $assignee
 * @property-read User|null $creator
 *
 * @method static \Database\Factories\CrmActivityFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CrmActivity extends Model
{
    use HasFactory, HasPublicUlid;

    public const TYPE_CALL = 'call';

    public const TYPE_MEETING = 'meeting';

    public const TYPE_EMAIL = 'email';

    public const TYPE_TASK = 'task';

    /**
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_CALL,
        self::TYPE_MEETING,
        self::TYPE_EMAIL,
        self::TYPE_TASK,
    ];

    public const STATUS_PLANNED = 'planned';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PLANNED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /**
     * Relasi yang dimuat sebelum resource dikembalikan (cegah N+1).
     *
     * @var list<string>
     */
    public const RESOURCE_RELATIONS = ['branch:id,name', 'company:id,name', 'assignee:id,name', 'creator:id,name', 'subject:id,ulid'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'branch_id',
        'company_id',
        'subject_type',
        'subject_id',
        'activity_type',
        'title',
        'description',
        'scheduled_at',
        'completed_at',
        'status',
        'assigned_to',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'subject_id' => 'integer',
        'scheduled_at' => 'datetime',
        'completed_at' => 'datetime',
        'assigned_to' => 'integer',
        'created_by' => 'integer',
    ];

    /**
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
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
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
