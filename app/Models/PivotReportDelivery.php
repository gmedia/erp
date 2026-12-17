<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jejak pengiriman Scheduled Pivot BI per (jadwal, penerima) per eksekusi (T8B-BI1, #1648).
 *
 * Status `skipped_unauthorized` berarti tidak ada baris maupun berkas yang boleh dikirim ke
 * penerima tersebut karena salah satu gerbang RBAC/employment/scope cabang gagal.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $pivot_report_schedule_id
 * @property int $recipient_user_id
 * @property string $status
 * @property list<int>|null $effective_branch_ids_json
 * @property string|null $storage_disk
 * @property string|null $storage_path
 * @property int $row_count
 * @property string|null $reason_code
 * @property Carbon|null $delivered_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read PivotReportSchedule $schedule
 * @property-read User $recipient
 *
 * @mixin \Eloquent
 */
class PivotReportDelivery extends Model
{
    use AssignsCompanyId;
    use HasPublicUlid;

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_SKIPPED_UNAUTHORIZED = 'skipped_unauthorized';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'pivot_report_schedule_id',
        'recipient_user_id',
        'status',
        'effective_branch_ids_json',
        'storage_disk',
        'storage_path',
        'row_count',
        'reason_code',
        'delivered_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'pivot_report_schedule_id' => 'integer',
        'recipient_user_id' => 'integer',
        'effective_branch_ids_json' => 'array',
        'row_count' => 'integer',
        'delivered_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<PivotReportSchedule, $this>
     */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(PivotReportSchedule::class, 'pivot_report_schedule_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    /** Entitas baru: hanya ULID yang diterima di URL (tanpa fallback id numerik). */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
