<?php

namespace App\Http\Controllers\ExternalV1;

use App\Http\Controllers\Controller;
use App\Http\Controllers\ExternalV1\Concerns\ReadsExternalApiRequests;
use App\Http\Requests\ExternalV1\ExternalListRequest;
use App\Models\ApiKey;
use App\Models\CustomerSubscription;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Support\ApiKeys\ExternalOpenApiSchema;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Dedoc\Scramble\Attributes\IgnoreParam;
use Dedoc\Scramble\Attributes\Response as OpenApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoint baca API eksternal v1 untuk langganan, perintah produksi, dan proyek (T4E-PR3, #1122).
 *
 * Aturan sama dengan {@see ExternalApiController}: terlingkup ke `api_key.company_id` (dan `branch_id`
 * bila key terikat cabang; record cabang/perusahaan lain -> 404 seragam), identifier publik `ulid`,
 * keluaran hanya lewat {@see FieldAllowlistFilter} (tanpa nama/kontak pelanggan, catatan, deskripsi, atau `toArray()`).
 */
class ExternalOperationsApiController extends Controller
{
    use ReadsExternalApiRequests;

    #[OpenApiResponse(status: 200, description: 'Daftar langganan pelanggan yang dapat dilihat API key.', type: ExternalOpenApiSchema::SUBSCRIPTIONS_LIST)]
    #[IgnoreParam('product_code')]
    #[IgnoreParam('warehouse_code')]
    public function subscriptions(ExternalListRequest $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $paginator = $this->subscriptionQuery($apiKey)
            ->when($this->statusFilter($request), fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($this->search($request), fn (Builder $q, string $term) => $q->where('subscription_number', 'like', "%{$term}%"))
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->respond($paginator, fn (CustomerSubscription $s): array => $this->subscriptionRow($apiKey, $s));
    }

    #[OpenApiResponse(status: 200, description: 'Detail langganan pelanggan berdasarkan ULID.', type: ExternalOpenApiSchema::SUBSCRIPTIONS_DETAIL)]
    public function subscription(Request $request, string $ulid): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $subscription = $this->subscriptionQuery($apiKey)->where('ulid', strtolower($ulid))->first();

        return response()->json(['data' => $this->subscriptionRow($apiKey, $subscription ?? throw new NotFoundHttpException)]);
    }

    #[OpenApiResponse(status: 200, description: 'Daftar perintah produksi yang dapat dilihat API key.', type: ExternalOpenApiSchema::PRODUCTION_ORDERS_LIST)]
    #[IgnoreParam('product_code')]
    #[IgnoreParam('warehouse_code')]
    public function productionOrders(ExternalListRequest $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $paginator = $this->productionOrderQuery($apiKey)
            ->when($this->statusFilter($request), fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($this->search($request), fn (Builder $q, string $term) => $q->where('order_number', 'like', "%{$term}%"))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->respond($paginator, fn (ProductionOrder $o): array => $this->productionOrderRow($apiKey, $o));
    }

    #[OpenApiResponse(status: 200, description: 'Detail perintah produksi berdasarkan ULID.', type: ExternalOpenApiSchema::PRODUCTION_ORDERS_DETAIL)]
    public function productionOrder(Request $request, string $ulid): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $order = $this->productionOrderQuery($apiKey)->where('ulid', strtolower($ulid))->first();

        return response()->json(['data' => $this->productionOrderRow($apiKey, $order ?? throw new NotFoundHttpException)]);
    }

    #[OpenApiResponse(status: 200, description: 'Daftar proyek yang dapat dilihat API key.', type: ExternalOpenApiSchema::PROJECTS_LIST)]
    #[IgnoreParam('product_code')]
    #[IgnoreParam('warehouse_code')]
    public function projects(ExternalListRequest $request): JsonResponse
    {
        $apiKey = $this->apiKey($request);

        $paginator = $this->projectQuery($apiKey)
            ->when($this->statusFilter($request), fn (Builder $q, string $status) => $q->where('status', $status))
            ->when($this->search($request), fn (Builder $q, string $term) => $q->where(
                fn (Builder $w) => $w->where('project_number', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"),
            ))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return $this->respond($paginator, fn (Project $p): array => $this->projectRow($apiKey, $p));
    }

    #[OpenApiResponse(status: 200, description: 'Detail proyek berdasarkan ULID.', type: ExternalOpenApiSchema::PROJECTS_DETAIL)]
    public function project(Request $request, string $ulid): JsonResponse
    {
        $apiKey = $this->apiKey($request);
        $project = $this->projectQuery($apiKey)->where('ulid', strtolower($ulid))->first();

        return response()->json(['data' => $this->projectRow($apiKey, $project ?? throw new NotFoundHttpException)]);
    }

    /**
     * @return Builder<CustomerSubscription>
     */
    private function subscriptionQuery(ApiKey $apiKey): Builder
    {
        return CustomerSubscription::query()
            ->with(['branch:id,name', 'currency:id,code', 'subscriptionPlan:id,code,name,price,currency_id', 'subscriptionPlan.currency:id,code'])
            ->where('company_id', $apiKey->company_id)
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $apiKey->branch_id));
    }

    /**
     * @return Builder<ProductionOrder>
     */
    private function productionOrderQuery(ApiKey $apiKey): Builder
    {
        return ProductionOrder::query()
            ->with(['product:id,code,name', 'unit:id,name', 'branch:id,name'])
            ->where('company_id', $apiKey->company_id)
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $apiKey->branch_id));
    }

    /**
     * @return Builder<Project>
     */
    private function projectQuery(ApiKey $apiKey): Builder
    {
        return Project::query()
            ->with(['branch:id,name', 'currency:id,code'])
            ->where('company_id', $apiKey->company_id)
            ->when($apiKey->branch_id !== null, fn (Builder $q) => $q->where('branch_id', $apiKey->branch_id));
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionRow(ApiKey $apiKey, CustomerSubscription $subscription): array
    {
        $plan = $subscription->subscriptionPlan;

        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::SUBSCRIPTIONS, [
            'ulid' => $subscription->ulid,
            'subscription_number' => $subscription->subscription_number,
            'status' => $subscription->status,
            'plan_code' => $plan->code,
            'plan_name' => $plan->name,
            'quantity' => $subscription->quantity,
            'unit_price' => $subscription->unit_price ?? $plan->price,
            'currency_code' => ($subscription->currency ?? $plan->currency)?->code,
            'start_date' => $subscription->start_date->toDateString(),
            'end_date' => $subscription->end_date?->toDateString(),
            'next_billing_date' => $subscription->next_billing_date->toDateString(),
            'auto_post_invoice' => (bool) $subscription->auto_post_invoice,
            'branch_name' => $subscription->branch?->name,
            'updated_at' => $this->iso($subscription->updated_at),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function productionOrderRow(ApiKey $apiKey, ProductionOrder $order): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::PRODUCTION_ORDERS, [
            'ulid' => $order->ulid,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'product_code' => $order->product->code,
            'product_name' => $order->product->name,
            'unit_name' => $order->unit?->name,
            'quantity' => $order->quantity,
            'quantity_completed' => $order->quantity_completed,
            'quantity_scrapped' => $order->quantity_scrapped,
            'planned_start_date' => $order->planned_start_date?->toDateString(),
            'planned_end_date' => $order->planned_end_date?->toDateString(),
            'actual_start_date' => $order->actual_start_date?->toDateString(),
            'actual_end_date' => $order->actual_end_date?->toDateString(),
            'total_cost' => $order->total_cost,
            'branch_name' => $order->branch?->name,
            'updated_at' => $this->iso($order->updated_at),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function projectRow(ApiKey $apiKey, Project $project): array
    {
        return FieldAllowlistFilter::filter($apiKey, FieldAllowlistFilter::PROJECTS, [
            'ulid' => $project->ulid,
            'project_number' => $project->project_number,
            'name' => $project->name,
            'billing_type' => $project->billing_type,
            'status' => $project->status,
            'currency_code' => $project->currency?->code,
            'contract_value' => $project->contract_value,
            'budget_amount' => $project->budget_amount,
            'start_date' => $project->start_date?->toDateString(),
            'target_end_date' => $project->target_end_date?->toDateString(),
            'actual_end_date' => $project->actual_end_date?->toDateString(),
            'branch_name' => $project->branch->name,
            'updated_at' => $this->iso($project->updated_at),
        ]);
    }
}
