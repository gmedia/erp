<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris staging satu batch migrasi data / cutover (T7A-PR1, #1577).
 * `payload` menyimpan data mentah hasil parsing spreadsheet; `errors` menyimpan hasil validasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $migration_batch_id
 * @property int $company_id
 * @property int $row_number
 * @property string|null $entity_type
 * @property string $status
 * @property array<string, mixed>|null $payload
 * @property array<string, mixed>|null $normalized_payload
 * @property array<string, mixed>|null $errors
 * @property array<string, mixed>|null $validation_errors
 * @property Carbon|null $validated_at
 * @property Carbon|null $committed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MigrationBatch $batch
 * @property-read MigrationBatch $migrationBatch
 * @property-read Company $company
 *
 * @mixin \Eloquent
 */
class MigrationStagingRow extends Model
{
    use HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_VALID = 'valid';

    public const STATUS_INVALID = 'invalid';

    public const STATUS_COMMITTED = 'committed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_VALID,
        self::STATUS_INVALID,
        self::STATUS_COMMITTED,
        self::STATUS_ROLLED_BACK,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_PENDING,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'migration_batch_id',
        'company_id',
        'row_number',
        'entity_type',
        'status',
        'payload',
        'normalized_payload',
        'errors',
        'validation_errors',
        'validated_at',
        'committed_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'migration_batch_id' => 'integer',
        'company_id' => 'integer',
        'row_number' => 'integer',
        'payload' => 'array',
        'normalized_payload' => 'array',
        'errors' => 'array',
        'validation_errors' => 'array',
        'validated_at' => 'datetime',
        'committed_at' => 'datetime',
    ];

    /**
     * @return BelongsTo<MigrationBatch, $this>
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(MigrationBatch::class, 'migration_batch_id');
    }

    /**
     * @return BelongsTo<MigrationBatch, $this>
     */
    public function migrationBatch(): BelongsTo
    {
        return $this->batch();
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
