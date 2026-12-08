<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\GenerateSubscriptionInvoiceAction;
use App\Actions\Subscriptions\RecognizeDeferredSubscriptionRevenueAction;
use App\Actions\Subscriptions\RunSubscriptionBillingAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\ListSubscriptionBillingRecordsRequest;
use App\Http\Requests\Subscriptions\ListSubscriptionRevenueSchedulesRequest;
use App\Http\Requests\Subscriptions\SubscriptionBillingRecordActionRequest;
use App\Http\Requests\Subscriptions\SubscriptionBillingRunRequest;
use App\Http\Resources\Subscriptions\SubscriptionBillingRecordResource;
use App\Http\Resources\Subscriptions\SubscriptionRevenueScheduleResource;
use App\Jobs\Subscriptions\RunSubscriptionBillingBatchJob;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionRevenueSchedule;
use App\Services\Subscriptions\SubscriptionMrrCalculator;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Penagihan langganan berulang: daftar catatan, pratinjau/eksekusi batch, retry, jadwal & pengakuan pendapatan
 * ditangguhkan (T4A-PR2b, #1090). URL publik memakai `ulid` (Rule 10). Semua jalur dibatasi cabang pengguna.
 */
class SubscriptionBillingRunController extends Controller
{
    use ResolvesCompanyScope;

    public function indexRecords(ListSubscriptionBillingRecordsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        [$companyId, $branchId] = $this->scopeOf($request, $validated);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $records = SubscriptionBillingRecord::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->with(['customerSubscription:id,ulid,subscription_number,customer_id', 'customerSubscription.customer:id,name', 'customerInvoice:id,invoice_number,status,journal_entry_id'])
            ->tap(fn (Builder $query) => $this->scopeQuery($query, $companyId, $branchId))
            ->when(! empty($validated['status']), fn (Builder $query) => $this->applyStatusFilter($query, (string) $validated['status']))
            ->when(! empty($validated['customer_subscription_id']), fn (Builder $query) => $query->where('customer_subscription_id', (int) $validated['customer_subscription_id']))
            ->when(($validated['billing_type'] ?? null) === 'prorated', fn (Builder $query) => $query->whereNotNull('prorated_amount'))
            ->when(($validated['billing_type'] ?? null) === 'recurring', fn (Builder $query) => $query->whereNull('prorated_amount'))
            ->when(! empty($validated['date_from']), fn (Builder $query) => $query->whereDate('billing_period_start', '>=', $validated['date_from']))
            ->when(! empty($validated['date_to']), fn (Builder $query) => $query->whereDate('billing_period_start', '<=', $validated['date_to']))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereHas('customerSubscription', fn (Builder $sub) => $sub
                    ->where('subscription_number', 'like', $term)
                    ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', $term)))
                ->orWhereHas('customerInvoice', fn (Builder $invoice) => $invoice->where('invoice_number', 'like', $term))))
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return SubscriptionBillingRecordResource::collection($records)->response();
    }

    /**
     * Ringkasan analitik: MRR/ARR per mata uang, jumlah per status, churn, dan tagihan bermasalah (BCMath murni).
     */
    public function summary(SubscriptionBillingRunRequest $request, SubscriptionMrrCalculator $calculator): JsonResponse
    {
        $validated = $request->validated();
        [$companyId, $branchId] = $this->scopeOf($request, $validated);

        return response()->json(['data' => $calculator->summarize($this->asOf($validated), $branchId, $companyId)]);
    }

    public function preview(SubscriptionBillingRunRequest $request, RunSubscriptionBillingAction $action): JsonResponse
    {
        $validated = $request->validated();
        [$companyId, $branchId] = $this->scopeOf($request, $validated);

        return response()->json(['data' => $action->preview($this->asOf($validated), $branchId, $companyId)]);
    }

    public function execute(SubscriptionBillingRunRequest $request, RunSubscriptionBillingAction $action): JsonResponse
    {
        $validated = $request->validated();
        [$companyId, $branchId] = $this->scopeOf($request, $validated);
        $asOf = $this->asOf($validated);

        if ((bool) ($validated['async'] ?? false)) {
            RunSubscriptionBillingBatchJob::dispatch($asOf, $branchId, Auth::id(), $companyId);

            return response()->json(['data' => ['queued' => true, 'as_of_date' => $asOf]], 202);
        }

        return response()->json(['data' => ['queued' => false, ...$action->execute($asOf, $branchId, Auth::id(), companyId: $companyId)]]);
    }

    public function retry(
        SubscriptionBillingRecordActionRequest $request,
        SubscriptionBillingRecord $billingRecord,
        GenerateSubscriptionInvoiceAction $generate,
    ): JsonResponse {
        $subscription = CustomerSubscription::query()->find($billingRecord->customer_subscription_id);

        $retryable = $billingRecord->customer_invoice_id === null
            && $subscription !== null
            && in_array($subscription->status, ['active', 'trial'], true)
            && $subscription->next_billing_date->toDateString() === $billingRecord->billing_period_start->toDateString();

        if (! $retryable) {
            throw ApiErrorException::translated(422, 'subscription_billing.not_retryable', 'subscription_billing.not_retryable');
        }

        try {
            $outcome = $generate->execute($subscription, Auth::id());
        } catch (Throwable $exception) {
            $generate->recordFailure($subscription, $exception instanceof ValidationException
                ? (string) collect($exception->errors())->flatten()->first()
                : $exception->getMessage());

            throw $exception;
        }

        $outcome->record->load(['customerSubscription.customer:id,name', 'customerInvoice:id,invoice_number,status,journal_entry_id']);

        return (new SubscriptionBillingRecordResource($outcome->record))->response();
    }

    public function indexSchedules(ListSubscriptionRevenueSchedulesRequest $request): JsonResponse
    {
        $validated = $request->validated();
        [$companyId, $branchId] = $this->scopeOf($request, $validated);

        $schedules = SubscriptionRevenueSchedule::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->with('customerSubscription:id,ulid,subscription_number')
            ->tap(fn (Builder $query) => $this->scopeQuery($query, $companyId, $branchId))
            ->when(! empty($validated['status']), fn (Builder $query) => $query->where('status', $validated['status']))
            ->when(! empty($validated['customer_subscription_id']), fn (Builder $query) => $query->where('customer_subscription_id', (int) $validated['customer_subscription_id']))
            ->when(! empty($validated['subscription_billing_record_id']), fn (Builder $query) => $query->where('subscription_billing_record_id', (int) $validated['subscription_billing_record_id']))
            ->when(! empty($validated['month_from']), fn (Builder $query) => $query->whereDate('recognition_month', '>=', $validated['month_from']))
            ->when(! empty($validated['month_to']), fn (Builder $query) => $query->whereDate('recognition_month', '<=', $validated['month_to']))
            ->orderBy('recognition_month')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return SubscriptionRevenueScheduleResource::collection($schedules)->response();
    }

    public function recognize(SubscriptionBillingRunRequest $request, RecognizeDeferredSubscriptionRevenueAction $action): JsonResponse
    {
        $validated = $request->validated();
        [$companyId, $branchId] = $this->scopeOf($request, $validated);

        return response()->json(['data' => $action->execute($this->asOf($validated), $branchId, Auth::id(), $companyId)]);
    }

    /**
     * Perusahaan aktif + cabang hasil resolusi (cabang wajib milik perusahaan itu, 403 bila tidak).
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: int, 1: int|null}
     */
    private function scopeOf(Request $request, array $validated): array
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            companyId: $companyId,
        );

        return [$companyId, $branchId];
    }

    /**
     * Cabang terpilih, atau seluruh cabang yang diizinkan user di perusahaan aktif (tanpa kebocoran lintas perusahaan).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function scopeQuery(Builder $query, int $companyId, ?int $branchId): void
    {
        $branchIds = $branchId !== null
            ? [$branchId]
            : app(BranchScopeResolver::class)->allowedBranchIds(Auth::user(), $companyId);

        $query->whereIn('branch_id', $branchIds);
    }

    /**
     * `failed` turunan dari `pending` tanpa faktur + pesan galat; `pending` murni mengecualikan yang gagal.
     *
     * @param  Builder<SubscriptionBillingRecord>  $query
     * @return Builder<SubscriptionBillingRecord>
     */
    private function applyStatusFilter(Builder $query, string $status): Builder
    {
        return match ($status) {
            'failed' => $query->where('status', 'pending')->whereNull('customer_invoice_id')->whereNotNull('error_message'),
            'pending' => $query->where('status', 'pending')->where(fn (Builder $inner) => $inner
                ->whereNotNull('customer_invoice_id')->orWhereNull('error_message')),
            default => $query->where('status', $status),
        };
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function asOf(array $validated): string
    {
        return (string) ($validated['as_of_date'] ?? now()->toDateString());
    }
}
