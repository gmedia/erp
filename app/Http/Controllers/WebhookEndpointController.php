<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Webhooks\RotateWebhookSecretRequest;
use App\Http\Requests\Webhooks\StoreWebhookEndpointRequest;
use App\Http\Requests\Webhooks\UpdateWebhookEndpointRequest;
use App\Http\Resources\Webhooks\WebhookDeliveryResource;
use App\Http\Resources\Webhooks\WebhookEndpointResource;
use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Webhooks\WebhookDispatcher;
use App\Support\Access\BranchScopeResolver;
use App\Support\Webhooks\WebhookEndpointAccess;
use App\Support\Webhooks\WebhookEvents;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Admin endpoint webhook keluar (T4E-PR2, #1091). Route key `ulid` (Rule 10).
 *
 * Terlingkup ke perusahaan aktif + cabang operator; di luar cakupan -> 404 seragam.
 * `signing_secret` plaintext hanya muncul pada respons create/rotate, sekali, dan tidak pernah di show/index.
 * Tidak ada HTTP sinkron di sini: test-ping & replay hanya mengantre `DispatchWebhookDeliveryJob`.
 */
class WebhookEndpointController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    private const SORTABLE = ['name', 'created_at', 'last_delivered_at'];

    public function index(Request $request): JsonResponse
    {
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? (string) $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $search = $request->query('search');

        $endpoints = $this->scopedQuery($request)
            ->with('branch:id,name')
            ->when(is_string($search) && $search !== '', fn (Builder $q) => $q->where('name', 'like', '%' . $search . '%'))
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return WebhookEndpointResource::collection($endpoints)->response();
    }

    public function store(StoreWebhookEndpointRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        // Fail-closed lintas perusahaan: cabang hasil resolusi wajib milik perusahaan aktif.
        $branchId = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            companyId: $companyId,
        );

        $secret = WebhookEndpoint::generateSecret();

        $endpoint = WebhookEndpoint::query()->create([
            'name' => $validated['name'],
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'url' => $validated['url'],
            'events' => array_values(array_unique($validated['events'])),
            'signing_secret' => $secret,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => Auth::id(),
        ]);

        return $this->withSecret($endpoint->refresh(), $secret, 201);
    }

    public function show(Request $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->ensureInScope($request, $webhookEndpoint);

        return (new WebhookEndpointResource($webhookEndpoint->load('branch:id,name')))->response();
    }

    public function update(UpdateWebhookEndpointRequest $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $attributes = array_intersect_key($validated, array_flip(['name', 'url']));

        if (array_key_exists('events', $validated)) {
            $attributes['events'] = array_values(array_unique($validated['events']));
        }

        if (array_key_exists('branch_id', $validated)) {
            $attributes['branch_id'] = $validated['branch_id'];
        }

        if (array_key_exists('is_active', $validated)) {
            $attributes['is_active'] = (bool) $validated['is_active'];

            if ($attributes['is_active'] && ! $webhookEndpoint->is_active) {
                // Pengaktifan ulang manual: reset penghitung kegagalan & jejak penonaktifan.
                $attributes += ['consecutive_failures' => 0, 'disabled_at' => null, 'disabled_reason' => null];
            }
        }

        $webhookEndpoint->update($attributes);

        return (new WebhookEndpointResource($webhookEndpoint->refresh()->load('branch:id,name')))->response();
    }

    public function destroy(Request $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->ensureInScope($request, $webhookEndpoint);

        return $this->destroyModel($webhookEndpoint);
    }

    /**
     * Kontrak webhook (#1091): endpoint lintas perusahaan/cabang = 404 seragam (`WebhookEndpointAccess::inScope`)
     * dan cabang payload asing = 422 `branch_id` (`BranchScopeResolver` + `companyId`). Controller ini mengisolasi
     * perusahaan sendiri, jadi middleware 403 generik `ResolvesCompanyScope` sengaja tidak dipasang.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [];
    }

    public function rotateSecret(RotateWebhookSecretRequest $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $validated = $request->validated();
        $graceHours = isset($validated['grace_hours'])
            ? (int) $validated['grace_hours']
            : max(0, (int) config('webhooks.rotation_grace_hours', 24));
        $secret = WebhookEndpoint::generateSecret();

        $rotated = DB::transaction(function () use ($webhookEndpoint, $secret, $graceHours): WebhookEndpoint {
            $locked = WebhookEndpoint::query()->whereKey($webhookEndpoint->id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'previous_secret' => $graceHours > 0 ? $locked->signing_secret : null,
                'previous_secret_expires_at' => $graceHours > 0 ? now()->addHours($graceHours) : null,
                'signing_secret' => $secret,
            ]);

            return $locked;
        });

        return $this->withSecret($rotated->refresh()->load('branch:id,name'), $secret, 200);
    }

    public function testPing(Request $request, WebhookEndpoint $webhookEndpoint, WebhookDispatcher $dispatcher): JsonResponse
    {
        $this->ensureInScope($request, $webhookEndpoint);

        if (! $webhookEndpoint->is_active) {
            throw ApiErrorException::translated(422, 'webhook.endpoint_inactive', 'webhook.endpoint_inactive');
        }

        $delivery = $dispatcher->queue(
            $webhookEndpoint,
            WebhookEvents::WEBHOOK_PING,
            ['message' => 'ping'],
            WebhookDispatcher::pingIdempotencyKey(),
        );

        return response()->json([
            'data' => ['delivery_ulid' => $delivery->ulid, 'status' => $delivery->status],
        ], 202);
    }

    public function deliveries(Request $request, WebhookEndpoint $webhookEndpoint): JsonResponse
    {
        $this->ensureInScope($request, $webhookEndpoint);

        $status = $request->query('status');

        $deliveries = $webhookEndpoint->deliveries()
            ->when(
                is_string($status) && in_array($status, [
                    WebhookDelivery::STATUS_PENDING,
                    WebhookDelivery::STATUS_DELIVERED,
                    WebhookDelivery::STATUS_FAILED,
                    WebhookDelivery::STATUS_DEAD_LETTER,
                ], true),
                fn (Builder $q) => $q->where('status', $status),
            )
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return WebhookDeliveryResource::collection($deliveries)->response();
    }

    public function replay(Request $request, WebhookEndpoint $webhookEndpoint, string $delivery): JsonResponse
    {
        $this->ensureInScope($request, $webhookEndpoint);

        $replayed = DB::transaction(function () use ($webhookEndpoint, $delivery): WebhookDelivery {
            $locked = WebhookDelivery::query()
                ->where('webhook_endpoint_id', $webhookEndpoint->id)
                ->where('ulid', strtolower($delivery))
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                throw new NotFoundHttpException;
            }

            if (! $locked->isReplayable()) {
                throw ApiErrorException::translated(422, 'webhook.delivery_not_replayable', 'webhook.delivery_not_replayable');
            }

            if (! WebhookEndpoint::query()->whereKey($webhookEndpoint->id)->value('is_active')) {
                throw ApiErrorException::translated(422, 'webhook.endpoint_inactive', 'webhook.endpoint_inactive');
            }

            $locked->update([
                'status' => WebhookDelivery::STATUS_PENDING,
                'attempts' => 0,
                'http_status' => null,
                'response_body' => null,
                'error_message' => null,
                'next_retry_at' => null,
                'delivered_at' => null,
            ]);

            // afterCommit(): job baru dilepas ke antrean setelah transaksi (dan kunci baris) selesai.
            DispatchWebhookDeliveryJob::dispatch($locked->id);

            return $locked;
        });

        return (new WebhookDeliveryResource($replayed->refresh()))->response()->setStatusCode(202);
    }

    /**
     * @return Builder<WebhookEndpoint>
     */
    private function scopedQuery(Request $request): Builder
    {
        $companyId = $this->activeCompanyId($request);
        $query = WebhookEndpoint::query()->where('company_id', $companyId);
        $branchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null, companyId: $companyId);

        return $branchId === null ? $query : $query->where('branch_id', $branchId);
    }

    private function ensureInScope(Request $request, WebhookEndpoint $endpoint): void
    {
        if (! WebhookEndpointAccess::inScope($request, $endpoint)) {
            throw new NotFoundHttpException;
        }
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));
    }

    private function withSecret(WebhookEndpoint $endpoint, string $secret, int $status): JsonResponse
    {
        return (new WebhookEndpointResource($endpoint->load('branch:id,name')))
            ->additional(['signing_secret' => $secret])
            ->response()
            ->setStatusCode($status);
    }
}
