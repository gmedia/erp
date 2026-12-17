<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pekerjaan ekstraksi OCR tagihan pemasok (T8A-PR3a, #1646).
 *
 * Menyimpan metadata sumber, driver, status, payload ekstraksi tersanitasi, serta tautan
 * pemasok/tagihan hasil penerapan. URL publik memakai `ulid` (Rule 10).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property string $driver
 * @property string $source_disk
 * @property string $source_path
 * @property string $source_original_name
 * @property string $source_mime_type
 * @property string $source_sha256
 * @property string $status
 * @property array<string, mixed>|null $extracted_payload_json
 * @property int|null $matched_supplier_id
 * @property int|null $applied_supplier_bill_id
 * @property numeric|null $confidence_score
 * @property string|null $error_code
 * @property string|null $error_message
 * @property int|null $created_by
 * @property Carbon|null $processed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read Branch $branch
 * @property-read Supplier|null $matchedSupplier
 * @property-read SupplierBill|null $appliedSupplierBill
 * @property-read User|null $creator
 *
 * @mixin \Eloquent
 */
class SupplierBillOcrJob extends Model
{
    use AssignsCompanyId, BuildsAttributeCasts, HasPublicUlid;

    public const DRIVER_DISABLED = 'disabled';

    public const DRIVER_DETERMINISTIC_PDF_TEXT = 'deterministic_pdf_text';

    public const DRIVER_OPENAI_COMPATIBLE_VISION = 'openai_compatible_vision';

    public const DRIVER_FAKE = 'fake';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_EXTRACTED = 'extracted';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'driver',
        'source_disk',
        'source_path',
        'source_original_name',
        'source_mime_type',
        'source_sha256',
        'status',
        'extracted_payload_json',
        'matched_supplier_id',
        'applied_supplier_bill_id',
        'confidence_score',
        'error_code',
        'error_message',
        'created_by',
        'processed_at',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function matchedSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'matched_supplier_id');
    }

    public function appliedSupplierBill(): BelongsTo
    {
        return $this->belongsTo(SupplierBill::class, 'applied_supplier_bill_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    protected function casts(): array
    {
        return [
            ...$this->integerCasts([
                'company_id',
                'branch_id',
                'matched_supplier_id',
                'applied_supplier_bill_id',
                'created_by',
            ]),
            ...$this->decimalCasts(['confidence_score'], 4),
            ...$this->datetimeCasts(['processed_at']),
            'extracted_payload_json' => 'array',
        ];
    }
}
