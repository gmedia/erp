<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\ChangeSubscriptionPlanAction;
use App\Actions\Subscriptions\SaveCustomerSubscriptionAction;
use App\Actions\Subscriptions\TransitionCustomerSubscriptionAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\ChangeSubscriptionPlanRequest;
use App\Http\Requests\Subscriptions\ListCustomerSubscriptionsRequest;
use App\Http\Requests\Subscriptions\StoreCustomerSubscriptionRequest;
use App\Http\Requests\Subscriptions\SubscriptionActionRequest;
use App\Http\Requests\Subscriptions\UpdateCustomerSubscriptionRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionResource;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionPlan;
use App\Support\Company\CompanyQueryScope;
use App\Support\Database\TransactionRetrier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Langganan pelanggan: CRUD + siklus hidup (T4A-PR2a, #1079). URL publik memakai `ulid` (Rule 10).
 *
 * Langganan di luar cabang pengguna ber-scope dijawab 404 (anti-oracle) SEBELUM validasi/aksi.
 */
class CustomerSubscriptionController extends Controller
{
    use EnforcesBranchRecordScope, ResolvesBranchScope;
    use ResolvesCompanyScope;

    private const RELATIONS = ['customer:id,name', 'subscriptionPlan:id,ulid,code,name,billing_interval', 'branch:id,name'];

    public function index(ListCustomerSubscriptionsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $branchId = $this->resolveBranchScope(isset($validated['branch_id']) ? (int) $validated['branch_id'] : null);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $subscriptions = CustomerSubscription::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->with(self::RELATIONS)
            ->when($branchId !== null, fn ($query) => $query->where('branch_id', $branchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('subscription_number', 'like', $term)
                ->orWhereHas('customer', fn ($customer) => $customer->where('name', 'like', $term))))
            ->when(! empty($validated['status']), fn ($query) => $query->where('status', $validated['status']))
            ->when(! empty($validated['plan_id']), fn ($query) => $query->where('subscription_plan_id', (int) $validated['plan_id']))
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return CustomerSubscriptionResource::collection($subscriptions)->response();
    }

    public function show(CustomerSubscription $subscription): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($subscription->branch_id, $this->resolveBranchScope(null));

        return $this->present($subscription);
    }

    public function store(StoreCustomerSubscriptionRequest $request, SaveCustomerSubscriptionAction $action): JsonResponse
    {
        $subscription = $action->create($request->validated(), (int) $request->targetBranchId());

        return $this->present($subscription, 201);
    }

    public function update(
        UpdateCustomerSubscriptionRequest $request,
        CustomerSubscription $subscription,
        SaveCustomerSubscriptionAction $action,
    ): JsonResponse {
        return $this->present($action->update($subscription, $request->validated()));
    }

    public function destroy(SubscriptionActionRequest $request, CustomerSubscription $subscription): JsonResponse
    {
        TransactionRetrier::run(function () use ($subscription): void {
            $current = CustomerSubscription::query()->whereKey($subscription->id)->lockForUpdate()->firstOrFail();

            if ($current->status !== SaveCustomerSubscriptionAction::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'subscription.not_deletable', 'subscription.not_deletable');
            }

            if ($current->billingRecords()->exists()) {
                throw ApiErrorException::translated(422, 'subscription.has_billing_records', 'subscription.has_billing_records');
            }

            $current->delete();
        });

        return response()->json(null, 204);
    }

    public function activate(SubscriptionActionRequest $request, CustomerSubscription $subscription, TransitionCustomerSubscriptionAction $action): JsonResponse
    {
        return $this->present($action->execute($subscription, TransitionCustomerSubscriptionAction::ACTIVATE));
    }

    public function pause(SubscriptionActionRequest $request, CustomerSubscription $subscription, TransitionCustomerSubscriptionAction $action): JsonResponse
    {
        return $this->present($action->execute($subscription, TransitionCustomerSubscriptionAction::PAUSE));
    }

    public function resume(SubscriptionActionRequest $request, CustomerSubscription $subscription, TransitionCustomerSubscriptionAction $action): JsonResponse
    {
        return $this->present($action->execute($subscription, TransitionCustomerSubscriptionAction::RESUME));
    }

    public function cancel(SubscriptionActionRequest $request, CustomerSubscription $subscription, TransitionCustomerSubscriptionAction $action): JsonResponse
    {
        return $this->present($action->execute($subscription, TransitionCustomerSubscriptionAction::CANCEL));
    }

    public function changePlan(ChangeSubscriptionPlanRequest $request, CustomerSubscription $subscription, ChangeSubscriptionPlanAction $action): JsonResponse
    {
        $validated = $request->validated();
        $result = $action->execute(
            $subscription,
            $this->targetPlan($request, (int) $validated['subscription_plan_id']),
            isset($validated['quantity']) ? (string) $validated['quantity'] : null,
            (string) ($validated['effective_date'] ?? now()->toDateString()),
        );

        return (new CustomerSubscriptionResource($this->withRelations($result['subscription'])))
            ->additional(['change' => $result['preview']])
            ->response();
    }

    public function previewProration(ChangeSubscriptionPlanRequest $request, CustomerSubscription $subscription, ChangeSubscriptionPlanAction $action): JsonResponse
    {
        $validated = $request->validated();
        $subscription->load(['subscriptionPlan', 'customer']);

        $preview = $action->preview(
            $subscription,
            $this->targetPlan($request, (int) $validated['subscription_plan_id']),
            isset($validated['quantity']) ? (string) $validated['quantity'] : null,
            (string) ($validated['effective_date'] ?? now()->toDateString()),
        );

        return response()->json(['data' => $preview]);
    }

    protected function payloadReferences(): array
    {
        return [
            'subscription_plan_id' => SubscriptionPlan::class,
        ];
    }

    /**
     * Paket tujuan wajib milik perusahaan aktif (403 `company.scope_forbidden` untuk paket perusahaan lain);
     * paket legacy tanpa `company_id` dianggap milik perusahaan default.
     */
    private function targetPlan(Request $request, int $planId): SubscriptionPlan
    {
        $plan = SubscriptionPlan::query()->with('product')->findOrFail($planId);
        $planCompanyId = $plan->company_id !== null ? (int) $plan->company_id : app(CompanyScopeResolver::class)->defaultCompanyId();

        $this->abortUnlessCompanyInScope($request, $planCompanyId);

        return $plan;
    }

    private function present(CustomerSubscription $subscription, int $status = 200): JsonResponse
    {
        return (new CustomerSubscriptionResource($this->withRelations($subscription)))->response()->setStatusCode($status);
    }

    private function withRelations(CustomerSubscription $subscription): CustomerSubscription
    {
        return $subscription->load(self::RELATIONS)->loadCount('billingRecords');
    }
}
