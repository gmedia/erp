<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Batch instruksi pembayaran massal AP ke bank (Bank Host-to-Host, T5B-PR10 #1302).
 *
 * Maker membuat batch dari ApPayment `confirmed` yang seragam (perusahaan, mata uang,
 * akun bank sumber), checker lain menyetujui (SoD), lalu batch diekspor menjadi berkas
 * instruksi bank. Berkas hanya disimpan di disk privat beserta checksum SHA-256 dan
 * diunduh lewat endpoint ber-otorisasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $batch_number
 * @property int $source_bank_account_id
 * @property string $export_driver
 * @property string $currency
 * @property int $payments_count
 * @property string $total_amount
 * @property string $status
 * @property string|null $file_path
 * @property string|null $file_sha256
 * @property int $prepared_by_user_id
 * @property int|null $approved_by_user_id
 * @property Carbon|null $approved_at
 * @property Carbon|null $exported_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ApDisbursementBatchItem> $items
 * @property-read int|null $items_count
 * @property-read Account $sourceBankAccount
 * @property-read User $preparedBy
 * @property-read User|null $approvedBy
 * @property-read Company $company
 *
 * @mixin \Eloquent
 */
class ApDisbursementBatch extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_EXPORTED = 'exported';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Status yang masih mengunci ApPayment agar tidak masuk batch lain.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [self::STATUS_DRAFT, self::STATUS_APPROVED, self::STATUS_EXPORTED];

    public const DRIVER_STANDARD_CORPORATE_CSV = 'standard_corporate_csv';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'batch_number',
        'source_bank_account_id',
        'export_driver',
        'currency',
        'payments_count',
        'total_amount',
        'status',
        'file_path',
        'file_sha256',
        'prepared_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'exported_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'source_bank_account_id' => 'integer',
        'payments_count' => 'integer',
        'total_amount' => 'decimal:2',
        'prepared_by_user_id' => 'integer',
        'approved_by_user_id' => 'integer',
        'approved_at' => 'datetime',
        'exported_at' => 'datetime',
    ];

    public function items(): HasMany
    {
        return $this->hasMany(ApDisbursementBatchItem::class);
    }

    public function sourceBankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'source_bank_account_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
