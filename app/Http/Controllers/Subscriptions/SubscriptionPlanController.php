<?php

namespace App\Http\Controllers\Subscriptions;

use App\Actions\Subscriptions\PreviewSubscriptionPlanPriceAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Subscriptions\ListSubscriptionPlansRequest;
use App\Http\Requests\Subscriptions\PreviewSubscriptionPlanPriceRequest;
use App\Http\Requests\Subscriptions\SaveSubscriptionPlanRequest;
use App\Http\Resources\Subscriptions\SubscriptionPlanResource;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SubscriptionPlan;
use App\Models\TaxGroup;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Master paket langganan (T4A-PR1, #1075). URL publik memakai `ulid` (Rule 10).
 */
class SubscriptionPlanController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    private const RELATIONS = ['product:id,name', 'currency:id,code', 'taxGroup:id,code,name', 'revenueAccount:id,code,name'];

    public function index(ListSubscriptionPlansRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $plans = SubscriptionPlan::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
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
        $this->stampActiveCompany($request, $validated);

        try {
            $plan = SubscriptionPlan::query()->create($validated);
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateCodeException();
        }

        return $this->present($plan->refresh(), 201);
    }

    public function update(SaveSubscriptionPlanRequest $request, SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        try {
            $subscriptionPlan->update($request->validated());
        } catch (UniqueConstraintViolationException) {
            throw $this->duplicateCodeException();
        }

        return $this->present($subscriptionPlan);
    }

    public function destroy(SubscriptionPlan $subscriptionPlan): JsonResponse
    {
        try {
            return DB::transaction(function () use ($subscriptionPlan): JsonResponse {
                $locked = SubscriptionPlan::query()->whereKey($subscriptionPlan->id)->lockForUpdate()->first();

                if ($locked === null) {
                    return $this->destroyModel($subscriptionPlan);
                }

                if ($locked->customerSubscriptions()->exists()) {
                    return $this->inUseResponse();
                }

                return $this->destroyModel($locked);
            });
        } catch (QueryException $e) {
            // FK restrictOnDelete: langganan dibuat setelah cek (SQLSTATE 23000, errno 1451).
            if ((string) $e->getCode() === '23000' && (int) ($e->errorInfo[1] ?? 0) === 1451) {
                return $this->inUseResponse();
            }

            throw $e;
        }
    }

    public function previewPrice(
        PreviewSubscriptionPlanPriceRequest $request,
        SubscriptionPlan $subscriptionPlan,
        PreviewSubscriptionPlanPriceAction $action,
    ): JsonResponse {
        // Middleware hanya memeriksa payload tulis; di endpoint baca ini pelanggan datang dari query.
        $this->ensurePayloadInCompanyScope($request, $request->all());

        $validated = $request->validated();

        $result = $action->execute(
            plan: $subscriptionPlan,
            customerId: isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
            quantity: (string) ($validated['quantity'] ?? '1'),
            effectiveDate: (string) ($validated['effective_date'] ?? now()->toDateString()),
            scopedBranchId: $this->resolveBranchScope(null),
        );

        return response()->json(['data' => $result]);
    }

    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'product_id' => Product::class,
            'tax_group_id' => TaxGroup::class,
        ];
    }

    private function inUseResponse(): JsonResponse
    {
        return response()->json([
            'message' => __('subscription_plan.in_use'),
            'errors' => ['subscription_plan' => [__('subscription_plan.in_use')]],
        ], 422);
    }

    private function duplicateCodeException(): ValidationException
    {
        return ValidationException::withMessages([
            'code' => [__('subscription_plan.code_duplicate')],
        ]);
    }

    private function present(SubscriptionPlan $plan, int $status = 200): JsonResponse
    {
        $plan->load(self::RELATIONS)->loadCount('customerSubscriptions');

        return (new SubscriptionPlanResource($plan))->response()->setStatusCode($status);
    }
}
