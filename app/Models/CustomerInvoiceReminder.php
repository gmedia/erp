<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Riwayat pengingat tagihan otomatis (#2248). Satu baris per faktur, jatuh tempo, dan jenjang.
 *
 * Baris dibuat sebelum email dikirim. Bila proses mati di tengah jalan, baris tetap `sending` dan tidak dikirim ulang:
 * lebih baik satu pengingat terlewat daripada pelanggan menerima email yang sama dua kali.
 *
 * @property int $id
 * @property int $customer_invoice_id
 * @property Carbon $due_date
 * @property int $stage
 * @property int $days_overdue
 * @property numeric $amount_due
 * @property string $recipient_email
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustomerInvoice $customerInvoice
 *
 * @mixin \Eloquent
 */
class CustomerInvoiceReminder extends Model
{
    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'customer_invoice_id',
        'due_date',
        'stage',
        'days_overdue',
        'amount_due',
        'recipient_email',
        'status',
        'attempts',
        'sent_at',
    ];

    /**
     * @return BelongsTo<CustomerInvoice, $this>
     */
    public function customerInvoice(): BelongsTo
    {
        return $this->belongsTo(CustomerInvoice::class);
    }

    protected function casts(): array
    {
        return [
            'customer_invoice_id' => 'integer',
            'due_date' => 'date',
            'stage' => 'integer',
            'days_overdue' => 'integer',
            'amount_due' => 'decimal:2',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }
}
