<?php

namespace App\Services\Assistant\Tools;

/**
 * Ringkasan umur piutang (AR) per cabang, dengan top pelanggan overdue.
 */
final class ArAgingSummaryTool extends AbstractAgingSummaryTool
{
    public function name(): string
    {
        return 'ar_aging_summary';
    }

    public function description(): string
    {
        return 'Summarize accounts receivable aging as of a date: outstanding totals, aging buckets, '
            . 'overdue share, and the top overdue customers. Scoped to the user\'s allowed branches. '
            . 'Returns status "mixed_currency" instead of totals when documents use several currencies.';
    }

    protected function side(): string
    {
        return 'ar';
    }

    protected function partnerKey(): string
    {
        return 'customer';
    }
}
