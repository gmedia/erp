<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Pembayaran atas pesanan POS (T6C-POS-PR2, #1246). Nominal uang berupa string desimal (BCMath).
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property int $branch_id
 * @property int $pos_order_id
 * @property string $payment_method
 * @property string $amount
 * @property string $mdr_fee_amount
 * @property string $net_amount
 * @property int $target_account_id
 * @property int|null $payment_intent_id
 * @property string|null $external_reference
 * @property string $proof_status
 * @property string|null $proof_upload_path
 * @property Carbon $paid_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class PosPayment extends Model
{
    use HasPublicUlid;

    public const METHOD_CASH = 'cash';

    public const METHOD_QRIS_DYNAMIC = 'qris_dynamic';

    public const METHOD_QRIS_STATIC = 'qris_static';

    public const METHOD_CARD_EDC = 'card_edc';

    public const METHOD_BANK_TRANSFER = 'bank_transfer';

    public const PROOF_NOT_REQUIRED = 'not_required';

    public const PROOF_PENDING_UPLOAD = 'pending_upload';

    public const PROOF_UPLOADED = 'uploaded';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'branch_id',
        'pos_order_id',
        'payment_method',
        'amount',
        'mdr_fee_amount',
        'net_amount',
        'target_account_id',
        'payment_intent_id',
        'external_reference',
        'proof_status',
        'proof_upload_path',
        'paid_at',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function posOrder(): BelongsTo
    {
        return $this->belongsTo(PosOrder::class);
    }

    public function targetAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'target_account_id');
    }

    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'mdr_fee_amount' => 'decimal:2',
            'net_amount' => 'decimal:2',
            'paid_at' => 'datetime',
        ];
    }
}
