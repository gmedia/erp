<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ValidatesCrmPayload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\SaveOmnichannelChannelRequest;
use App\Http\Resources\Crm\OmnichannelChannelResource;
use App\Models\OmnichannelChannel;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Manajemen kanal omnichannel (T6C-CRM-PR3, #1454). URL publik memakai `ulid` (Rule 10).
 *
 * Kredensial write-only: diterima pada create/update, tidak pernah dikembalikan di resource.
 */
class OmnichannelChannelController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use ValidatesCrmPayload;

    /**
     * @var list<string>
     */
    private const RELATIONS = ['company:id,name', 'branch:id,name'];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);

        $search = $this->stringParam($request, 'q');
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $channelType = $this->stringParam($request, 'channel_type');
        $isActive = $request->input('is_active');

        $channels = OmnichannelChannel::query()
            ->with(self::RELATIONS)
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $scopedBranchId))
            ->when($channelType !== '', fn (Builder $query) => $query->where('channel_type', $channelType))
            ->when($isActive !== null && $isActive !== '', function (Builder $query) use ($isActive): void {
                if ($isActive === true || $isActive === 1 || $isActive === '1' || $isActive === 'true') {
                    $query->where('is_active', true);
                } elseif ($isActive === false || $isActive === 0 || $isActive === '0' || $isActive === 'false') {
                    $query->where('is_active', false);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->when($search !== '', fn (Builder $query) => $query->where('name', 'like', $term))
            ->orderByDesc('id')
            ->paginate($perPage);

        return OmnichannelChannelResource::collection($channels)->response();
    }

    public function show(OmnichannelChannel $channel): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($channel->branch_id, $this->resolveBranchScope(null));

        return $this->present($channel);
    }

    public function store(Request $request): JsonResponse
    {
        $requestedBranchId = $request->input('branch_id');

        if ($this->isPositiveInt($requestedBranchId)) {
            $this->ensureRecordInAllowedBranch((int) $requestedBranchId, $this->resolveBranchScope(null));
        }

        $companyId = $this->activeCompanyId($request);
        $validated = $this->validateCrmPayload(
            $request,
            SaveOmnichannelChannelRequest::rulesFor(true, $companyId),
        );
        SaveOmnichannelChannelRequest::assertActiveWebhookConfiguration($validated);

        $requestedValidatedBranchId = $validated['branch_id'] ?? null;
        $branchId = $this->resolveBranchScope(
            $this->isPositiveInt($requestedValidatedBranchId) ? (int) $requestedValidatedBranchId : null,
        );

        $channel = OmnichannelChannel::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'name' => (string) $validated['name'],
            'channel_type' => (string) $validated['channel_type'],
            'credentials' => is_array($validated['credentials'] ?? null) ? $validated['credentials'] : null,
            'config' => is_array($validated['config'] ?? null) ? $validated['config'] : null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return $this->present($channel, 201);
    }

    public function update(Request $request, OmnichannelChannel $channel): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($channel->branch_id, $this->resolveBranchScope(null));

        $requestedBranchId = $request->input('branch_id');
        if ($this->isPositiveInt($requestedBranchId)) {
            $this->ensureRecordInAllowedBranch((int) $requestedBranchId, $this->resolveBranchScope(null));
        }

        $companyId = $this->activeCompanyId($request);
        $validated = $this->validateCrmPayload(
            $request,
            SaveOmnichannelChannelRequest::rulesFor(false, $companyId, (int) $channel->getKey()),
        );
        SaveOmnichannelChannelRequest::assertActiveWebhookConfiguration($validated, $channel);

        if (array_key_exists('branch_id', $validated)) {
            if ($this->resolveBranchScope(null) !== null) {
                unset($validated['branch_id']);
            } elseif ($validated['branch_id'] !== null) {
                $validated['branch_id'] = $this->resolveBranchScope((int) $validated['branch_id']);
            }
        }

        if (array_key_exists('credentials', $validated)) {
            $incoming = $validated['credentials'];

            if (is_array($incoming)) {
                $existing = is_array($channel->credentials) ? $channel->credentials : [];
                $validated['credentials'] = array_replace($existing, $incoming);
            } elseif ($incoming === null) {
                $validated['credentials'] = null;
            }
        }

        $channel->update($validated);

        return $this->present($channel);
    }

    public function destroy(OmnichannelChannel $channel): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($channel->branch_id, $this->resolveBranchScope(null));

        return $this->destroyModel($channel);
    }

    public function testConnection(
        OmnichannelChannel $channel,
        OmnichannelAdapterManager $manager,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($channel->branch_id, $this->resolveBranchScope(null));

        try {
            $connected = $manager->forChannel($channel)->testConnection($channel);
        } catch (Throwable) {
            $connected = false;
        }

        return response()->json(['data' => ['connected' => $connected]]);
    }

    private function isPositiveInt(mixed $value): bool
    {
        return (is_int($value) && $value > 0)
            || (is_string($value) && preg_match('/^[1-9]\d*\z/', $value) === 1);
    }

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function present(OmnichannelChannel $channel, int $status = 200): JsonResponse
    {
        $channel->load(self::RELATIONS);

        return (new OmnichannelChannelResource($channel))->response()->setStatusCode($status);
    }
}
