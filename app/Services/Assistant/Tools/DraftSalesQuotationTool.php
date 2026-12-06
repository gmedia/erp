<?php

namespace App\Services\Assistant\Tools;

/**
 * Draft penawaran penjualan (prefill `/sales-quotations`). Pelanggan dibatasi cabang user;
 * hanya id dan nama yang masuk prefill. Tidak menulis apa pun.
 */
final class DraftSalesQuotationTool extends AbstractSalesDraftTool
{
    public function name(): string
    {
        return 'draft_sales_quotation';
    }

    public function permissionsAny(): array
    {
        return ['sales_quotation.create'];
    }

    protected function toolDescription(): string
    {
        return 'Prepare a sales quotation DRAFT (customer, validity date, items with prices) for the user to review and submit in the form.';
    }

    protected function itemsDescription(): string
    {
        return 'Items to quote (max 20).';
    }

    protected function dateArgument(): string
    {
        return 'valid_until';
    }

    protected function dateField(): string
    {
        return 'valid_until';
    }

    protected function dateLabel(): string
    {
        return 'Berlaku sampai';
    }

    protected function dateDescription(): string
    {
        return 'Quotation valid-until date, format Y-m-d.';
    }

    protected function invalidDateWarning(): string
    {
        return 'Tanggal berlaku tidak valid (format Y-m-d). Isi di formulir.';
    }

    protected function draftType(): string
    {
        return 'sales_quotation';
    }

    protected function targetRoute(): string
    {
        return '/sales-quotations';
    }

    protected function draftTitle(): string
    {
        return 'Draf penawaran penjualan';
    }
}
