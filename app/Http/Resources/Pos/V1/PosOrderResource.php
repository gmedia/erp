<?php

namespace App\Http\Resources\Pos\V1;

use App\Models\PosOrder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Representasi pesanan POS native (T6C-POS-PR7, #1256). URL publik memakai `ulid`; nominal string desimal.
 *
 * @mixin PosOrder
 */
class PosOrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'order_number' => $this->order_number,
            'client_ref_id' => $this->client_ref_id,
            'client_idempotency_key' => $this->client_idempotency_key,
            'pos_terminal_id' => $this->pos_terminal_id,
            'pos_shift_id' => $this->pos_shift_id,
            'warehouse_id' => $this->warehouse_id,
            'customer_id' => $this->customer_id,
            'tax_treatment' => $this->tax_treatment,
            'counterparty_name' => $this->counterparty_name,
            'status' => $this->status,
            'stock_reconciliation_status' => $this->stock_reconciliation_status,
            'currency' => $this->currency,
            'subtotal' => (string) $this->subtotal,
            'discount_amount' => (string) $this->discount_amount,
            'dpp_amount' => (string) $this->dpp_amount,
            'tax_amount' => (string) $this->tax_amount,
            'rounding_amount' => (string) $this->rounding_amount,
            'grand_total' => (string) $this->grand_total,
            'paid_total' => (string) $this->paid_total,
            'change_amount' => (string) $this->change_amount,
            'cogs_total' => (string) $this->cogs_total,
            'transacted_at' => $this->transacted_at->toIso8601String(),
            'effective_posting_date' => $this->effective_posting_date->format('Y-m-d'),
            'tax_period_year' => $this->tax_period_year,
            'tax_period_month' => $this->tax_period_month,
            'sales_journal_entry_id' => $this->sales_journal_entry_id,
            'cogs_journal_entry_id' => $this->cogs_journal_entry_id,
            'notes' => $this->notes,
            'items' => $this->whenLoaded('items', fn (): array => $this->items->map(fn ($item): array => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'unit_id' => $item->unit_id,
                'quantity' => (string) $item->quantity,
                'allocated_quantity' => (string) $item->allocated_quantity,
                'unit_price' => (string) $item->unit_price,
                'discount_amount' => (string) $item->discount_amount,
                'tax_rule_id' => $item->tax_rule_id,
                'dpp_multiplier_snapshot' => $item->dpp_multiplier_snapshot !== null
                    ? (string) $item->dpp_multiplier_snapshot
                    : null,
                'dpp_amount' => (string) $item->dpp_amount,
                'tax_amount' => (string) $item->tax_amount,
                'line_total' => (string) $item->line_total,
                'unit_cost_snapshot' => (string) $item->unit_cost_snapshot,
                'scanned_serial_numbers' => $item->scanned_serial_numbers,
                'lot_reconciliation_status' => $item->lot_reconciliation_status,
                'product_name' => $item->relationLoaded('product') ? $item->product->name : null,
            ])->all()),
            'payments' => PosPaymentResource::collection($this->whenLoaded('payments')),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
