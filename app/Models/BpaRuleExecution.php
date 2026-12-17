<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jejak eksekusi aturan Visual BPA (T8B-BPA1, #1636). Unik per
 * `(bpa_rule_id, event_idempotency_key)` agar satu event tidak dieksekusi dua kali.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $bpa_rule_id
 * @property string $event_name
 * @property string $event_idempotency_key
 * @property string|null $subject_type
 * @property string|null $subject_ulid
 * @property string $status
 * @property array<string, mixed>|null $actions_summary_json
 * @property string|null $error_message
 * @property Carbon|null $executed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BpaRule $bpaRule
 */
class BpaRuleExecution extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_EXECUTED = 'executed';

    public const STATUS_SKIPPED_CONDITIONS = 'skipped_conditions';

    public const STATUS_SKIPPED_HOP_GUARD = 'skipped_hop_guard';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'bpa_rule_id',
        'event_name',
        'event_idempotency_key',
        'subject_type',
        'subject_ulid',
        'status',
        'actions_summary_json',
        'error_message',
        'executed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'bpa_rule_id' => 'integer',
        'actions_summary_json' => 'array',
        'executed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<BpaRule, $this>
     */
    public function bpaRule(): BelongsTo
    {
        return $this->belongsTo(BpaRule::class);
    }
}
