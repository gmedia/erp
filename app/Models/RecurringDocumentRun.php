<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Database\Factories\RecurringDocumentRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riwayat eksekusi dokumen berulang (#2353). Kunci unik per (dokumen, tanggal jadwal)
 * dan `idempotency_key` mencegah pembuatan dokumen ganda.
 *
 * @property int $id
 * @property string $ulid
 * @property int $recurring_document_id
 * @property int $company_id
 * @property Carbon $scheduled_date
 * @property string $status
 * @property int|null $customer_invoice_id
 * @property int|null $supplier_bill_id
 * @property string $idempotency_key
 * @property string|null $error_message
 * @property int|null $executed_by
 * @property Carbon|null $executed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read RecurringDocument $recurringDocument
 * @property-read Company $company
 * @property-read CustomerInvoice|null $customerInvoice
 * @property-read SupplierBill|null $supplierBill
 * @property-read User|null $executor
 *
 * @method static \Database\Factories\RecurringDocumentRunFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringDocumentRun newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringDocumentRun newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|RecurringDocumentRun query()
 */
class RecurringDocumentRun extends Model
{
    /** @use HasFactory<RecurringDocumentRunFactory> */
    use BuildsAttributeCasts, HasFactory, HasPublicUlid;

    public const STATUS_GENERATED = 'generated';

    public const STATUS_POSTED = 'posted';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_GENERATED,
        self::STATUS_POSTED,
        self::STATUS_FAILED,
        self::STATUS_SKIPPED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'recurring_document_id',
        'company_id',
        'scheduled_date',
        'status',
        'customer_invoice_id',
        'supplier_bill_id',
        'idempotency_key',
        'error_message',
        'executed_by',
        'executed_at',
    ];

    /**
     * @return BelongsTo<RecurringDocument, $this>
     */
    public function recurringDocument(): BelongsTo
    {
        return $this->belongsTo(RecurringDocument::class);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<CustomerInvoice, $this>
     */
    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    /**
     * @return BelongsTo<SupplierBill, $this>
     */
    public function supplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            ...$this->dateCasts(['scheduled_date']),
            ...$this->datetimeCasts(['executed_at']),
            ...$this->integerCasts([
                'recurring_document_id',
                'company_id',
                'customer_invoice_id',
                'supplier_bill_id',
                'executed_by',
            ]),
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
