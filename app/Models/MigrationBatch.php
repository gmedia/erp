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
 * @property string|null $source_filename
 * @property string|null $source_path
 * @property string|null $source_hash
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $invalid_rows
 * @property Carbon|null $committed_at
 * @property Carbon|null $rolled_back_at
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

    public const STATUS_STAGED = 'staged';

    public const STATUS_COMMITTED = 'committed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_STAGED,
        self::STATUS_COMMITTED,
        self::STATUS_ROLLED_BACK,
        self::STATUS_FAILED,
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
        'source_filename',
        'source_path',
        'source_hash',
        'total_rows',
        'valid_rows',
        'invalid_rows',
        'committed_at',
        'rolled_back_at',
        'metadata',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'created_by' => 'integer',
        'total_rows' => 'integer',
        'valid_rows' => 'integer',
        'invalid_rows' => 'integer',
        'committed_at' => 'datetime',
        'rolled_back_at' => 'datetime',
        'metadata' => 'array',
    ];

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
}
