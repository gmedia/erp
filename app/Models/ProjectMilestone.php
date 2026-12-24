<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Milestone penagihan termin proyek (T4C-PR1, #1073). Status `billed` hanya diset oleh alur penagihan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $project_id
 * @property int $sequence
 * @property string $name
 * @property string $amount
 * @property string|null $percentage
 * @property string $status
 * @property int|null $customer_invoice_id
 * @property Carbon|null $due_date
 * @property string|null $description
 *
 * @mixin \Eloquent
 */
class ProjectMilestone extends Model
{
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_ACHIEVED = 'achieved';

    public const STATUS_BILLED = 'billed';

    /** Status yang boleh diisi lewat API tulis; `billed` hanya lewat alur penagihan. */
    public const WRITABLE_STATUSES = ['pending', 'achieved', 'cancelled'];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'project_id',
        'sequence',
        'name',
        'description',
        'due_date',
        'amount',
        'percentage',
        'status',
        'customer_invoice_id',
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function isBilled(): bool
    {
        return $this->status === self::STATUS_BILLED || $this->customer_invoice_id !== null;
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts(['project_id', 'sequence', 'customer_invoice_id']),
            ...$this->dateCasts(['due_date']),
            ...$this->decimalCasts(['amount', 'percentage']),
        ];
    }
}
