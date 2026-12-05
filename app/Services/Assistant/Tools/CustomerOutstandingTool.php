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

    protected function source(): array
    {
        return [
            'document_table' => 'customer_invoices',
            'partner_key' => 'customer_id',
            'partner_table' => 'customers',
            'statuses' => ['sent', 'partially_paid', 'overdue'],
            'count_key' => 'invoice_count',
        ];
    }
}
