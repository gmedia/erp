<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Database\Factories\CoretaxExportBatchFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Batch ekspor XML/CSV Coretax (blueprint T1A §2 #4, §3.2 F, §5.4).
 *
 * Berkas disimpan di `storage_disk` (object storage) dengan checksum SHA-256.
 *
 * @property int $id
 * @property string $ulid
 * @property int $branch_id
 * @property int|null $company_id
 * @property string $batch_number
 * @property string $export_type
 * @property int $coretax_export_template_id
 * @property string $schema_version
 * @property int $tax_period_month
 * @property int $tax_period_year
 * @property bool $is_simulation
 * @property int $record_count
 * @property string $total_dpp_idr
 * @property string $total_tax_idr
 * @property string $status
 * @property string $storage_disk
 * @property string|null $storage_path
 * @property string|null $checksum_sha256
 * @property string|null $consultant_signoff_ref
 * @property string|null $error_message
 * @property int|null $requested_by
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Branch $branch
 * @property-read Company|null $company
 * @property-read CoretaxExportTemplate $template
 * @property-read User|null $requester
 * @property-read Collection<int, TaxInvoice> $taxInvoices
 * @property-read Collection<int, WithholdingTaxSlip> $withholdingTaxSlips
 *
 * @method static \Database\Factories\CoretaxExportBatchFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CoretaxExportBatch extends Model
{
    /** @use HasFactory<CoretaxExportBatchFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'branch_id',
        'company_id',
        'batch_number',
        'export_type',
        'coretax_export_template_id',
        'schema_version',
        'tax_period_month',
        'tax_period_year',
        'is_simulation',
        'record_count',
        'total_dpp_idr',
        'total_tax_idr',
        'status',
        'storage_disk',
        'storage_path',
        'checksum_sha256',
        'consultant_signoff_ref',
        'error_message',
        'requested_by',
        'completed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'branch_id' => 'integer',
        'company_id' => 'integer',
        'coretax_export_template_id' => 'integer',
        'tax_period_month' => 'integer',
        'tax_period_year' => 'integer',
        'is_simulation' => 'boolean',
        'record_count' => 'integer',
        'total_dpp_idr' => 'decimal:2',
        'total_tax_idr' => 'decimal:2',
        'requested_by' => 'integer',
        'completed_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(CoretaxExportTemplate::class, 'coretax_export_template_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function taxInvoices(): HasMany
    {
        return $this->hasMany(TaxInvoice::class, 'coretax_export_batch_id');
    }

    public function withholdingTaxSlips(): HasMany
    {
        return $this->hasMany(WithholdingTaxSlip::class, 'coretax_export_batch_id');
    }
}
