<?php

namespace App\Services\Assistant\Tools;

/**
 * Ringkasan umur utang (AP) per cabang, dengan top pemasok overdue.
 */
final class ApAgingSummaryTool extends AbstractAgingSummaryTool
{
    public function name(): string
    {
        return 'ap_aging_summary';
    }

    public function description(): string
    {
        return 'Summarize accounts payable aging as of a date: outstanding totals, aging buckets, '
            . 'overdue share, and the top overdue suppliers. Scoped to the user\'s allowed branches. '
            . 'Returns status "mixed_currency" instead of totals when bills use several currencies.';
    }

    protected function side(): string
    {
        return 'ap';
    }

    protected function partnerKey(): string
    {
        return 'supplier';
    }
}
