<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Refund POS native ber-SoD (T6C-POS-PR3, #1250). Nominal uang berupa string desimal (BCMath), bukan float.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int $pos_order_id
 * @property int $pos_shift_id
 * @property string $refund_number
 * @property string $client_idempotency_key
 * @property string $refund_mode
 * @property Carbon $refunded_at
 * @property Carbon $effective_posting_date
 * @property int $tax_period_year
 * @property int $tax_period_month
 * @property string $dpp_amount
 * @property string $tax_amount
 * @property string $grand_total
 * @property int|null $coretax_export_batch_id
 * @property int|null $nota_retur_tax_invoice_id
 * @property int|null $journal_entry_id
 * @property int $created_by
 * @property int $approved_by_user_id
 * @property string $reason
 * @property string|null $notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PosRefund extends Model
{
    use HasPublicUlid;

    public const MODE_CASH = 'cash';

    public const MODE_PRODUCT_RETURN = 'product_return';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'warehouse_id',
        'pos_order_id',
        'pos_shift_id',
        'refund_number',
        'client_idempotency_key',
        'refund_mode',
        'refunded_at',
        'effective_posting_date',
        'tax_period_year',
        'tax_period_month',
        'dpp_amount',
        'tax_amount',
        'grand_total',
        'coretax_export_batch_id',
        'nota_retur_tax_invoice_id',
        'journal_entry_id',
        'created_by',
        'approved_by_user_id',
        'reason',
        'notes',
    ];

    /**
     * SoD: refund sah hanya bila penyetuju terisi dan berbeda dari pembuat.
     */
    public function hasValidSupervisorApproval(): bool
    {
        $approverId = $this->getAttribute('approved_by_user_id');
        $creatorId = $this->getAttribute('created_by');

        return $approverId !== null && $creatorId !== null && (int) $approverId !== (int) $creatorId;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<PosOrder, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class, 'pos_order_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(PosShift::class, 'pos_shift_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function coretaxExportBatch(): BelongsTo
    {
        return $this->belongsTo(CoretaxExportBatch::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function notaReturTaxInvoice(): BelongsTo
    {
        return $this->belongsTo(TaxInvoice::class, 'nota_retur_tax_invoice_id');
    }

    /**
     * @return HasMany<PosRefundItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PosRefundItem::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'refunded_at' => 'datetime',
            'effective_posting_date' => 'date',
            'tax_period_year' => 'integer',
            'tax_period_month' => 'integer',
            'dpp_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'grand_total' => 'decimal:2',
        ];
    }
}
