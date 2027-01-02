<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Auto-assignment routing rule for customer support tickets (#2361).
 *
 * Nullable `branch_id`, `category`, and `priority` act as wildcards. Specific
 * matches outrank wildcards, then lowest `sort_order` and `id` win.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property string $name
 * @property string|null $category
 * @property string|null $priority
 * @property int $assignee_id
 * @property int|null $escalation_target_id
 * @property int $sort_order
 * @property bool $is_active
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read User $assignee
 * @property-read User|null $escalationTarget
 * @property-read User|null $creator
 * @property-read User|null $updater
 * @property-read Collection<int, SupportTicket> $tickets
 *
 * @mixin \Eloquent
 */
class SupportTicketAssignmentRule extends Model
{
    use HasPublicUlid;

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'category',
        'priority',
        'assignee_id',
        'escalation_target_id',
        'sort_order',
        'is_active',
        'created_by',
        'updated_by',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'assignee_id' => 'integer',
        'escalation_target_id' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function escalationTarget(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalation_target_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class, 'assignment_rule_id');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
