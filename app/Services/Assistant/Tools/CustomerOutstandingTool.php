<?php

namespace App\Services\Assistant\Tools;

/**
 * Tool F1: ringkasan piutang (AR outstanding) per customer.
 * Izin dan status mengikuti route/laporan ar-outstanding.
 */
final class CustomerOutstandingTool extends AbstractOutstandingTool
{
    public function name(): string
    {
        return 'customer_outstanding';
    }

    public function description(): string
    {
        return 'Summarize outstanding customer receivables (AR) per customer: document count, '
            . 'total outstanding, overdue amount, and currency. Optionally filter by branch or customer name.';
    }

    public function permissionsAny(): array
    {
        return ['ar_outstanding_report'];
    }

    protected function documentTable(): string
    {
        return 'customer_invoices';
    }

    protected function partnerForeignKey(): string
    {
        return 'customer_id';
    }

    protected function partnerTable(): string
    {
        return 'customers';
    }

    protected function outstandingStatuses(): array
    {
        return ['sent', 'partially_paid', 'overdue'];
    }

    protected function countKey(): string
    {
        return 'invoice_count';
    }
}
