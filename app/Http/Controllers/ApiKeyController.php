<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\ApiKeys\StoreApiKeyRequest;
use App\Http\Requests\ApiKeys\UpdateApiKeyRequest;
use App\Http\Resources\ApiKeys\ApiKeyResource;
use App\Http\Resources\ApiKeys\ApiKeyUsageLogResource;
use App\Models\ApiKey;
use App\Services\ApiKeys\ExternalApiPackExporter;
use App\Support\Access\BranchScopeResolver;
use App\Support\ApiKeys\ApiKeyAccess;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Closure;
use Dedoc\Scramble\Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Admin API key terlingkup (T4E-PR1, #1088). Route key `ulid` (Rule 10).
 *
 * Terlingkup ke perusahaan aktif + cabang operator; key di luar cakupan -> 404 seragam.
 * Plaintext (`plain_text_key`) hanya muncul pada respons create/rotate, sekali, dan tidak disimpan.
 */
class ApiKeyController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    private const SORTABLE = ['name', 'created_at', 'last_used_at', 'expires_at'];

    public function index(Request $request): JsonResponse
    {
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? (string) $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $search = $request->query('search');
        $perPage = max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));

        $keys = $this->scopedQuery($request)
            ->with('branch:id,name')
            ->when(is_string($search) && $search !== '', fn (Builder $q) => $q->where('name', 'like', '%' . $search . '%'))
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($perPage);

        return ApiKeyResource::collection($keys)->response();
    }

    public function store(StoreApiKeyRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        // Fail-closed lintas perusahaan: cabang hasil resolusi wajib milik perusahaan aktif
        // (operator ber-cakupan cabang Company A tidak boleh menyimpan (company B, cabang A1)).
        $branchId = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            companyId: $companyId,
        );

        $credentials = ApiKey::generateCredentials();

        $apiKey = ApiKey::query()->create([
            'name' => $validated['name'],
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'key_prefix' => $credentials['key_prefix'],
            'key_hash' => $credentials['key_hash'],
            'last4' => $credentials['last4'],
            'scopes' => array_values(array_unique($validated['scopes'])),
            'allowed_fields' => FieldAllowlistFilter::normalizeForScopes($validated['scopes'], $validated['allowed_fields'] ?? []),
            'allowed_ips' => $this->ips($validated['allowed_ips'] ?? null),
            'rate_limit_per_minute' => $validated['rate_limit_per_minute']
                ?? (int) config('api_keys.default_rate_limit_per_minute', 60),
            'expires_at' => $validated['expires_at'] ?? null,
            'created_by' => Auth::id(),
        ]);

        return $this->withPlainKey($apiKey->refresh(), $credentials['plain'], 201);
    }

    public function show(Request $request, ApiKey $apiKey): JsonResponse
    {
        $this->ensureInScope($request, $apiKey);

        return (new ApiKeyResource($apiKey->load('branch:id,name')))->response();
    }

    public function update(UpdateApiKeyRequest $request, ApiKey $apiKey): JsonResponse
    {
        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        $scopes = array_values(array_unique($validated['scopes'] ?? $apiKey->scopes));
        $attributes = array_intersect_key($validated, array_flip(['name', 'rate_limit_per_minute', 'expires_at']));

        if (array_key_exists('branch_id', $validated)) {
            $attributes['branch_id'] = $validated['branch_id'];
        }

        if (array_key_exists('allowed_ips', $validated)) {
            $attributes['allowed_ips'] = $this->ips($validated['allowed_ips']);
        }

        if (array_key_exists('scopes', $validated) || array_key_exists('allowed_fields', $validated)) {
            $requested = array_key_exists('allowed_fields', $validated)
                ? ($validated['allowed_fields'] ?? [])
                : $apiKey->allowed_fields;

            $attributes['scopes'] = $scopes;
            $attributes['allowed_fields'] = FieldAllowlistFilter::normalizeForScopes($scopes, $requested);
        }

        $apiKey->update($attributes);

        return (new ApiKeyResource($apiKey->refresh()->load('branch:id,name')))->response();
    }

    public function destroy(Request $request, ApiKey $apiKey): JsonResponse
    {
        $this->ensureInScope($request, $apiKey);

        return $this->destroyModel($apiKey);
    }

    /**
     * Spesifikasi OpenAPI 3.1 API eksternal v1 (T7B1-PR1, #1579).
     *
     * Hanya route `/api/external/v1/*` yang didokumentasikan; route SPA internal tidak pernah ikut.
     * Endpoint ini berada di balik `permission:api_key,true` (route `routes/api/api-keys.php`).
     */
    public function openApiSpec(Generator $generator): JsonResponse
    {
        return response()->json(
            ExternalApiPackExporter::generateOpenApiSpec($generator),
            options: JSON_PRETTY_PRINT,
        );
    }

    /**
     * Paket integrator API eksternal v1 (V31-PR5, #1775): OpenAPI 3.1, Postman v2.1, SDK TypeScript.
     *
     * Format divalidasi di controller agar format tidak valid dijawab 422 (bukan 404 dari `{apiKey}`).
     */
    public function integratorPack(
        Request $request,
        string $format,
        Generator $generator,
        ExternalApiPackExporter $exporter,
    ): Response {
        $rest = $request->route('rest');

        Validator::make(['format' => $format, 'rest' => is_string($rest) ? $rest : null], [
            'format' => ['required', 'string', Rule::in(ExternalApiPackExporter::FORMATS)],
            'rest' => ['prohibited'],
        ])->validate();

        $pack = $exporter->export($format, ExternalApiPackExporter::generateOpenApiSpec($generator));

        return response($pack['body'], 200, [
            'Content-Type' => $pack['content_type'],
            'Content-Disposition' => 'attachment; filename="' . $pack['filename'] . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Kontrak API key (#1088): key lintas perusahaan/cabang = 404 seragam (`ApiKeyAccess::inScope`) dan cabang
     * payload asing = 422 `branch_id` (`BranchScopeResolver` + `companyId`). Controller ini mengisolasi perusahaan
     * sendiri, jadi middleware 403 generik `ResolvesCompanyScope` sengaja tidak dipasang.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [];
    }

    public function rotate(Request $request, ApiKey $apiKey): JsonResponse
    {
        $this->ensureInScope($request, $apiKey);

        $credentials = ApiKey::generateCredentials();

        $rotated = DB::transaction(function () use ($apiKey, $credentials): ApiKey {
            $locked = ApiKey::query()->whereKey($apiKey->id)->lockForUpdate()->firstOrFail();

            if ($locked->isRevoked()) {
                throw ApiErrorException::translated(422, 'api_key.already_revoked', 'api_key.already_revoked');
            }

            // Mengganti prefix + hash sekaligus: kunci lama langsung tidak dapat ditemukan.
            $locked->update([
                'key_prefix' => $credentials['key_prefix'],
                'key_hash' => $credentials['key_hash'],
                'last4' => $credentials['last4'],
                'last_used_at' => null,
            ]);

            return $locked;
        });

        return $this->withPlainKey($rotated->refresh(), $credentials['plain'], 200);
    }

    public function revoke(Request $request, ApiKey $apiKey): JsonResponse
    {
        $this->ensureInScope($request, $apiKey);

        $revoked = DB::transaction(function () use ($apiKey): ApiKey {
            $locked = ApiKey::query()->whereKey($apiKey->id)->lockForUpdate()->firstOrFail();

            if ($locked->isRevoked()) {
                throw ApiErrorException::translated(422, 'api_key.already_revoked', 'api_key.already_revoked');
            }

            $locked->update(['revoked_at' => now()]);

            return $locked;
        });

        return (new ApiKeyResource($revoked->refresh()->load('branch:id,name')))->response();
    }

    public function usageLogs(Request $request, ApiKey $apiKey): JsonResponse
    {
        $this->ensureInScope($request, $apiKey);

        $perPage = max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));

        $logs = $apiKey->usageLogs()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return ApiKeyUsageLogResource::collection($logs)->response();
    }

    /**
     * @return Builder<ApiKey>
     */
    private function scopedQuery(Request $request): Builder
    {
        $query = ApiKey::query()->where('company_id', $this->activeCompanyId($request));
        $branchId = $this->resolveBranchScope(null);

        return $branchId === null ? $query : $query->where('branch_id', $branchId);
    }

    private function ensureInScope(Request $request, ApiKey $apiKey): void
    {
        if (! ApiKeyAccess::inScope($request, $apiKey)) {
            throw new NotFoundHttpException;
        }
    }

    private function withPlainKey(ApiKey $apiKey, string $plain, int $status): JsonResponse
    {
        return (new ApiKeyResource($apiKey->load('branch:id,name')))
            ->additional(['plain_text_key' => $plain])
            ->response()
            ->setStatusCode($status);
    }

    /**
     * @param  list<string>|null  $ips
     * @return list<string>|null
     */
    private function ips(?array $ips): ?array
    {
        return $ips === null || $ips === [] ? null : array_values(array_unique($ips));
    }
}
