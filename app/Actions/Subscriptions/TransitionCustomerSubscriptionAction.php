<?php

namespace App\Actions\Subscriptions;

use App\Exceptions\ApiErrorException;
use App\Models\CustomerSubscription;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Transisi siklus hidup langganan (T4A-PR2a, #1079): activate, pause, resume, cancel.
 *
 * Status dibaca ulang dengan `lockForUpdate()` di dalam transaksi; transisi di luar peta ditolak
 * 422 `subscription.invalid_transition`.
 *
 *   draft | trial -> active (activate)     active -> paused (pause)     paused -> active (resume)
 *   draft | trial | active | paused | past_due -> cancelled (cancel)
 */
class TransitionCustomerSubscriptionAction
{
    public const ACTIVATE = 'activate';

    public const PAUSE = 'pause';

    public const RESUME = 'resume';

    public const CANCEL = 'cancel';

    /** @var array<string, array{from: list<string>, to: string}> */
    private const TRANSITIONS = [
        self::ACTIVATE => ['from' => ['draft', 'trial'], 'to' => 'active'],
        self::PAUSE => ['from' => ['active'], 'to' => 'paused'],
        self::RESUME => ['from' => ['paused'], 'to' => 'active'],
        self::CANCEL => ['from' => ['draft', 'trial', 'active', 'paused', 'past_due'], 'to' => 'cancelled'],
    ];

    public function execute(CustomerSubscription $subscription, string $transition): CustomerSubscription
    {
        $rule = self::TRANSITIONS[$transition];

        return TransactionRetrier::run(function () use ($subscription, $rule): CustomerSubscription {
            $current = CustomerSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if (! in_array($current->status, $rule['from'], true)) {
                throw ApiErrorException::translated(422, 'subscription.invalid_transition', 'subscription.invalid_transition');
            }

            $current->status = $rule['to'];

            match ($rule['to']) {
                'paused' => $current->paused_at = Carbon::now(),
                'cancelled' => $this->markCancelled($current),
                default => $current->paused_at = null,
            };

            $current->save();

            return $current->refresh();
        }, 'concurrency.conflict');
    }

    private function markCancelled(CustomerSubscription $subscription): void
    {
        $today = Carbon::today();

        $subscription->cancelled_at = Carbon::now();
        $subscription->end_date ??= $today->lessThan($subscription->start_date) ? $subscription->start_date : $today;
    }
}
