<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use App\Models\Concerns\LogsFinancialActivity;
use App\Observers\TaxRuleObserver;
use Database\Factories\TaxRuleFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Aturan pajak bertanggal efektif (blueprint T1A §2 & §3.2-B).
 * Tarif, faktor DPP, dan akun GL dibaca dari baris ini, tidak dari konstanta kode.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property int $tax_group_id
 * @property string $code
 * @property string $name
 * @property string $tax_type
 * @property string|null $tax_object_code
 * @property string $rate_percent
 * @property string $dpp_basis_type
 * @property string $dpp_multiplier
 * @property array<string, mixed>|null $calculation_formula
 * @property bool $is_inclusive
 * @property bool $is_withholding
 * @property bool $is_creditable
 * @property int $account_id
 * @property Carbon $effective_from
 * @property Carbon|null $effective_to
 * @property bool $is_active
 * @property Carbon|null $consultant_approved_at
 * @property string|null $consultant_approved_by_name
 * @property string|null $consultant_license_ref
 * @property string|null $u6_verification_notes
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company|null $company
 * @property-read TaxGroup $taxGroup
 * @property-read Account $account
 *
 * @method static \Database\Factories\TaxRuleFactory factory($count = null, $state = [])
 * @method static Builder<static>|TaxRule active()
 * @method static Builder<static>|TaxRule effectiveOn(\DateTimeInterface|string $date)
 * @method static Builder<static>|TaxRule newModelQuery()
 * @method static Builder<static>|TaxRule newQuery()
 * @method static Builder<static>|TaxRule query()
 *
 * @mixin \Eloquent
 */
#[ObservedBy(TaxRuleObserver::class)]
class TaxRule extends Model
{
    /** @use HasFactory<TaxRuleFactory> */
    use HasFactory, HasPublicUlid, LogsFinancialActivity;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'tax_group_id',
        'code',
        'name',
        'tax_type',
        'tax_object_code',
        'rate_percent',
        'dpp_basis_type',
        'dpp_multiplier',
        'calculation_formula',
        'is_inclusive',
        'is_withholding',
        'is_creditable',
        'account_id',
        'effective_from',
        'effective_to',
        'is_active',
        'consultant_approved_at',
        'consultant_approved_by_name',
        'consultant_license_ref',
        'u6_verification_notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'tax_group_id' => 'integer',
        'account_id' => 'integer',
        'rate_percent' => 'decimal:4',
        'dpp_multiplier' => 'decimal:8',
        'calculation_formula' => 'array',
        'is_inclusive' => 'boolean',
        'is_withholding' => 'boolean',
        'is_creditable' => 'boolean',
        'effective_from' => 'date',
        'effective_to' => 'date',
        'is_active' => 'boolean',
        'consultant_approved_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function taxGroup(): BelongsTo
    {
        return $this->belongsTo(TaxGroup::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @param  Builder<TaxRule>  $query
     * @return Builder<TaxRule>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Aturan yang berlaku pada tanggal (tax point) yang diberikan, rentang inklusif.
     *
     * @param  Builder<TaxRule>  $query
     * @return Builder<TaxRule>
     */
    public function scopeEffectiveOn(Builder $query, DateTimeInterface|string $date): Builder
    {
        $day = Carbon::parse($date)->toDateString();

        return $query
            ->where($query->qualifyColumn('effective_from'), '<=', $day)
            ->where(function (Builder $inner) use ($query, $day): void {
                $inner->whereNull($query->qualifyColumn('effective_to'))
                    ->orWhere($query->qualifyColumn('effective_to'), '>=', $day);
            });
    }

    /**
     * Gerbang U6: aturan hanya sah untuk pelaporan produksi bila sudah disetujui konsultan.
     */
    public function isConsultantApproved(): bool
    {
        return $this->consultant_approved_at !== null;
    }
}
