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
 * @property string $subject_type
 * @property int $subject_id
 * @property string $type
 * @property string $status
 * @property string $title
 * @property string|null $description
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $completed_at
 * @property int $branch_id
 * @property int|null $assignee_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $subject
 * @property-read Branch $branch
 * @property-read User|null $assignee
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
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'subject_type',
        'subject_id',
        'type',
        'status',
        'title',
        'description',
        'scheduled_at',
        'completed_at',
        'branch_id',
        'assignee_id',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'subject_id' => 'integer',
        'branch_id' => 'integer',
        'assignee_id' => 'integer',
        'created_by' => 'integer',
        'scheduled_at' => 'datetime',
        'completed_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }
}
