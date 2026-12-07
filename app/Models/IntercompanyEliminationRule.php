<?php

namespace App\Models;

use App\Models\Concerns\BuildsAttributeCasts;
use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Aturan eliminasi antar perusahaan untuk laporan konsolidasi (T4D-PR4, #1093).
 *
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $rule_type
 * @property string $source_account_code
 * @property string $target_account_code
 * @property bool $is_active
 * @property string|null $notes
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class IntercompanyEliminationRule extends Model
{
    use BuildsAttributeCasts, HasPublicUlid, LogsFinancialActivity;

    /** @var list<string> */
    public const RULE_TYPES = ['receivable_payable', 'revenue_expense', 'unrealized_profit', 'investment_equity'];

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_active' => true,
    ];

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'rule_type',
        'source_account_code',
        'target_account_code',
        'is_active',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            ...$this->booleanCasts(['is_active']),
            ...$this->integerCasts(['created_by']),
        ];
    }
}
