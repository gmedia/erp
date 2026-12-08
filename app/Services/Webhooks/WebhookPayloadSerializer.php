<?php

namespace App\Services\Webhooks;

use App\Support\Webhooks\WebhookEvents;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Serializer payload webhook non-PII (T4E-PR2, #1091).
 *
 * Hanya field pada daftar putih per event yang pernah keluar; TIDAK ADA `toArray()` model, sehingga
 * NIK/NPWP/telepon/email/alamat/rekening bank/gaji/data medis tidak mungkin bocor walau kolomnya
 * ditambahkan kemudian. Envelope: {event, delivery_id, timestamp, company_id, data}.
 */
class WebhookPayloadSerializer
{
    /**
     * Field aman per event. Nama pelanggan/alamat/kontak sengaja tidak ada; relasi hanya lewat id/nomor dokumen.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_FIELDS = [
        WebhookEvents::SALES_ORDER_CONFIRMED => [
            'ulid', 'order_number', 'status', 'order_date', 'currency', 'grand_total', 'customer_id', 'branch_id', 'confirmed_at',
        ],
        WebhookEvents::DELIVERY_ORDER_DISPATCHED => [
            'ulid', 'delivery_number', 'status', 'delivery_date', 'sales_order_id', 'warehouse_id', 'branch_id', 'dispatched_at',
        ],
        WebhookEvents::CUSTOMER_INVOICE_POSTED => [
            'invoice_number', 'status', 'invoice_date', 'due_date', 'currency', 'grand_total', 'amount_due', 'customer_id', 'branch_id', 'sales_order_id',
        ],
        WebhookEvents::CUSTOMER_INVOICE_PAID => [
            'invoice_number', 'status', 'invoice_date', 'due_date', 'currency', 'grand_total', 'amount_received', 'amount_due', 'customer_id', 'branch_id',
        ],
        WebhookEvents::SUBSCRIPTION_INVOICED => [
            'ulid', 'customer_subscription_id', 'customer_invoice_id', 'billing_period_start', 'billing_period_end', 'amount', 'tax_amount', 'total', 'status',
        ],
        WebhookEvents::PRODUCTION_ORDER_COMPLETED => [
            'ulid', 'order_number', 'status', 'product_id', 'quantity', 'quantity_completed', 'actual_end_date', 'branch_id',
        ],
        WebhookEvents::PROJECT_MILESTONE_BILLED => [
            'ulid', 'project_ulid', 'project_number', 'sales_order_id', 'sequence', 'amount', 'status', 'customer_invoice_id', 'branch_id',
        ],
        WebhookEvents::INTERCOMPANY_POSTED => [
            'entry_number', 'entry_date', 'status', 'journal_type', 'branch_id', 'transaction_number', 'transaction_type', 'amount',
        ],
        WebhookEvents::WEBHOOK_PING => ['message'],
    ];

    /**
     * Ambil hanya field daftar-putih event dari model/array; nilai non-skalar dibuang.
     *
     * @param  Model|array<string, mixed>  $subject
     * @return array<string, scalar|null>
     */
    public function data(string $event, Model|array $subject): array
    {
        $data = [];

        foreach (self::ALLOWED_FIELDS[$event] ?? [] as $field) {
            $value = $subject instanceof Model ? $subject->getAttribute($field) : ($subject[$field] ?? null);

            if ($value instanceof DateTimeInterface) {
                $value = $value->format(DATE_ATOM);
            }

            if ($value !== null && ! is_scalar($value)) {
                continue;
            }

            if ($subject instanceof Model ? $subject->offsetExists($field) : array_key_exists($field, $subject)) {
                $data[$field] = $value;
            }
        }

        return $data;
    }

    /**
     * @param  array<string, scalar|null>  $data  hasil {@see data()}
     * @return array{event: string, delivery_id: string, timestamp: int, company_id: int, data: array<string, scalar|null>}
     */
    public function envelope(string $event, string $deliveryUlid, int $companyId, array $data, int $timestamp): array
    {
        return [
            'event' => $event,
            'delivery_id' => $deliveryUlid,
            'timestamp' => $timestamp,
            'company_id' => $companyId,
            'data' => $data,
        ];
    }

    /**
     * Badan JSON kanonik yang ditandatangani & dikirim (byte yang sama untuk keduanya).
     *
     * @param  array<string, mixed>  $envelope
     */
    public function body(array $envelope): string
    {
        return json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
