<?php

namespace App\Models;

use App\Casts\SafeEncryptedString;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Profil HR karyawan (T3A-PR1, #1035). PII disimpan terenkripsi (UU PDP).
 *
 * Kolom `*_encrypted` dan `*_hash` TIDAK PERNAH masuk activity_log dan disembunyikan dari
 * serialisasi. Plaintext hanya keluar lewat endpoint reveal yang diotorisasi.
 *
 * @property int $id
 * @property string $ulid
 * @property int $employee_id
 * @property int|null $company_id
 * @property string $ptkp_status
 * @property string $marital_status
 * @property int $dependents_count
 * @property string $tax_calculation_method
 * @property string $jkk_risk_group
 * @property bool $is_bpjs_kesehatan_enrolled
 * @property bool $is_bpjs_ketenagakerjaan_enrolled
 * @property string|null $bank_name
 * @property string|null $bank_branch
 * @property string|null $bank_account_holder
 * @property string|null $nik_encrypted
 * @property string|null $npwp_16_encrypted
 * @property string|null $bpjs_kesehatan_no_encrypted
 * @property string|null $bpjs_ketenagakerjaan_no_encrypted
 * @property string|null $bank_account_number_encrypted
 * @property string|null $nik_last4
 * @property string|null $npwp_16_last4
 * @property string|null $bpjs_kesehatan_no_last4
 * @property string|null $bpjs_ketenagakerjaan_no_last4
 * @property string|null $bank_account_number_last4
 * @property string|null $nik_hash
 * @property string|null $npwp_16_hash
 * @property string|null $bpjs_kesehatan_no_hash
 * @property string|null $bpjs_ketenagakerjaan_no_hash
 * @property string|null $bank_account_number_hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Employee $employee
 * @property-read Company|null $company
 *
 * @method static \Database\Factories\EmployeeHrProfileFactory factory($count = null, $state = [])
 * @method static \Illuminate\Database\Eloquent\Builder<static>|EmployeeHrProfile newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|EmployeeHrProfile newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|EmployeeHrProfile query()
 *
 * @mixin \Eloquent
 */
class EmployeeHrProfile extends Model
{
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    /** Kolom PII terenkripsi (ciphertext). */
    public const ENCRYPTED_FIELDS = [
        'nik_encrypted',
        'npwp_16_encrypted',
        'bpjs_kesehatan_no_encrypted',
        'bpjs_ketenagakerjaan_no_encrypted',
        'bank_account_number_encrypted',
    ];

    /** Blind index HMAC (untuk cek duplikasi). */
    public const HASH_FIELDS = [
        'nik_hash',
        'npwp_16_hash',
        'bpjs_kesehatan_no_hash',
        'bpjs_ketenagakerjaan_no_hash',
        'bank_account_number_hash',
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'employee_id',
        'company_id',
        'ptkp_status',
        'marital_status',
        'dependents_count',
        'tax_calculation_method',
        'jkk_risk_group',
        'is_bpjs_kesehatan_enrolled',
        'is_bpjs_ketenagakerjaan_enrolled',
        'bank_name',
        'bank_branch',
        'bank_account_holder',
        'nik_encrypted',
        'npwp_16_encrypted',
        'bpjs_kesehatan_no_encrypted',
        'bpjs_ketenagakerjaan_no_encrypted',
        'bank_account_number_encrypted',
        'nik_last4',
        'npwp_16_last4',
        'bpjs_kesehatan_no_last4',
        'bpjs_ketenagakerjaan_no_last4',
        'bank_account_number_last4',
        'nik_hash',
        'npwp_16_hash',
        'bpjs_kesehatan_no_hash',
        'bpjs_ketenagakerjaan_no_hash',
        'bank_account_number_hash',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'nik_encrypted',
        'npwp_16_encrypted',
        'bpjs_kesehatan_no_encrypted',
        'bpjs_ketenagakerjaan_no_encrypted',
        'bank_account_number_encrypted',
        'nik_hash',
        'npwp_16_hash',
        'bpjs_kesehatan_no_hash',
        'bpjs_ketenagakerjaan_no_hash',
        'bank_account_number_hash',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_bpjs_kesehatan_enrolled' => 'boolean',
        'is_bpjs_ketenagakerjaan_enrolled' => 'boolean',
        'dependents_count' => 'integer',
        'nik_encrypted' => SafeEncryptedString::class,
        'npwp_16_encrypted' => SafeEncryptedString::class,
        'bpjs_kesehatan_no_encrypted' => SafeEncryptedString::class,
        'bpjs_ketenagakerjaan_no_encrypted' => SafeEncryptedString::class,
        'bank_account_number_encrypted' => SafeEncryptedString::class,
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Mengecualikan SEMUA kolom PII (ciphertext dan hash) dari activity_log.
     *
     * @return list<string>
     */
    protected function auditExcludedAttributes(): array
    {
        return [
            ...self::defaultAuditExcludedAttributes(),
            ...self::ENCRYPTED_FIELDS,
            ...self::HASH_FIELDS,
        ];
    }
}
