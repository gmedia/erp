<?php

namespace App\Actions\Subscriptions;

use App\Models\Branch;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionBillingRecord;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menandai tagihan langganan jatuh tempo belum lunas sebagai `overdue` dan langganan `active` menjadi `past_due`
 * (T4A-PR2b, #1090). Idempoten; dijalankan harian bersama `subscriptions:run-billing`.
 */
class SyncOverdueSubscriptionInvoicesAction
{
    /**
     * @return array{records: int, subscriptions: int}
     */
    public function execute(?string $asOfDate = null, ?int $branchId = null, ?int $companyId = null): array
    {
        $today = Carbon::parse($asOfDate ?? now()->toDateString())->toDateString();
        $records = 0;
        $subscriptions = 0;

        $due = SubscriptionBillingRecord::query()
            ->where('status', 'pending')
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when($companyId !== null, fn ($query) => $query->whereIn('branch_id', Branch::query()->where('company_id', $companyId)->select('id')))
            ->whereHas('customerInvoice', fn ($query) => $query
                ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
                ->whereDate('due_date', '<', $today))
            ->get();

        foreach ($due as $record) {
            DB::transaction(function () use ($record, &$records, &$subscriptions): void {
                $locked = SubscriptionBillingRecord::query()->whereKey($record->id)->lockForUpdate()->first();

                if ($locked === null || $locked->status !== 'pending') {
                    return;
                }

                $locked->forceFill(['status' => 'overdue'])->save();
                $records++;

                $subscription = CustomerSubscription::query()->whereKey($locked->customer_subscription_id)->lockForUpdate()->first();

                if ($subscription !== null && $subscription->status === 'active') {
                    $subscription->forceFill(['status' => 'past_due'])->save();
                    $subscriptions++;
                }
            });
        }

        return ['records' => $records, 'subscriptions' => $subscriptions];
    }
}
