<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Jejak dokumen yang dimeteraikan e-Meterai (T7B2-PR4, #1623).
 *
 * Tautan jurnal GL multi-buku disimpan di `document_stamp_journals` (tidak ada FK jurnal
 * tunggal di tabel ini). URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property string $stampable_type
 * @property int $stampable_id
 * @property string $document_number
 * @property Carbon $document_date
 * @property numeric $nominal_amount_idr
 * @property numeric $stamp_duty_amount_idr
 * @property bool $is_mandatory_by_threshold
 * @property string $status
 * @property string $accounting_status
 * @property string|null $serial_number
 * @property string|null $provider_reference
 * @property string $idempotency_key
 * @property string $source_pdf_disk
 * @property string $source_pdf_path
 * @property string $source_pdf_sha256
 * @property string|null $stamped_pdf_disk
 * @property string|null $stamped_pdf_path
 * @property string|null $stamped_pdf_sha256
 * @property string|null $response_code
 * @property string|null $error_message
 * @property int|null $stamped_by_user_id
 * @property Carbon|null $stamped_at
 * @property Carbon|null $voided_at
 * @property string|null $void_reason
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Model $stampable
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read User|null $stampedBy
 * @property-read Collection<int, DocumentStampJournal> $journals
 *
 * @mixin \Eloquent
 */
class DocumentStamp extends Model
{
    use HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_STAMPED = 'stamped';

    public const STATUS_FAILED = 'failed';

    public const STATUS_VOIDED = 'voided';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_STAMPED,
        self::STATUS_FAILED,
        self::STATUS_VOIDED,
    ];

    public const ACCOUNTING_NOT_APPLICABLE = 'not_applicable';

    public const ACCOUNTING_POSTED = 'posted';

    public const ACCOUNTING_PENDING_PERIOD_REVIEW = 'pending_period_review';

    public const ACCOUNTING_REVERSED = 'reversed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'stampable_type',
        'stampable_id',
        'document_number',
        'document_date',
        'nominal_amount_idr',
        'stamp_duty_amount_idr',
        'is_mandatory_by_threshold',
        'status',
        'accounting_status',
        'serial_number',
        'provider_reference',
        'idempotency_key',
        'source_pdf_disk',
        'source_pdf_path',
        'source_pdf_sha256',
        'stamped_pdf_disk',
        'stamped_pdf_path',
        'stamped_pdf_sha256',
        'response_code',
        'error_message',
        'stamped_by_user_id',
        'stamped_at',
        'voided_at',
        'void_reason',
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_mandatory_by_threshold' => false,
        'status' => self::STATUS_DRAFT,
        'accounting_status' => self::ACCOUNTING_NOT_APPLICABLE,
    ];

    public function stampable(): MorphTo
    {
        return $this->morphTo();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function stampedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'stamped_by_user_id');
    }

    /**
     * @return HasMany<DocumentStampJournal, $this>
     */
    public function journals(): HasMany
    {
        return $this->hasMany(DocumentStampJournal::class);
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'branch_id' => 'integer',
            'stampable_id' => 'integer',
            'stamped_by_user_id' => 'integer',
            'is_mandatory_by_threshold' => 'boolean',
            'document_date' => 'date',
            'nominal_amount_idr' => 'decimal:4',
            'stamp_duty_amount_idr' => 'decimal:4',
            'stamped_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }
}
