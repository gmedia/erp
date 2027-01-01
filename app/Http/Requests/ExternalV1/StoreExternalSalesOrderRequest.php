<?php

namespace App\Http\Requests\ExternalV1;

use App\Http\Requests\AuthorizedFormRequest;

/**
 * Payload pembuatan pesanan penjualan draft API eksternal v1 (Issue #2306).
 *
 * Validasi bentuk saja; resolusi pelanggan/produk, cakupan perusahaan/cabang, dan anti-oracle
 * ditangani controller. Endpoint ini hanya membuat draft dan tidak pernah mengonfirmasi/memposting.
 */
class StoreExternalSalesOrderRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['sometimes', 'nullable', 'integer'],
            'branch_id' => ['sometimes', 'nullable', 'integer'],
            'customer_ulid' => ['required_without:customer_code', 'nullable', 'string', 'max:26'],
            'customer_code' => ['required_without:customer_ulid', 'nullable', 'string', 'max:64'],
            'order_date' => ['sometimes', 'date'],
            'expected_delivery_date' => ['sometimes', 'nullable', 'date'],
            'currency' => ['sometimes', 'string', 'in:IDR'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_code' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,2', 'max:999999999999.99'],
            'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'decimal:0,2', 'max:9999999999999.99'],
            'items.*.discount_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'items.*.description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
