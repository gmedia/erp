<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Faktur Pajak, Faktur Pengganti, dan Nota Retur (blueprint T1A §3.2-D).
 *
 * `tax_exchange_rate` adalah Kurs Pajak KMK dan tidak pernah dicampur ke kurs komersial PSAK 10.
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property int|null $company_id
 * @property string $direction
 * @property string $document_kind
 * @property string $source_type
 * @property int $source_id
 * @property int|null $replaced_tax_invoice_id
 * @property string $tax_invoice_number
 * @property string|null $transaction_code
 * @property int $replacement_sequence
 * @property Carbon $tax_date
 * @property int $tax_period_month
 * @property int $tax_period_year
 * @property string $counterparty_name
 * @property string|null $counterparty_npwp_16
 * @property string|null $counterparty_nik
 * @property string|null $counterparty_nitku_22
 * @property string|null $counterparty_address
 * @property string $currency
 * @property string $tax_exchange_rate
 * @property string $dpp_idr
 * @property string $ppn_idr
 * @property string $ppnbm_idr
 * @property string $status
 * @property int|null $coretax_export_batch_id
 * @property int|null $journal_entry_id
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $source
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read TaxInvoice|null $replacedTaxInvoice
 * @property-read Collection<int, TaxInvoice> $replacements
 * @property-read JournalEntry|null $journalEntry
 * @property-read User|null $creator
 * @property-read User|null $approver
 *
 * @mixin \Eloquent
 */
class TaxInvoice extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const DIRECTION_OUTPUT = 'output';

    public const DIRECTION_INPUT = 'input';

    public const KIND_FAKTUR_PAJAK = 'faktur_pajak';

    public const KIND_FAKTUR_PENGGANTI = 'faktur_pengganti';

    public const KIND_NOTA_RETUR = 'nota_retur';

    public const STATUS_DRAFT = 'draft';

    public const STATUS_READY_TO_EXPORT = 'ready_to_export';

    public const STATUS_EXPORTED = 'exported';

    public const STATUS_REPORTED = 'reported';

    public const STATUS_REPLACED = 'replaced';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'company_id',
        'direction',
        'document_kind',
        'source_type',
        'source_id',
        'replaced_tax_invoice_id',
        'tax_invoice_number',
        'transaction_code',
        'replacement_sequence',
        'tax_date',
        'tax_period_month',
        'tax_period_year',
        'counterparty_name',
        'counterparty_npwp_16',
        'counterparty_nik',
        'counterparty_nitku_22',
        'counterparty_address',
        'currency',
        'tax_exchange_rate',
        'dpp_idr',
        'ppn_idr',
        'ppnbm_idr',
        'status',
        'coretax_export_batch_id',
        'journal_entry_id',
        'created_by',
        'approved_by',
        'approved_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'source_id' => 'integer',
        'replaced_tax_invoice_id' => 'integer',
        'replacement_sequence' => 'integer',
        'tax_date' => 'date',
        'tax_period_month' => 'integer',
        'tax_period_year' => 'integer',
        'tax_exchange_rate' => 'decimal:6',
        'dpp_idr' => 'decimal:2',
        'ppn_idr' => 'decimal:2',
        'ppnbm_idr' => 'decimal:2',
        'coretax_export_batch_id' => 'integer',
        'journal_entry_id' => 'integer',
        'created_by' => 'integer',
        'approved_by' => 'integer',
        'approved_at' => 'datetime',
    ];

    /**
     * Nota retur pembelian: dibuat dari retur pemasok, dengan nilai dan jurnal yang dihitung server (#2252).
     */
    public function isPurchaseNotaRetur(): bool
    {
        return $this->direction === self::DIRECTION_INPUT
            && $this->document_kind === self::KIND_NOTA_RETUR
            && $this->source_type === SupplierReturn::class;
    }

    /**
     * Nota retur pembelian yang masih berlaku atas semua faktur pajak sebuah tagihan, termasuk faktur yang sudah diganti.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActivePurchaseNotaReturOf(Builder $query, SupplierBill $bill): Builder
    {
        return $query
            ->where('direction', self::DIRECTION_INPUT)
            ->where('document_kind', self::KIND_NOTA_RETUR)
            ->where('source_type', SupplierReturn::class)
            ->where('status', '!=', self::STATUS_CANCELLED)
            ->whereHas('replacedTaxInvoice', fn (Builder $original): Builder => $original
                ->where('source_type', SupplierBill::class)
                ->where('source_id', $bill->getKey()));
    }

    public function source(): MorphTo
    {
        return $this->morphTo('source');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function replacedTaxInvoice(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_tax_invoice_id');
    }

    public function replacements(): HasMany
    {
        return $this->hasMany(self::class, 'replaced_tax_invoice_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
