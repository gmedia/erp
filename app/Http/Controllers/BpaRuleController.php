<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Bpa\BpaRuleRequest;
use App\Http\Resources\Bpa\BpaRuleResource;
use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Services\Bpa\BpaActionExecutor;
use App\Services\Bpa\BpaConditionEvaluator;
use App\Services\Webhooks\WebhookPayloadSerializer;
use App\Support\Access\BranchScopeResolver;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * REST API Visual BPA Rules (T8B-BPA2, #1641). Route key `ulid` (Rule 10).
 *
 * Terlingkup ke perusahaan aktif + cabang operator; aturan perusahaan/cabang lain
 * ditolak oleh middleware {@see ResolvesCompanyScope} / {@see ResolvesBranchScope}.
 * Kuota maksimal 25 aturan aktif per `(company_id, event_name)` ditegakkan saat
 * simpan (422 `bpa.quota_exceeded`).
 */
class BpaRuleController extends Controller
{
    use ResolvesBranchScope, ResolvesCompanyScope;

    private const MAX_ACTIVE_RULES_PER_EVENT = 25;

    /**
     * @var list<string>
     */
    private const SORTABLE = ['name', 'priority', 'event_name', 'created_at'];

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? (string) $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';
        $search = $request->query('search');

        $query = BpaRule::query()->where('company_id', $companyId);
        $branchId = app(BranchScopeResolver::class)->resolve(Auth::user(), null, companyId: $companyId);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $rules = $query
            ->with('branch:id,name')
            ->withCount('executions')
            ->when(is_string($search) && $search !== '', fn (Builder $q) => $q->where('name', 'like', '%' . $search . '%'))
            ->when(
                is_string($request->query('event_name')) && $request->query('event_name') !== '',
                fn (Builder $q) => $q->where('event_name', $request->query('event_name')),
            )
            ->when($request->has('is_active'), function (Builder $q) use ($request): void {
                $value = filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                if ($value !== null) {
                    $q->where('is_active', $value);
                }
            })
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return BpaRuleResource::collection($rules)->response();
    }

    public function store(BpaRuleRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $branchId = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
            companyId: $companyId,
        );
        $isActive = array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true;

        if ($isActive) {
            $this->ensureQuota($companyId, (string) $validated['event_name']);
        }

        $rule = BpaRule::query()->create([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'name' => trim((string) $validated['name']),
            'description' => isset($validated['description']) ? (string) $validated['description'] : null,
            'event_name' => $validated['event_name'],
            'conditions_json' => $validated['conditions_json'],
            'actions_json' => $validated['actions_json'],
            'priority' => array_key_exists('priority', $validated) ? (int) $validated['priority'] : 100,
            'is_active' => $isActive,
            'created_by' => Auth::id(),
            'updated_by' => Auth::id(),
        ]);

        return (new BpaRuleResource($rule->refresh()->load('branch:id,name')))->response()->setStatusCode(201);
    }

    public function show(Request $request, BpaRule $bpaRule): JsonResponse
    {
        $this->ensureRuleInScope($request, $bpaRule);

        return (new BpaRuleResource($bpaRule->load('branch:id,name')->loadCount('executions')))->response();
    }

    public function update(BpaRuleRequest $request, BpaRule $bpaRule): JsonResponse
    {
        $this->ensureRuleInScope($request, $bpaRule);
        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);
        $companyId = $this->activeCompanyId($request);

        $attributes = array_intersect_key(
            $validated,
            array_flip(['name', 'description', 'event_name', 'conditions_json', 'actions_json', 'priority', 'is_active', 'branch_id']),
        );

        if (array_key_exists('name', $attributes)) {
            $attributes['name'] = trim((string) $attributes['name']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $attributes['is_active'] = (bool) $attributes['is_active'];
        }

        if (array_key_exists('priority', $attributes)) {
            $attributes['priority'] = (int) $attributes['priority'];
        }

        if (array_key_exists('branch_id', $attributes)) {
            $attributes['branch_id'] = app(BranchScopeResolver::class)->resolve(
                Auth::user(),
                $attributes['branch_id'] !== null ? (int) $attributes['branch_id'] : null,
                companyId: $companyId,
            );
        }

        $attributes['updated_by'] = Auth::id();

        $resultingEvent = array_key_exists('event_name', $attributes)
            ? (string) $attributes['event_name']
            : $bpaRule->event_name;
        $resultingActive = array_key_exists('is_active', $attributes)
            ? (bool) $attributes['is_active']
            : $bpaRule->is_active;

        if ($resultingActive) {
            $this->ensureQuota($companyId, $resultingEvent, $bpaRule->id);
        }

        $bpaRule->update($attributes);

        return (new BpaRuleResource($bpaRule->refresh()->load('branch:id,name')->loadCount('executions')))->response();
    }

    public function destroy(Request $request, BpaRule $bpaRule): JsonResponse
    {
        $this->ensureRuleInScope($request, $bpaRule);

        return $this->destroyModel($bpaRule);
    }

    public function catalog(): JsonResponse
    {
        $events = [];

        foreach (WebhookPayloadSerializer::ALLOWED_FIELDS as $event => $fields) {
            if ($event === WebhookEvents::WEBHOOK_PING || ! WebhookEvents::isAllowed($event)) {
                continue;
            }

            $events[] = [
                'event' => $event,
                'event_name' => $event,
                'name' => $event,
                'fields' => $fields,
            ];
        }

        return response()->json([
            'data' => [
                'events' => $events,
                'operators' => BpaConditionEvaluator::OPERATORS,
                'actions' => BpaActionExecutor::ACTION_TYPES,
                'limits' => [
                    'max_condition_depth' => BpaConditionEvaluator::MAX_DEPTH,
                    'max_condition_predicates' => BpaConditionEvaluator::MAX_PREDICATES,
                    'max_active_rules_per_event' => self::MAX_ACTIVE_RULES_PER_EVENT,
                    'max_recipients' => BpaActionExecutor::MAX_RECIPIENTS,
                    'max_actions' => BpaActionExecutor::MAX_ACTIONS,
                ],
            ],
        ]);
    }

    public function dryRun(BpaRuleRequest $request, BpaRule $bpaRule, BpaConditionEvaluator $evaluator): JsonResponse
    {
        $this->ensureRuleInScope($request, $bpaRule);
        $validated = $request->validated();
        $payload = $validated['payload'] ?? [];
        $matched = $evaluator->evaluate($bpaRule->conditions_json ?? [], is_array($payload) ? $payload : []);

        return response()->json([
            'data' => [
                'matched' => $matched,
                'rule_ulid' => $bpaRule->ulid,
                'event_name' => $bpaRule->event_name,
                'actions' => $matched ? ($bpaRule->actions_json ?? []) : [],
            ],
        ]);
    }

    public function executions(Request $request, BpaRule $bpaRule): JsonResponse
    {
        $this->ensureRuleInScope($request, $bpaRule);
        $status = $request->query('status');

        $executions = $bpaRule->executions()
            ->when(is_string($status) && $status !== '', fn (Builder $q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($executions->items())
                ->map(fn (BpaRuleExecution $execution): array => $this->executionPayload($execution))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $executions->currentPage(),
                'last_page' => $executions->lastPage(),
                'per_page' => $executions->perPage(),
                'total' => $executions->total(),
            ],
        ]);
    }

    private function ensureRuleInScope(Request $request, BpaRule $rule): void
    {
        $this->abortUnlessCompanyInScope($request, (int) $rule->company_id);
        $this->abortUnlessBranchInScope($rule->branch_id !== null ? (int) $rule->branch_id : null);
    }

    private function ensureQuota(int $companyId, string $eventName, ?int $ignoreRuleId = null): void
    {
        $query = BpaRule::query()
            ->where('company_id', $companyId)
            ->where('event_name', $eventName)
            ->where('is_active', true);

        if ($ignoreRuleId !== null) {
            $query->where('id', '!=', $ignoreRuleId);
        }

        if ($query->count() >= self::MAX_ACTIVE_RULES_PER_EVENT) {
            throw ApiErrorException::translated(422, 'bpa.quota_exceeded', 'bpa.quota_exceeded');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function executionPayload(BpaRuleExecution $execution): array
    {
        return [
            'id' => $execution->id,
            'ulid' => $execution->ulid,
            'bpa_rule_id' => $execution->bpa_rule_id,
            'event_name' => $execution->event_name,
            'event_idempotency_key' => $execution->event_idempotency_key,
            'subject_type' => $execution->subject_type,
            'subject_ulid' => $execution->subject_ulid,
            'status' => $execution->status,
            'actions_summary_json' => $execution->actions_summary_json,
            'error_message' => $execution->error_message,
            'executed_at' => $execution->executed_at?->toIso8601String(),
            'created_at' => $execution->created_at?->toIso8601String(),
            'updated_at' => $execution->updated_at?->toIso8601String(),
        ];
    }

    private function perPage(Request $request): int
    {
        return max(1, min(100, is_numeric($request->query('per_page')) ? (int) $request->query('per_page') : 15));
    }
}
