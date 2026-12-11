<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Baris instruksi pembayaran massal AP (Bank Host-to-Host, T5B-PR10 #1302).
 *
 * Nominal disimpan sebagai decimal(18,2) dan diolah murni dengan BCMath.
 * Data penerima berasal dari payload maker karena master Supplier belum menyimpan
 * nomor rekening bank.
 *
 * @property int $id
 * @property int $ap_disbursement_batch_id
 * @property int $ap_payment_id
 * @property string $beneficiary_name
 * @property string|null $beneficiary_bank_code
 * @property string $beneficiary_account_number
 * @property string $amount
 * @property string|null $reference_note
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ApDisbursementBatch $batch
 * @property-read ApPayment $apPayment
 *
 * @mixin \Eloquent
 */
class ApDisbursementBatchItem extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'ap_disbursement_batch_id',
        'ap_payment_id',
        'beneficiary_name',
        'beneficiary_bank_code',
        'beneficiary_account_number',
        'amount',
        'reference_note',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'ap_disbursement_batch_id' => 'integer',
        'ap_payment_id' => 'integer',
        'amount' => 'decimal:2',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ApDisbursementBatch::class, 'ap_disbursement_batch_id');
    }

    public function apPayment(): BelongsTo
    {
        return $this->belongsTo(ApPayment::class);
    }
}
