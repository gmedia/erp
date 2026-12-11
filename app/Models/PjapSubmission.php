<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riwayat pengiriman satu batch ekspor Coretax ke PJAP (T5B-PR11, #1303).
 *
 * `status` mengikuti respons adapter: `pending` (sedang dikirim), `submitted` (diterima
 * asinkron), `accepted`, `rejected`, atau `failed`. Idempoten per
 * `(company_id, coretax_export_batch_id)`; `idempotency_key` unik per perusahaan.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $coretax_export_batch_id
 * @property string $driver
 * @property string $idempotency_key
 * @property string $status
 * @property string|null $external_reference
 * @property string|null $response_code
 * @property string|null $response_summary
 * @property int $submitted_by_user_id
 * @property Carbon|null $submitted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read CoretaxExportBatch $batch
 * @property-read User $submittedBy
 *
 * @mixin \Eloquent
 */
class PjapSubmission extends Model
{
    use HasPublicUlid;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_FAILED = 'failed';

    /**
     * Status yang dianggap sudah terkirim: pengiriman ulang tidak memanggil adapter lagi.
     *
     * @var list<string>
     */
    public const IDEMPOTENT_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_SUBMITTED,
        self::STATUS_ACCEPTED,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'coretax_export_batch_id',
        'driver',
        'idempotency_key',
        'status',
        'external_reference',
        'response_code',
        'response_summary',
        'submitted_by_user_id',
        'submitted_at',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CoretaxExportBatch::class, 'coretax_export_batch_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'coretax_export_batch_id' => 'integer',
            'submitted_by_user_id' => 'integer',
            'submitted_at' => 'datetime',
        ];
    }
}
