<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\SupportTickets\IndexSupportTicketAssignmentRuleRequest;
use App\Http\Requests\SupportTickets\StoreSupportTicketAssignmentRuleRequest;
use App\Http\Requests\SupportTickets\UpdateSupportTicketAssignmentRuleRequest;
use App\Http\Resources\SupportTickets\SupportTicketAssignmentRuleResource;
use App\Models\SupportTicket;
use App\Models\SupportTicketAssignmentRule;
use App\Models\User;
use App\Services\SupportTickets\SupportTicketUserEligibility;
use App\Support\Company\CompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Support ticket auto-assignment routing rules (#2361).
 *
 * Rules are strictly scoped by active company and branch; public routes bind
 * on ULID only. Foreign write references return 403 before validation.
 */
class SupportTicketAssignmentRuleController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as companyScopeMiddleware;
    }

    /** @var list<string> */
    private const RELATIONS = [
        'branch:id,name',
        'assignee:id,name',
        'escalationTarget:id,name',
        'creator:id,name',
        'updater:id,name',
    ];

    public function __construct(
        private readonly SupportTicketUserEligibility $eligibility,
    ) {}

    public function index(IndexSupportTicketAssignmentRuleRequest $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $search = trim((string) ($request->validated('search') ?? ''));
        $like = '%' . addcslashes($search, '%_\\') . '%';

        $rules = SupportTicketAssignmentRule::query()
            ->with(self::RELATIONS)
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($request->filled('is_active'), fn (Builder $query) => $query->where(
                'is_active',
                filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN),
            ))
            ->when($request->filled('category'), fn (Builder $query) => $query->where(
                'category',
                (string) $request->validated('category'),
            ))
            ->when($request->filled('priority'), fn (Builder $query) => $query->where(
                'priority',
                (string) $request->validated('priority'),
            ))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $inner) use ($like): void {
                $inner->where('name', 'like', $like)
                    ->orWhereHas('assignee', fn (Builder $assignee) => $assignee->where('name', 'like', $like));
            }))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->paginate(min(100, max(1, (int) $request->integer('per_page', 15))));

        return SupportTicketAssignmentRuleResource::collection($rules)->response();
    }

    public function store(StoreSupportTicketAssignmentRuleRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->stampActiveCompany($request, $data);
        $this->enforceBranchOnStore($data);

        $data['sort_order'] = $data['sort_order'] ?? 100;
        $data['is_active'] = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
        $data['created_by'] = $this->actor($request)->id;
        $data['updated_by'] = $this->actor($request)->id;

        $rule = SupportTicketAssignmentRule::query()->create($data);

        return (new SupportTicketAssignmentRuleResource($rule->load(self::RELATIONS)))
            ->response()
            ->setStatusCode(201);
    }

    public function show(SupportTicketAssignmentRule $assignmentRule): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($assignmentRule->branch_id, $this->resolveBranchScope(null));

        return (new SupportTicketAssignmentRuleResource($assignmentRule->load(self::RELATIONS)))->response();
    }

    public function update(
        UpdateSupportTicketAssignmentRuleRequest $request,
        SupportTicketAssignmentRule $assignmentRule,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($assignmentRule->branch_id, $this->resolveBranchScope(null));

        $data = $request->validated();
        $this->stripBranchIfScoped($data);
        $data['updated_by'] = $this->actor($request)->id;

        $assignmentRule->update($data);

        return (new SupportTicketAssignmentRuleResource($assignmentRule->refresh()->load(self::RELATIONS)))->response();
    }

    public function destroy(SupportTicketAssignmentRule $assignmentRule): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($assignmentRule->branch_id, $this->resolveBranchScope(null));

        if (SupportTicket::query()->where('assignment_rule_id', $assignmentRule->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'support_ticket.routing_rule_in_use',
                'support_ticket.error.routing_rule_in_use',
            );
        }

        $assignmentRule->delete();

        return response()->json(['message' => __('support_tickets.routing.deleted')]);
    }

    /**
     * Extend the company scope middleware with pre-validation checks for routing
     * user references and requested branch scope.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensureRoutingUsersInCompanyScope($request);
                        $this->ensureRequestedBranchInScope($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    private function ensureRoutingUsersInCompanyScope(Request $request): void
    {
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->resolveBranchScope(null);
        $routeRule = $request->route('assignmentRule');

        foreach (['assignee_id', 'escalation_target_id'] as $field) {
            $userId = StrictPositiveInt::coerce($request->input($field));

            if ($userId === null) {
                continue;
            }

            if ($routeRule instanceof SupportTicketAssignmentRule
                && StrictPositiveInt::coerce($routeRule->getAttribute($field)) === $userId) {
                continue;
            }

            if (! $this->eligibility->userExists($userId)) {
                continue;
            }

            if (! $this->eligibility->isEligible($userId, $companyId, $allowedBranchId)) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }
        }
    }

    private function ensureRequestedBranchInScope(Request $request): void
    {
        $branchId = StrictPositiveInt::coerce($request->input('branch_id'));

        if ($branchId === null) {
            return;
        }

        $this->ensureRecordInAllowedBranch($branchId, $this->resolveBranchScope(null));
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
