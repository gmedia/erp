<?php

namespace App\Http\Controllers\Banking;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Banking\SaveSnapBiConnectionRequest;
use App\Models\BankReconciliation;
use App\Models\SnapBiConnection;
use App\Models\SnapBiWebhookEvent;
use App\Services\Banking\SnapBi\PullSnapBiBankStatementAction;
use App\Services\Banking\SnapBi\SnapBiClient;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * API koneksi Bank Indonesia SNAP BI + tarik mutasi intraday (T7B2-PR2, #1621).
 *
 * URL publik memakai ULID (`{connection}`). Query dan aksi dibatasi perusahaan aktif
 * (`ResolvesCompanyScope`) dan cabang user (`ResolvesBranchScope`); record perusahaan
 * lain -> 403 `company.scope_forbidden`, cabang lain -> 404. Respons tidak pernah
 * memuat rahasia; hanya boolean `has_client_secret`/`has_private_key`/`has_webhook_secret`.
 */
class SnapBiConnectionController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function __construct(
        private readonly SnapBiClient $client,
        private readonly PullSnapBiBankStatementAction $pullAction,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);

        $query = SnapBiConnection::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId));

        if ($scopedBranchId !== null) {
            $query->where('branch_id', $scopedBranchId);
        }

        $connections = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => $connections->getCollection()
                ->map(fn (SnapBiConnection $connection): array => $this->connectionPayload($connection))
                ->all(),
            'meta' => [
                'current_page' => $connections->currentPage(),
                'per_page' => $connections->perPage(),
                'total' => $connections->total(),
                'last_page' => $connections->lastPage(),
            ],
        ]);
    }

    public function store(SaveSnapBiConnectionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $this->enforceBranchOnStore($validated);

        if (isset($validated['branch_id'])) {
            $this->abortUnlessBranchInActiveCompany($request, (int) $validated['branch_id']);
        }

        $connection = SnapBiConnection::query()->create([
            'company_id' => $companyId,
            'branch_id' => $validated['branch_id'] ?? null,
            'bank_account_id' => (int) $validated['bank_account_id'],
            'name' => (string) $validated['name'],
            'provider_code' => (string) ($validated['provider_code'] ?? SnapBiConnection::DEFAULT_PROVIDER_CODE),
            'environment' => (string) ($validated['environment'] ?? SnapBiConnection::ENVIRONMENT_SANDBOX),
            'base_url' => (string) $validated['base_url'],
            'token_path' => (string) ($validated['token_path'] ?? '/openapi/v1.0/access-token/b2b'),
            'balance_inquiry_path' => (string) ($validated['balance_inquiry_path'] ?? '/openapi/v1.0/balance-inquiry'),
            'bank_statement_path' => (string) ($validated['bank_statement_path'] ?? '/openapi/v1.0/bank-statement'),
            'account_no' => (string) $validated['account_no'],
            'partner_id' => (string) $validated['partner_id'],
            'channel_id' => (string) ($validated['channel_id'] ?? SnapBiConnection::DEFAULT_CHANNEL_ID),
            'client_id' => (string) $validated['client_id'],
            'client_secret_encrypted' => (string) $validated['client_secret'],
            'private_key_pem_encrypted' => (string) $validated['private_key_pem'],
            'bank_public_key_pem' => $validated['bank_public_key_pem'] ?? null,
            'inbound_signature_mode' => (string) ($validated['inbound_signature_mode'] ?? SnapBiConnection::INBOUND_MODE_SYMMETRIC_HMAC),
            'webhook_secret_encrypted' => $validated['webhook_secret'] ?? null,
            'allowed_webhook_cidrs' => $validated['allowed_webhook_cidrs'] ?? null,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
        ]);

        return response()->json(['data' => $this->connectionPayload($connection->refresh())], 201);
    }

    public function show(SnapBiConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        return response()->json(['data' => $this->connectionPayload($connection)]);
    }

    public function webhookEvents(Request $request, SnapBiConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        $perPage = min(max($request->integer('per_page', 25), 1), 100);

        $events = SnapBiWebhookEvent::query()
            ->where('snap_bi_connection_id', $connection->id)
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => $events->getCollection()
                ->map(fn (SnapBiWebhookEvent $event): array => $this->webhookEventPayload($event))
                ->all(),
            'meta' => [
                'current_page' => $events->currentPage(),
                'per_page' => $events->perPage(),
                'total' => $events->total(),
                'last_page' => $events->lastPage(),
            ],
        ]);
    }

    public function update(SaveSnapBiConnectionRequest $request, SnapBiConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        if (array_key_exists('branch_id', $validated) && $validated['branch_id'] !== null) {
            $this->abortUnlessBranchInActiveCompany($request, (int) $validated['branch_id']);
        }

        $attributes = $validated;

        foreach ([
            'client_secret' => 'client_secret_encrypted',
            'private_key_pem' => 'private_key_pem_encrypted',
            'webhook_secret' => 'webhook_secret_encrypted',
        ] as $input => $column) {
            if (! array_key_exists($input, $attributes)) {
                continue;
            }

            $secret = $attributes[$input];
            unset($attributes[$input]);

            if ($secret !== null && $secret !== '') {
                $attributes[$column] = $secret;
            }
        }

        if (array_key_exists('is_active', $attributes)) {
            $attributes['is_active'] = (bool) $attributes['is_active'];
        }

        $connection->fill($attributes)->save();

        return response()->json(['data' => $this->connectionPayload($connection->refresh())]);
    }

    public function destroy(SnapBiConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        if (SnapBiWebhookEvent::query()->where('snap_bi_connection_id', $connection->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'snap_bi.connection_in_use',
                'snap_bi.connection_in_use',
            );
        }

        return $this->destroyModel($connection);
    }

    public function balanceInquiry(SnapBiConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        return response()->json(['data' => $this->client->inquireBalance($connection)]);
    }

    public function pullStatement(Request $request, SnapBiConnection $connection): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));

        $validated = $request->validate([
            'reconciliation_ulid' => ['required', 'string', 'size:26'],
            'from_date' => ['required', 'date_format:Y-m-d'],
            'to_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:from_date'],
        ]);

        $reconciliation = BankReconciliation::query()
            ->where('ulid', strtolower((string) $validated['reconciliation_ulid']))
            ->first();

        if ($reconciliation === null) {
            throw new NotFoundHttpException;
        }

        $reconciliationCompanyId = app(ReconciliationCompanyResolver::class)->resolve($reconciliation);

        if ($reconciliationCompanyId !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        $this->abortUnlessBranchInScope($reconciliation->branch_id);

        $result = $this->pullAction->execute(
            $connection,
            $reconciliation,
            (string) $validated['from_date'],
            (string) $validated['to_date'],
            (int) $request->user()->id,
        );

        return response()->json([
            'data' => [
                'import' => $result['import']->toArray(),
                'imported_rows' => $result['imported_rows'],
                'skipped_duplicates' => $result['skipped_duplicates'],
                'connection' => $this->connectionPayload($connection->refresh()),
            ],
        ], 201);
    }

    /**
     * Allow-list eksplisit: rahasia hanya dilaporkan sebagai indikator boolean.
     *
     * @return array<string, mixed>
     */
    private function connectionPayload(SnapBiConnection $connection): array
    {
        return [
            'id' => $connection->id,
            'ulid' => $connection->ulid,
            'company_id' => $connection->company_id,
            'branch_id' => $connection->branch_id,
            'bank_account_id' => $connection->bank_account_id,
            'name' => $connection->name,
            'provider_code' => $connection->provider_code,
            'environment' => $connection->environment,
            'base_url' => $connection->base_url,
            'token_path' => $connection->token_path,
            'balance_inquiry_path' => $connection->balance_inquiry_path,
            'bank_statement_path' => $connection->bank_statement_path,
            'account_no' => $connection->account_no,
            'partner_id' => $connection->partner_id,
            'channel_id' => $connection->channel_id,
            'client_id' => $connection->client_id,
            'inbound_signature_mode' => $connection->inbound_signature_mode,
            'allowed_webhook_cidrs' => $connection->allowed_webhook_cidrs,
            'is_active' => (bool) $connection->is_active,
            'has_client_secret' => trim((string) $connection->client_secret_encrypted) !== '',
            'has_private_key' => trim((string) $connection->private_key_pem_encrypted) !== '',
            'has_bank_public_key' => trim((string) $connection->bank_public_key_pem) !== '',
            'has_webhook_secret' => trim((string) $connection->webhook_secret_encrypted) !== '',
            'last_synced_at' => $connection->last_synced_at?->toIso8601String(),
            'last_sync_status' => $connection->last_sync_status,
            'last_sync_summary' => $connection->last_sync_summary,
            'created_at' => $connection->created_at?->toIso8601String(),
            'updated_at' => $connection->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function webhookEventPayload(SnapBiWebhookEvent $event): array
    {
        return [
            'id' => $event->id,
            'ulid' => $event->ulid,
            'snap_bi_connection_id' => $event->snap_bi_connection_id,
            'external_id' => $event->external_id,
            'event_date_wib' => $event->event_date_wib->toDateString(),
            'virtual_account_no' => $event->virtual_account_no,
            'payment_request_id' => $event->payment_request_id,
            'signature_mode' => $event->signature_mode,
            'status' => $event->status,
            'response_code' => $event->response_code,
            'error_message' => $event->error_message,
            'payment_intent_id' => $event->payment_intent_id,
            'payload' => $event->payload,
            'processed_at' => $event->processed_at?->toIso8601String(),
            'created_at' => $event->created_at?->toIso8601String(),
        ];
    }
}
