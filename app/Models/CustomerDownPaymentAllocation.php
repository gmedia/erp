<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\CustomerDownPaymentAllocationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pemakaian uang muka pelanggan untuk satu faktur (#2097). Baris tidak pernah dihapus, hanya dibalik.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $customer_down_payment_id
 * @property int $customer_invoice_id
 * @property Carbon $application_date
 * @property string $amount
 * @property string $net_amount
 * @property string $tax_amount
 * @property string|null $net_base_amount
 * @property string|null $tax_base_amount
 * @property string|null $ar_base_amount
 * @property string|null $revenue_adjustment_base
 * @property string $status
 * @property int|null $journal_entry_id
 * @property Carbon|null $reversal_date
 * @property int|null $reversal_journal_entry_id
 * @property string|null $reversal_reason
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $reversed_by
 * @property Carbon|null $reversed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustomerDownPayment $customerDownPayment
 * @property-read CustomerInvoice $customerInvoice
 * @property-read JournalEntry|null $journalEntry
 * @property-read JournalEntry|null $reversalJournalEntry
 * @property-read User|null $creator
 * @property-read User|null $reverser
 *
 * @method static \Database\Factories\CustomerDownPaymentAllocationFactory factory($count = null, $state = [])
 * @method static Builder<static> active()
 *
 * @mixin \Eloquent
 */
class CustomerDownPaymentAllocation extends Model
{
    /** @use HasFactory<CustomerDownPaymentAllocationFactory> */
    use BuildsAttributeCasts, HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REVERSED = 'reversed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'customer_down_payment_id',
        'customer_invoice_id',
        'application_date',
        'amount',
        'net_amount',
        'tax_amount',
        'net_base_amount',
        'tax_base_amount',
        'ar_base_amount',
        'revenue_adjustment_base',
        'status',
        'journal_entry_id',
        'reversal_date',
        'reversal_journal_entry_id',
        'reversal_reason',
        'notes',
        'created_by',
        'reversed_by',
        'reversed_at',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
    ];

    public function customerDownPayment(): BelongsTo
    {
        return $this->belongsTo(CustomerDownPayment::class);
    }

    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function reversalJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'reversal_journal_entry_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function reverser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by');
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'company_id',
                'customer_down_payment_id',
                'customer_invoice_id',
                'journal_entry_id',
                'reversal_journal_entry_id',
                'created_by',
                'reversed_by',
            ]),
            ...$this->dateCasts(['application_date', 'reversal_date']),
            ...$this->datetimeCasts(['reversed_at']),
            ...$this->decimalCasts([
                'amount',
                'net_amount',
                'tax_amount',
                'net_base_amount',
                'tax_base_amount',
                'ar_base_amount',
                'revenue_adjustment_base',
            ]),
        ];
    }
}
