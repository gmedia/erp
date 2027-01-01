<?php

namespace App\Http\Controllers\ExternalV1\Concerns;

use App\Models\ApiKey;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Carbon\CarbonInterface;

/**
 * Mapper baris respons API eksternal v1 yang sama untuk endpoint baca dan tulis (Issue #2306).
 *
 * Selalu lewat {@see FieldAllowlistFilter}: tidak ada `toArray()` model dan tidak ada PII internal.
 */
trait FormatsExternalApiResponses
{
    /**
     * @return array<string, mixed>
     */
    private function productRow(ApiKey $apiKey, Product $product): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::PRODUCTS, [
            'code' => $product->code,
            'name' => $product->name,
            'type' => $product->type,
            'category_name' => data_get($product, 'category.name'),
            'unit_name' => data_get($product, 'unit.name'),
            'selling_price' => $product->selling_price,
            'cost' => $product->cost,
            'is_active' => $product->status === 'active',
            'updated_at' => $this->iso($product->updated_at),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function salesOrderRow(ApiKey $apiKey, SalesOrder $order): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::SALES_ORDERS, [
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'order_date' => $this->date($order->order_date),
            'delivery_date' => $this->date($order->expected_delivery_date),
            'status' => $order->status,
            'currency_code' => $order->currency,
            'subtotal' => $order->subtotal,
            'tax_amount' => $order->tax_amount,
            'total_amount' => $order->grand_total,
            'branch_name' => data_get($order, 'branch.name'),
            'updated_at' => $this->iso($order->updated_at),
        ]);
    }

    private function date(?CarbonInterface $value): ?string
    {
        return $value?->toDateString();
    }
}
