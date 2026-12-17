<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Batch migrasi data / cutover (T7A-PR1, #1577). Satu batch dimiliki satu perusahaan,
 * mencatat sumber spreadsheet, status pemrosesan, ringkasan baris, dan waktu commit/rollback.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $created_by
 * @property string|null $name
 * @property string $status
 * @property string|null $source_system
 * @property string|null $entity_type
 * @property string|null $source_filename
 * @property string|null $source_path
 * @property string|null $source_hash
 * @property string|null $promoted_disk
 * @property array<string, string>|null $column_mapping
 * @property list<string>|null $detected_headers
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $invalid_rows
 * @property-read int $error_rows
 * @property Carbon|null $committed_at
 * @property Carbon|null $rolled_back_at
 * @property array<string, mixed>|null $dry_run_report
 * @property Carbon|null $dry_run_at
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read User|null $creator
 * @property-read Collection<int, MigrationStagingRow> $stagingRows
 * @property-read Collection<int, MigrationBatchRecord> $records
 *
 * @mixin \Eloquent
 */
class MigrationBatch extends Model
{
    use HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_STAGED = 'staged';

    public const STATUS_VALIDATED = 'validated';

    public const STATUS_DRY_RUN_FAILED = 'dry_run_failed';

    public const STATUS_COMMITTING = 'committing';

    public const STATUS_COMMITTED = 'committed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_UPLOADED,
        self::STATUS_STAGED,
        self::STATUS_VALIDATED,
        self::STATUS_DRY_RUN_FAILED,
        self::STATUS_COMMITTING,
        self::STATUS_COMMITTED,
        self::STATUS_ROLLED_BACK,
        self::STATUS_FAILED,
    ];

    /**
     * Status yang masih boleh di-stage ulang / diubah mapping-nya (T7A-PR2, #1588).
     *
     * @var list<string>
     */
    public const PRE_COMMIT_STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_UPLOADED,
        self::STATUS_STAGED,
        self::STATUS_VALIDATED,
        self::STATUS_DRY_RUN_FAILED,
    ];

    /**
     * Status yang mengunci batch dari staging ulang.
     *
     * @var list<string>
     */
    public const LOCKED_STATUSES = [
        self::STATUS_COMMITTING,
        self::STATUS_COMMITTED,
        self::STATUS_ROLLED_BACK,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'total_rows' => 0,
        'valid_rows' => 0,
        'invalid_rows' => 0,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'created_by',
        'name',
        'status',
        'source_system',
        'entity_type',
        'source_filename',
        'source_path',
        'source_hash',
        'promoted_disk',
        'column_mapping',
        'detected_headers',
        'total_rows',
        'valid_rows',
        'invalid_rows',
        'committed_at',
        'rolled_back_at',
        'dry_run_report',
        'dry_run_at',
        'metadata',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'created_by' => 'integer',
        'source_system' => 'string',
        'entity_type' => 'string',
        'promoted_disk' => 'string',
        'column_mapping' => 'array',
        'detected_headers' => 'array',
        'total_rows' => 'integer',
        'valid_rows' => 'integer',
        'invalid_rows' => 'integer',
        'committed_at' => 'datetime',
        'rolled_back_at' => 'datetime',
        'dry_run_report' => 'array',
        'dry_run_at' => 'datetime',
        'metadata' => 'array',
    ];

    /**
     * Alias kompatibilitas istilah `error_rows` untuk kolom `invalid_rows` (#1588).
     */
    public function getErrorRowsAttribute(): int
    {
        return (int) ($this->attributes['invalid_rows'] ?? 0);
    }

    public function isPreCommit(): bool
    {
        return in_array($this->status, self::PRE_COMMIT_STATUSES, true);
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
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
    public function createdBy(): BelongsTo
    {
        return $this->creator();
    }

    /**
     * @return HasMany<MigrationStagingRow, $this>
     */
    public function stagingRows(): HasMany
    {
        return $this->hasMany(MigrationStagingRow::class);
    }

    /**
     * @return HasMany<MigrationBatchRecord, $this>
     */
    public function records(): HasMany
    {
        return $this->hasMany(MigrationBatchRecord::class);
    }

    /**
     * Batch cutover baru (#1588) hanya menerima ULID di URL publik.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
