<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Komponen gaji: pendapatan, potongan, atau benefit in kind (T3A-PR4, #1037).
 *
 * @property int $id
 * @property string $ulid
 * @property string $code
 * @property string $name
 * @property string $type earning|deduction|benefit_in_kind
 * @property bool $is_taxable
 * @property bool $is_bpjs_kesehatan_base
 * @property bool $is_bpjs_ketenagakerjaan_base
 * @property bool $is_fixed_allowance
 * @property string $calculation_type fixed|overtime|prorated|manual
 * @property int|null $gl_account_id
 * @property int $sort_order
 * @property bool $is_active
 *
 * @mixin \Eloquent
 */
class PayrollComponent extends Model
{
    use HasFactory, HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'code',
        'name',
        'type',
        'is_taxable',
        'is_bpjs_kesehatan_base',
        'is_bpjs_ketenagakerjaan_base',
        'is_fixed_allowance',
        'calculation_type',
        'gl_account_id',
        'sort_order',
        'is_active',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'is_taxable' => 'boolean',
        'is_bpjs_kesehatan_base' => 'boolean',
        'is_bpjs_ketenagakerjaan_base' => 'boolean',
        'is_fixed_allowance' => 'boolean',
        'gl_account_id' => 'integer',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * @return BelongsTo<Account, $this>
     */
    public function glAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'gl_account_id');
    }
}
