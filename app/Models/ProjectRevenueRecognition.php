<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\ProjectRevenueRecognitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pengakuan pendapatan proyek PSAK 72 / IFRS 15 cost-to-cost per periode (T4C-PR3b, #1113).
 *
 * `completion_percentage` disimpan sebagai persen (0..100, 4 desimal). Nilai kumulatif disimpan agar
 * periode berikutnya menghitung selisih tanpa memindai buku besar.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $project_id
 * @property int $period_year
 * @property int $period_month
 * @property Carbon $recognition_date
 * @property string $estimated_total_cost
 * @property string $actual_cost_to_date
 * @property string $completion_percentage
 * @property string $cumulative_recognized_revenue
 * @property string $period_recognized_revenue
 * @property string $unbilled_revenue_delta
 * @property string $deferred_revenue_delta
 * @property int|null $journal_entry_id
 * @property string $status
 * @property string|null $notes
 * @property int|null $created_by
 *
 * @mixin \Eloquent
 */
class ProjectRevenueRecognition extends Model
{
    /** @use HasFactory<ProjectRevenueRecognitionFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_POSTED, self::STATUS_REVERSED];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'project_id',
        'period_year',
        'period_month',
        'recognition_date',
        'estimated_total_cost',
        'actual_cost_to_date',
        'completion_percentage',
        'cumulative_recognized_revenue',
        'period_recognized_revenue',
        'unbilled_revenue_delta',
        'deferred_revenue_delta',
        'journal_entry_id',
        'status',
        'notes',
        'created_by',
    ];

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * @return BelongsTo<JournalEntry, $this>
     */
    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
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

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['company_id', 'branch_id', 'project_id', 'period_year', 'period_month', 'journal_entry_id', 'created_by']),
            ...$this->dateCasts(['recognition_date']),
            ...$this->decimalCasts(['estimated_total_cost', 'actual_cost_to_date', 'cumulative_recognized_revenue', 'period_recognized_revenue', 'unbilled_revenue_delta', 'deferred_revenue_delta']),
            ...$this->decimalCasts(['completion_percentage'], 4),
        ];
    }
}
