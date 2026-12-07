<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\PreviewSubscriptionPlanPriceAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\ListSubscriptionPlansRequest;
use App\Http\Requests\Subscriptions\PreviewSubscriptionPlanPriceRequest;
use App\Http\Requests\Subscriptions\SaveSubscriptionPlanRequest;
use App\Http\Resources\Subscriptions\SubscriptionPlanResource;
use App\Models\Company;
use App\Models\SubscriptionPlan;
use Illuminate\Http\JsonResponse;

/**
 * Master paket langganan (T4A-PR1, #1075). URL publik memakai `ulid` (Rule 10).
 */
class SubscriptionPlanController extends Controller
{
    private const RELATIONS = ['product:id,name', 'currency:id,code', 'taxGroup:id,code,name', 'revenueAccount:id,code,name'];

    public function index(ListSubscriptionPlansRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $plans = SubscriptionPlan::query()
            ->with(self::RELATIONS)
            ->withCount('customerSubscriptions')
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('code', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->when(array_key_exists('is_active', $validated) && $validated['is_active'] !== null, fn ($query) => $query
                ->where('is_active', filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN)))
            ->when(! empty($validated['billing_cycle']), fn ($query) => $query
                ->where('billing_interval', $validated['billing_cycle']))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return SubscriptionPlanResource::collection($plans)->response();
    }

    public function show(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        return $this->present($subscriptionPlan);
    }

    public function store(SaveSubscriptionPlanRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['company_id'] = Company::query()->orderBy('id')->value('id');

        $plan = SubscriptionPlan::query()->create($validated);

        return $this->present($plan->refresh(), 201);
    }

    public function update(SaveSubscriptionPlanRequest $request, SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        $subscriptionPlan->update($request->validated());

        return $this->present($subscriptionPlan);
    }

    public function destroy(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        if ($subscriptionPlan->customerSubscriptions()->exists()) {
            return response()->json([
                'message' => __('subscription_plan.in_use'),
                'errors' => ['subscription_plan' => [__('subscription_plan.in_use')]],
            ], 422);
        }

        return $this->destroyModel($subscriptionPlan);
    }

    public function previewPrice(
        PreviewSubscriptionPlanPriceRequest $request,
        SubscriptionPlan $subscriptionPlan,
        PreviewSubscriptionPlanPriceAction $action,
    ): JsonResponse {
        $validated = $request->validated();

        $result = $action->execute(
            plan: $subscriptionPlan,
            customerId: isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
            quantity: (string) ($validated['quantity'] ?? '1'),
            effectiveDate: (string) ($validated['effective_date'] ?? now()->toDateString()),
        );

        return response()->json(['data' => $result]);
    }

    private function present(SubscriptionPlan $plan, int $status = 200): JsonResponse
    {
        $plan->load(self::RELATIONS)->loadCount('customerSubscriptions');

        return (new SubscriptionPlanResource($plan))->response()->setStatusCode($status);
    }
}
