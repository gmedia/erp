<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Terminal POS native (T6C-POS-PR1, #1244): konteks perusahaan/cabang/gudang dikunci dari baris ini.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int|null $default_bin_id
 * @property string $code
 * @property string $name
 * @property string|null $device_identity_hash
 * @property int $cash_drawer_account_id
 * @property int|null $default_walkin_customer_id
 * @property int|null $payment_gateway_config_id
 * @property bool $require_payment_proof
 * @property int $rounding_step
 * @property string|null $receipt_header
 * @property string|null $receipt_footer
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read Account $cashDrawerAccount
 * @property-read Customer|null $defaultWalkinCustomer
 * @property-read PaymentGatewayConfig|null $paymentGatewayConfig
 * @property-read Collection<int, PosShift> $shifts
 *
 * @mixin \Eloquent
 */
/**
 * Terminal POS native (T6C-POS-PR1, #1244): konteks perusahaan/cabang/gudang dikunci dari baris ini.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $warehouse_id
 * @property int|null $default_bin_id
 * @property string $code
 * @property string $name
 * @property string|null $device_identity_hash
 * @property int $cash_drawer_account_id
 * @property int|null $default_walkin_customer_id
 * @property int|null $payment_gateway_config_id
 * @property bool $require_payment_proof
 * @property int $rounding_step
 * @property string|null $receipt_header
 * @property string|null $receipt_footer
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read Branch $branch
 * @property-read Warehouse $warehouse
 * @property-read Account $cashDrawerAccount
 * @property-read Customer|null $defaultWalkinCustomer
 * @property-read PaymentGatewayConfig|null $paymentGatewayConfig
 * @property-read Collection<int, PosShift> $shifts
 */
class PosTerminal extends Model
{
    use HasPublicUlid;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'warehouse_id',
        'default_bin_id',
        'code',
        'name',
        'device_identity_hash',
        'cash_drawer_account_id',
        'default_walkin_customer_id',
        'payment_gateway_config_id',
        'require_payment_proof',
        'rounding_step',
        'receipt_header',
        'receipt_footer',
        'is_active',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return BelongsTo<Branch, $this>
     */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function cashDrawerAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'cash_drawer_account_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function defaultWalkinCustomer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'default_walkin_customer_id');
    }

    /**
     * @return BelongsTo<PaymentGatewayConfig, $this>
     */
    public function paymentGatewayConfig(): BelongsTo
    {
        return $this->belongsTo(PaymentGatewayConfig::class);
    }

    /**
     * @return HasMany<PosShift, $this>
     */
    public function shifts(): HasMany
    {
        return $this->hasMany(PosShift::class);
    }

    protected function casts(): array
    {
        return [
            'require_payment_proof' => 'boolean',
            'rounding_step' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
