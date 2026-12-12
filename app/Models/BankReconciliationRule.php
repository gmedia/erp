<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\BankReconciliationRuleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Aturan auto-match rekonsiliasi bank (T5B-PR9, #1301).
 *
 * `reference_pattern` dan `description_keyword` adalah pencocokan literal
 * case-insensitive (bukan regex), sehingga tidak ada risiko catastrophic
 * backtracking dari pola yang diisi pengguna.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int|null $bank_account_id
 * @property string $name
 * @property int $priority
 * @property bool $is_active
 * @property int $date_tolerance_days
 * @property string $amount_tolerance
 * @property string|null $reference_pattern
 * @property string|null $description_keyword
 * @property bool $auto_confirm_exact
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Account|null $bankAccount
 *
 * @mixin \Eloquent
 */
class BankReconciliationRule extends Model
{
    /** @use HasFactory<BankReconciliationRuleFactory> */
    use HasFactory;

    use HasPublicUlid;

    public const MIN_DATE_TOLERANCE_DAYS = 0;

    public const MAX_DATE_TOLERANCE_DAYS = 30;

    public const DEFAULT_PRIORITY = 100;

    public const DEFAULT_DATE_TOLERANCE_DAYS = 3;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'bank_account_id',
        'name',
        'priority',
        'is_active',
        'date_tolerance_days',
        'amount_tolerance',
        'reference_pattern',
        'description_keyword',
        'auto_confirm_exact',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'priority' => 'integer',
        'is_active' => 'boolean',
        'date_tolerance_days' => 'integer',
        'amount_tolerance' => 'decimal:2',
        'auto_confirm_exact' => 'boolean',
    ];

    /**
     * Aturan fallback bila perusahaan belum punya aturan aktif: pencocokan nominal
     * persis dengan toleransi tanggal bawaan, tanpa auto-confirm (selalu review).
     */
    public static function fallback(): self
    {
        return new self([
            'name' => 'Default exact match',
            'priority' => 1000,
            'is_active' => true,
            'date_tolerance_days' => self::DEFAULT_DATE_TOLERANCE_DAYS,
            'amount_tolerance' => '0.00',
            'reference_pattern' => null,
            'description_keyword' => null,
            'auto_confirm_exact' => false,
        ]);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }
}
