<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Jejak record yang dibuat/diubah oleh satu batch migrasi data (T7A-PR1, #1577).
 * Record bersifat polimorfik lewat `(record_type, record_id)` dan membawa `book_code`
 * (default STATUTORY) untuk kompatibilitas Multi-Book; tidak ada FK tunggal `journal_entry_id`.
 *
 * @property int $id
 * @property string $ulid
 * @property int $migration_batch_id
 * @property int $company_id
 * @property string $record_type
 * @property int $record_id
 * @property string $book_code
 * @property string $action
 * @property array<string, mixed>|null $metadata
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read MigrationBatch $batch
 * @property-read MigrationBatch $migrationBatch
 * @property-read Company $company
 * @property-read Model $record
 * @property-read User|null $creator
 *
 * @mixin \Eloquent
 */
class MigrationBatchRecord extends Model
{
    use HasPublicUlid;

    public const BOOK_CODE_STATUTORY = 'STATUTORY';

    /**
     * @var list<string>
     */
    public const BOOK_CODES = [
        self::BOOK_CODE_STATUTORY,
    ];

    public const ACTION_CREATED = 'created';

    public const ACTION_UPDATED = 'updated';

    public const ACTION_DELETED = 'deleted';

    /**
     * @var list<string>
     */
    public const ACTIONS = [
        self::ACTION_CREATED,
        self::ACTION_UPDATED,
        self::ACTION_DELETED,
    ];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'book_code' => self::BOOK_CODE_STATUTORY,
        'action' => self::ACTION_CREATED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'migration_batch_id',
        'company_id',
        'record_type',
        'record_id',
        'book_code',
        'action',
        'metadata',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'migration_batch_id' => 'integer',
        'company_id' => 'integer',
        'record_id' => 'integer',
        'metadata' => 'array',
        'created_by' => 'integer',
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

    /**
     * @return MorphTo<Model, $this>
     */
    public function record(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
