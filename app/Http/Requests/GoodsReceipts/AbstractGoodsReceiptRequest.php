<?php

namespace App\Http\Requests\GoodsReceipts;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasRouteIgnoredUniqueRule;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Http\Requests\Concerns\ValidatesDocumentExchangeRate;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrderItem;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\Validator;

abstract class AbstractGoodsReceiptRequest extends AuthorizedFormRequest
{
    use HasRouteIgnoredUniqueRule;
    use HasSometimesArrayRules;
    use HasSupportedCurrencyRules;
    use ValidatesDocumentExchangeRate;

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $existing = $this->route('goodsReceipt');
                $this->validateDocumentExchangeRate(
                    $validator,
                    $existing instanceof GoodsReceipt ? $existing->currency : null,
                );

                $items = $this->input('items');

                if (! is_array($items)) {
                    return;
                }

                $purchaseOrderId = $this->input(
                    'purchase_order_id',
                    $existing instanceof GoodsReceipt ? $existing->purchase_order_id : null,
                );

                if (! $purchaseOrderId) {
                    return;
                }

                foreach ($items as $index => $item) {
                    $lineId = $item['purchase_order_item_id'] ?? null;

                    if ($lineId === null || $lineId === '') {
                        continue;
                    }

                    $belongs = PurchaseOrderItem::query()
                        ->whereKey($lineId)
                        ->where('purchase_order_id', $purchaseOrderId)
                        ->exists();

                    if (! $belongs) {
                        $validator->errors()->add(
                            "items.{$index}.purchase_order_item_id",
                            __('goods_receipt.po_item_mismatch'),
                        );
                    }
                }

                $this->validateAcceptedWithinReceived($validator, $items);
            },
        ];
    }

    public function rules(): array
    {
        return [
            'gr_number' => $this->withSometimes([
                'nullable',
                'string',
                'max:255',
                $this->grNumberUniqueRule(),
            ]),
            'purchase_order_id' => $this->withSometimes(['required', 'integer', 'exists:purchase_orders,id']),
            'warehouse_id' => $this->withSometimes(['required', 'integer', 'exists:warehouses,id']),
            'receipt_date' => $this->withSometimes(['required', 'date']),
            'supplier_delivery_note' => $this->withSometimes(['nullable', 'string', 'max:255']),
            'currency' => $this->withSometimes(['nullable', ...$this->supportedCurrencyRules()]),
            ...$this->documentExchangeRateRules(),
            'status' => $this->withSometimes(['required', 'string', 'in:draft,confirmed,cancelled']),
            'notes' => $this->withSometimes(['nullable', 'string']),
            'received_by' => $this->withSometimes(['nullable', 'integer', 'exists:employees,id']),

            'items' => $this->itemsRules(),
            'items.*.purchase_order_item_id' => $this->requiredIntegerItemRule('exists:purchase_order_items,id'),
            'items.*.product_id' => $this->requiredIntegerItemRule('exists:products,id'),
            'items.*.unit_id' => $this->requiredIntegerItemRule('exists:units,id'),
            // T5C1-PR3: bin opsional; cakupan gudang/perusahaan divalidasi di BinAllocationService (422).
            'items.*.warehouse_bin_id' => ['nullable', 'integer', 'min:1'],
            'items.*.auto_allocate_bin' => $this->withSometimes(['boolean']),
            'items.*.quantity_received' => [...$this->requiredNumericItemRule('gt:0'), 'regex:/^\d+(\.\d+)?$/'],
            'items.*.quantity_accepted' => [...$this->requiredNumericItemRule('min:0'), 'regex:/^\d+(\.\d+)?$/'],
            'items.*.quantity_rejected' => [...$this->nullableNumericItemRule('min:0'), 'regex:/^\d+(\.\d+)?$/'],
            'items.*.unit_price' => [...$this->requiredNumericItemRule('min:0'), 'regex:/^\d+(\.\d+)?$/'],
            'items.*.notes' => $this->nullableStringItemRule(),
        ];
    }

    protected function grNumberUniqueRule(): Unique
    {
        return $this->routeIgnoredUniqueRule('goods_receipts', 'gr_number', 'goodsReceipt');
    }

    abstract protected function usesSometimes(): bool;

    /**
     * Issue #436 butir 2: diterima yang sah = accepted + rejected, tidak boleh melebihi received.
     *
     * @param  array<int|string, mixed>  $items
     */
    private function validateAcceptedWithinReceived(Validator $validator, array $items): void
    {
        foreach ($items as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $received = $this->decimalString($item['quantity_received'] ?? null);
            $accepted = $this->decimalString($item['quantity_accepted'] ?? null);

            if ($received === null || $accepted === null) {
                continue;
            }

            $rejected = $this->decimalString($item['quantity_rejected'] ?? null) ?? '0';

            if (bccomp(bcadd($accepted, $rejected, 4), $received, 4) > 0) {
                $validator->errors()->add(
                    "items.{$index}.quantity_accepted",
                    __('goods_receipt.accepted_exceeds_received'),
                );
            }
        }
    }

    /**
     * Desimal eksak (menerima bilangan bulat/pecahan tanpa notasi ilmiah); null bila tidak valid.
     */
    private function decimalString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_scalar($value)) {
            return null;
        }

        $value = (string) $value;

        if (preg_match('/^\d+(\.\d+)?$/', $value) !== 1) {
            return null;
        }

        return bcadd($value, '0', 4);
    }
}
