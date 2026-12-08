<?php

namespace App\Jobs\Subscriptions;

use App\Actions\Subscriptions\RunSubscriptionBillingAction;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Batch penagihan langganan di antrean (T4A-PR2b, #1090). Stateless untuk Octane: hanya parameter skalar
 * yang diserialisasi. `WithoutOverlapping` mencegah dua batch berjalan bersamaan (faktur ganda ditahan juga
 * oleh kunci idempotensi, ini hanya menghindari kerja berulang).
 */
class RunSubscriptionBillingBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(
        public readonly string $asOfDate,
        public readonly ?int $branchId = null,
        public readonly ?int $userId = null,
        public readonly ?int $companyId = null,
    ) {}

    /**
     * @return list<WithoutOverlapping>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('subscription-billing-batch:' . ($this->branchId ?? 'all') . ($this->companyId !== null ? ':company-' . $this->companyId : '')))->dontRelease()->expireAfter(1800)];
    }

    public function handle(RunSubscriptionBillingAction $action): void
    {
        $action->execute($this->asOfDate, $this->branchId, $this->userId, companyId: $this->companyId);
    }
}
