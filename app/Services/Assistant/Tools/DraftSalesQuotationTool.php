<?php

namespace App\Services\Assistant\Tools;

/**
 * Draft penawaran penjualan (prefill `/sales-quotations`). Pelanggan dibatasi cabang user;
 * hanya id dan nama yang masuk prefill. Tidak menulis apa pun.
 */
final class DraftSalesQuotationTool extends AbstractSalesDraftTool
{
    protected function spec(): array
    {
        return [
            'name' => 'draft_sales_quotation',
            'permission' => 'sales_quotation.create',
            'tool_description' => 'Prepare a sales quotation DRAFT (customer, validity date, items with prices) for the user to review and submit in the form.',
            'items_description' => 'Items to quote (max 20).',
            'date_argument' => 'valid_until',
            'date_field' => 'valid_until',
            'date_label' => 'Berlaku sampai',
            'date_description' => 'Quotation valid-until date, format Y-m-d.',
            'invalid_date_warning' => 'Tanggal berlaku tidak valid (format Y-m-d). Isi di formulir.',
            'draft_type' => 'sales_quotation',
            'target_route' => '/sales-quotations',
            'draft_title' => 'Draf penawaran penjualan',
        ];
    }
}
