<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\RecurringDocumentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Template dokumen berulang untuk Faktur Pelanggan (AR) dan Tagihan Pemasok (AP) (#2353).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property string $document_type
 * @property string $code
 * @property string $name
 * @property int|null $customer_id
 * @property int|null $supplier_id
 * @property string $currency
 * @property numeric|null $exchange_rate
 * @property int $payment_term_days
 * @property string $frequency
 * @property int $interval_count
 * @property Carbon $start_date
 * @property Carbon|null $end_date
 * @property Carbon $next_run_date
 * @property Carbon|null $last_run_at
 * @property int|null $max_occurrences
 * @property int $run_count
 * @property string $generation_mode
 * @property string $status
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Customer|null $customer
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, RecurringDocumentLine> $lines
 * @property-read int|null $lines_count
 * @property-read Collection<int, RecurringDocumentRun> $runs
 * @property-read int|null $runs_count
 * @property-read User|null $creator
 * @property-read User|null $updater
 *
 * @method static \Database\Factories\RecurringDocumentFactory factory($count = null, $state = [])
 * @method static Builder<static>|RecurringDocument active()
 * @method static Builder<static>|RecurringDocument due(?string $date = null)
 * @method static Builder<static>|RecurringDocument newModelQuery()
 * @method static Builder<static>|RecurringDocument newQuery()
 * @method static Builder<static>|RecurringDocument query()
 */
class RecurringDocument extends Model
{
    /** @use HasFactory<RecurringDocumentFactory> */
    use AssignsCompanyId, BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const TYPE_CUSTOMER_INVOICE = 'customer_invoice';

    public const TYPE_SUPPLIER_BILL = 'supplier_bill';

    /** @var list<string> */
    public const DOCUMENT_TYPES = [
        self::TYPE_CUSTOMER_INVOICE,
        self::TYPE_SUPPLIER_BILL,
    ];

    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCY_QUARTERLY = 'quarterly';

    public const FREQUENCY_YEARLY = 'yearly';

    /** @var list<string> */
    public const FREQUENCIES = [
        self::FREQUENCY_DAILY,
        self::FREQUENCY_WEEKLY,
        self::FREQUENCY_MONTHLY,
        self::FREQUENCY_QUARTERLY,
        self::FREQUENCY_YEARLY,
    ];

    public const MODE_DRAFT = 'draft';

    public const MODE_AUTO_POST = 'auto_post';

    /** @var list<string> */
    public const GENERATION_MODES = [
        self::MODE_DRAFT,
        self::MODE_AUTO_POST,
    ];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_PAUSED,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'document_type',
        'code',
        'name',
        'customer_id',
        'supplier_id',
        'currency',
        'exchange_rate',
        'payment_term_days',
        'frequency',
        'interval_count',
        'start_date',
        'end_date',
        'next_run_date',
        'last_run_at',
        'max_occurrences',
        'run_count',
        'generation_mode',
        'status',
        'notes',
        'created_by',
        'updated_by',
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
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * @return HasMany<RecurringDocumentLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(RecurringDocumentLine::class)->orderBy('line_order')->orderBy('id');
    }

    /**
     * @return HasMany<RecurringDocumentRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(RecurringDocumentRun::class)->orderByDesc('id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isCustomerInvoice(): bool
    {
        return $this->document_type === self::TYPE_CUSTOMER_INVOICE;
    }

    public function isSupplierBill(): bool
    {
        return $this->document_type === self::TYPE_SUPPLIER_BILL;
    }

    /**
     * Tanggal jadwal berikutnya dari `$from` tanpa overflow akhir bulan (31 Jan -> 28/29 Feb).
     */
    public function computeNextRunDate(CarbonInterface $from): CarbonImmutable
    {
        $base = CarbonImmutable::parse($from->toDateString());
        $interval = max(1, (int) $this->interval_count);

        return match ($this->frequency) {
            self::FREQUENCY_DAILY => $base->addDays($interval),
            self::FREQUENCY_WEEKLY => $base->addWeeks($interval),
            self::FREQUENCY_MONTHLY => $base->addMonthsNoOverflow($interval),
            self::FREQUENCY_QUARTERLY => $base->addMonthsNoOverflow(3 * $interval),
            self::FREQUENCY_YEARLY => $base->addYearsNoOverflow($interval),
            default => $base->addMonthsNoOverflow($interval),
        };
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * Jadwal aktif yang jatuh tempo pada atau sebelum `$date` (default hari ini).
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeDue(Builder $query, ?string $date = null): Builder
    {
        $asOf = $date ?? now()->toDateString();

        return $query
            ->where('status', self::STATUS_ACTIVE)
            ->whereDate('next_run_date', '<=', $asOf);
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            ...$this->dateCasts(['start_date', 'end_date', 'next_run_date']),
            ...$this->datetimeCasts(['last_run_at']),
            ...$this->integerCasts([
                'company_id',
                'branch_id',
                'customer_id',
                'supplier_id',
                'payment_term_days',
                'interval_count',
                'max_occurrences',
                'run_count',
                'created_by',
                'updated_by',
            ]),
            'exchange_rate' => 'decimal:6',
        ];
    }

    /**
     * Entitas baru: URL hanya menerima ULID, bukan ID numerik.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
