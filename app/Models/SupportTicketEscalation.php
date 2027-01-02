<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * SLA warning or breach escalation history row for a support ticket (#2361).
 *
 * `idempotency_key` uses `{company_id}:{ticket_id}:{sla_type}:{level}` so a
 * repeated scheduler run never creates duplicate rows or notifications.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $branch_id
 * @property int $support_ticket_id
 * @property string $sla_type
 * @property string $level
 * @property string $idempotency_key
 * @property int|null $escalated_to_user_id
 * @property string|null $previous_priority
 * @property string|null $new_priority
 * @property string|null $notes
 * @property Carbon $triggered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch|null $branch
 * @property-read SupportTicket $ticket
 * @property-read User|null $escalatedTo
 *
 * @mixin \Eloquent
 */
class SupportTicketEscalation extends Model
{
    use HasPublicUlid;

    public const SLA_TYPE_RESPONSE = 'response';

    public const SLA_TYPE_RESOLUTION = 'resolution';

    /** @var list<string> */
    public const SLA_TYPES = [
        self::SLA_TYPE_RESPONSE,
        self::SLA_TYPE_RESOLUTION,
    ];

    public const LEVEL_WARNING = 'warning';

    public const LEVEL_BREACH = 'breach';

    /** @var list<string> */
    public const LEVELS = [
        self::LEVEL_WARNING,
        self::LEVEL_BREACH,
    ];

    /** @var list<string> */
    protected $fillable = [
        'company_id',
        'branch_id',
        'support_ticket_id',
        'sla_type',
        'level',
        'idempotency_key',
        'escalated_to_user_id',
        'previous_priority',
        'new_priority',
        'notes',
        'triggered_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'company_id' => 'integer',
        'branch_id' => 'integer',
        'support_ticket_id' => 'integer',
        'escalated_to_user_id' => 'integer',
        'triggered_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function escalatedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'escalated_to_user_id');
    }

    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
