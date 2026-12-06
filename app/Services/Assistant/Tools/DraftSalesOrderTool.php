<?php

namespace App\Services\Assistant\Tools;

/**
 * Draft pesanan penjualan (prefill `/sales-orders`). Pelanggan dibatasi cabang user;
 * hanya id dan nama yang masuk prefill. Tidak menulis apa pun.
 */
final class DraftSalesOrderTool extends AbstractSalesDraftTool
{
    protected function spec(): array
    {
        return [
            'name' => 'draft_sales_order',
            'permission' => 'sales_order.create',
            'tool_description' => 'Prepare a sales order DRAFT (customer, delivery date, items with prices) for the user to review and submit in the form.',
            'items_description' => 'Items to order (max 20).',
            'date_argument' => 'delivery_date',
            'date_field' => 'expected_delivery_date',
            'date_label' => 'Pengiriman',
            'date_description' => 'Expected delivery date, format Y-m-d.',
            'invalid_date_warning' => 'Tanggal pengiriman tidak valid (format Y-m-d). Isi di formulir.',
            'draft_type' => 'sales_order',
            'target_route' => '/sales-orders',
            'draft_title' => 'Draf pesanan penjualan',
        ];
    }
}
