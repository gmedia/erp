<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Header satu kali impor mutasi bank (T5B-PR8, #1300).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $bank_reconciliation_id
 * @property int $bank_account_id
 * @property string $driver
 * @property string $file_path
 * @property string $original_filename
 * @property int $imported_rows_count
 * @property int $skipped_duplicates_count
 * @property string $total_debit
 * @property string $total_credit
 * @property int $imported_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read BankReconciliation $bankReconciliation
 * @property-read Account $bankAccount
 * @property-read User $importedBy
 * @property-read Collection<int, BankStatementLine> $lines
 *
 * @mixin \Eloquent
 */
class BankStatementImport extends Model
{
    use HasPublicUlid;

    public const DRIVER_STANDARD_CSV = 'standard_csv';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'bank_reconciliation_id',
        'bank_account_id',
        'driver',
        'file_path',
        'original_filename',
        'imported_rows_count',
        'skipped_duplicates_count',
        'total_debit',
        'total_credit',
        'imported_by_user_id',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'imported_rows_count' => 'integer',
        'skipped_duplicates_count' => 'integer',
        'total_debit' => 'decimal:2',
        'total_credit' => 'decimal:2',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function bankReconciliation(): BelongsTo
    {
        return $this->belongsTo(BankReconciliation::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'bank_account_id');
    }

    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by_user_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class);
    }
}
