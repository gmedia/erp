<?php

namespace App\Actions\Subscriptions;

use App\Models\Branch;
use App\Models\CustomerSubscription;
use App\Services\Subscriptions\SubscriptionBillingCalculator;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Menjalankan penagihan langganan jatuh tempo (T4A-PR2b, #1090): dipakai job antrean, command, dan API.
 *
 * Satu langganan buruk tidak menghentikan batch: kegagalan dicatat di `subscription_billing_records.error_message`
 * (rekaman periode tanpa faktur) lalu lanjut. `preview()` tidak menulis apa pun dan memakai kalkulator yang sama
 * dengan penerbit faktur.
 */
class RunSubscriptionBillingAction
{
    public function __construct(
        private readonly GenerateSubscriptionInvoiceAction $generate,
        private readonly SubscriptionBillingCalculator $calculator,
        private readonly SyncOverdueSubscriptionInvoicesAction $syncOverdue,
    ) {}

    /**
     * Langganan aktif/trial yang `next_billing_date <= asOfDate` dan tidak melewati `end_date`.
     *
     * @return Builder<CustomerSubscription>
     */
    public function dueQuery(string $asOfDate, ?int $branchId = null, ?int $companyId = null): Builder
    {
        return CustomerSubscription::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->whereIn('status', ['active', 'trial'])
            ->whereDate('next_billing_date', '<=', $asOfDate)
            ->where(fn (Builder $query) => $query->whereNull('end_date')->orWhereColumn('end_date', '>=', 'next_billing_date'))
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($companyId !== null, fn (Builder $query) => $query->whereIn('branch_id', Branch::query()->where('company_id', $companyId)->select('id')))
            ->orderBy('next_billing_date')
            ->orderBy('id');
    }

    /**
     * @return array{as_of_date: string, count: int, estimated_net: string, estimated_tax: string, estimated_total: string, items: list<array<string, mixed>>}
     */
    public function preview(string $asOfDate, ?int $branchId = null, ?int $companyId = null): array
    {
        $asOf = Carbon::parse($asOfDate)->toDateString();
        $items = [];
        $net = '0.00';
        $tax = '0.00';

        foreach ($this->dueQuery($asOf, $branchId, $companyId)->with(['subscriptionPlan', 'customer:id,name'])->get() as $subscription) {
            try {
                $quote = $this->calculator->quote($subscription);
            } catch (Throwable $exception) {
                $items[] = $this->previewRow($subscription, null, $exception->getMessage());

                continue;
            }

            if ($quote === null) {
                continue;
            }

            $net = bcadd($net, $quote['net_amount'], 2);
            $tax = bcadd($tax, $quote['tax_amount'], 2);
            $items[] = $this->previewRow($subscription, $quote, null);
        }

        return [
            'as_of_date' => $asOf,
            'count' => count($items),
            'estimated_net' => $net,
            'estimated_tax' => $tax,
            'estimated_total' => bcadd($net, $tax, 2),
            'items' => $items,
        ];
    }

    /**
     * @return array{as_of_date: string, processed: int, created: int, existing: int, failed: int, overdue_records: int, results: list<array<string, mixed>>}
     */
    public function execute(string $asOfDate, ?int $branchId = null, ?int $userId = null, bool $syncOverdue = true, ?int $companyId = null): array
    {
        $asOf = Carbon::parse($asOfDate)->toDateString();
        $summary = ['as_of_date' => $asOf, 'processed' => 0, 'created' => 0, 'existing' => 0, 'failed' => 0, 'overdue_records' => 0, 'results' => []];

        foreach ($this->dueQuery($asOf, $branchId, $companyId)->pluck('id') as $id) {
            $subscription = CustomerSubscription::query()->find($id);

            if ($subscription === null) {
                continue;
            }

            $summary['processed']++;
            $summary['results'][] = $this->billOne($subscription, $asOf, $userId, $summary);
        }

        if ($syncOverdue) {
            $summary['overdue_records'] = $this->syncOverdue->execute($asOf, $branchId, $companyId)['records'];
        }

        return $summary;
    }

    /**
     * Tagih satu langganan sampai `next_billing_date` melewati `asOfDate` (mengejar periode tertinggal),
     * dengan batas pengaman agar tidak berputar tanpa akhir.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>
     */
    private function billOne(CustomerSubscription $subscription, string $asOf, ?int $userId, array &$summary): array
    {
        $result = ['subscription_id' => $subscription->id, 'subscription_number' => $subscription->subscription_number, 'invoices' => [], 'error' => null];

        for ($guard = 0; $guard < 60; $guard++) {
            $subscription->refresh();

            if (! in_array($subscription->status, ['active', 'trial'], true) || $subscription->next_billing_date->toDateString() > $asOf) {
                break;
            }

            try {
                $outcome = $this->generate->execute($subscription, $userId);
            } catch (Throwable $exception) {
                $message = $this->messageOf($exception);
                $this->generate->recordFailure($subscription, $message);
                $summary['failed']++;
                $result['error'] = $message;

                break;
            }

            $summary[$outcome->created ? 'created' : 'existing']++;
            $result['invoices'][] = ['billing_record_id' => $outcome->record->id, 'created' => $outcome->created];

            if (! $outcome->created) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>|null  $quote
     * @return array<string, mixed>
     */
    private function previewRow(CustomerSubscription $subscription, ?array $quote, ?string $error): array
    {
        return [
            'customer_subscription_id' => $subscription->id,
            'ulid' => $subscription->ulid,
            'subscription_number' => $subscription->subscription_number,
            'customer_name' => $subscription->customer->name,
            'next_billing_date' => $subscription->next_billing_date->toDateString(),
            'billing_type' => $quote['billing_type'] ?? null,
            'period_start' => $quote['period_start'] ?? null,
            'period_end' => $quote['period_end'] ?? null,
            'net_amount' => $quote['net_amount'] ?? null,
            'tax_amount' => $quote['tax_amount'] ?? null,
            'total' => $quote['total'] ?? null,
            'error' => $error,
        ];
    }

    private function messageOf(Throwable $exception): string
    {
        if ($exception instanceof ValidationException) {
            return (string) collect($exception->errors())->flatten()->first();
        }

        return $exception->getMessage();
    }
}
