<?php

namespace App\Services\Assistant\Tools;

/**
 * Draft pesanan penjualan (prefill `/sales-orders`). Pelanggan dibatasi cabang user;
 * hanya id dan nama yang masuk prefill. Tidak menulis apa pun.
 */
final class DraftSalesOrderTool extends AbstractSalesDraftTool
{
    public function name(): string
    {
        return 'draft_sales_order';
    }

    public function permissionsAny(): array
    {
        return ['sales_order.create'];
    }

    protected function toolDescription(): string
    {
        return 'Prepare a sales order DRAFT (customer, delivery date, items with prices) for the user to review and submit in the form.';
    }

    protected function itemsDescription(): string
    {
        return 'Items to order (max 20).';
    }

    protected function dateArgument(): string
    {
        return 'delivery_date';
    }

    protected function dateField(): string
    {
        return 'expected_delivery_date';
    }

    protected function dateLabel(): string
    {
        return 'Pengiriman';
    }

    protected function dateDescription(): string
    {
        return 'Expected delivery date, format Y-m-d.';
    }

    protected function invalidDateWarning(): string
    {
        return 'Tanggal pengiriman tidak valid (format Y-m-d). Isi di formulir.';
    }

    protected function draftType(): string
    {
        return 'sales_order';
    }

    protected function targetRoute(): string
    {
        return '/sales-orders';
    }

    protected function draftTitle(): string
    {
        return 'Draf pesanan penjualan';
    }
}
