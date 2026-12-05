<?php

namespace App\Observers;

use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;

/**
 * Menjaga cache aturan pajak tetap sinkron di setiap jalur mutasi (controller, seeder, tinker).
 */
class TaxRuleObserver
{
    public function __construct(private readonly TaxRuleLookupService $lookup) {}

    public function saved(TaxRule $taxRule): void
    {
        $this->lookup->invalidateCache();
    }

    public function deleted(TaxRule $taxRule): void
    {
        $this->lookup->invalidateCache();
    }

    public function restored(TaxRule $taxRule): void
    {
        $this->lookup->invalidateCache();
    }
}
