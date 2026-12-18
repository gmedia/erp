<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Paket bukti audit ITGC 5-kontrol (T9C-PR5, #1686).
 *
 * URL publik memakai ULID (`ulid`); PK bigint tetap untuk FK dan relasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $fiscal_year_id
 * @property Carbon $period_start
 * @property Carbon $period_end
 * @property string $package_code
 * @property string $status
 * @property array<string, mixed> $controls_summary_json
 * @property string $manifest_sha256
 * @property string $archive_disk
 * @property string $archive_path
 * @property int $archive_size_bytes
 * @property int|null $generated_by
 * @property Carbon $generated_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read FiscalYear|null $fiscalYear
 * @property-read User|null $generator
 */
class ItgcAuditPackage extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_GENERATING = 'generating';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_GENERATING,
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'fiscal_year_id',
        'period_start',
        'period_end',
        'package_code',
        'status',
        'controls_summary_json',
        'manifest_sha256',
        'archive_disk',
        'archive_path',
        'archive_size_bytes',
        'generated_by',
        'generated_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'fiscal_year_id' => 'integer',
        'period_start' => 'date',
        'period_end' => 'date',
        'controls_summary_json' => 'array',
        'archive_size_bytes' => 'integer',
        'generated_by' => 'integer',
        'generated_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class);
    }

    public function generator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    /**
     * Entitas baru tidak punya klien id numerik lama: hanya ULID yang diterima.
     */
    protected function allowsNumericRouteFallback(): bool
    {
        return false;
    }
}
