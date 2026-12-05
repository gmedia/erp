<?php

namespace App\Services\Assistant\Tools;

/**
 * Tool F1: ringkasan utang (AP outstanding) per supplier.
 * Izin dan status mengikuti route/laporan ap-outstanding.
 */
final class SupplierOutstandingTool extends AbstractOutstandingTool
{
    public function name(): string
    {
        return 'supplier_outstanding';
    }

    public function description(): string
    {
        return 'Summarize outstanding supplier payables (AP) per supplier: bill count, '
            . 'total outstanding, overdue amount, and currency. Optionally filter by branch or supplier name.';
    }

    public function permissionsAny(): array
    {
        return ['ap_outstanding_report'];
    }

    protected function documentTable(): string
    {
        return 'supplier_bills';
    }

    protected function partnerForeignKey(): string
    {
        return 'supplier_id';
    }

    protected function partnerTable(): string
    {
        return 'suppliers';
    }

    protected function outstandingStatuses(): array
    {
        return ['confirmed', 'partially_paid', 'overdue'];
    }

    protected function countKey(): string
    {
        return 'bill_count';
    }
}
