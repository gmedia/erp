<?php

namespace App\Http\Controllers;

use App\Actions\SupportTickets\SupportTicketAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\SupportTickets\StoreSupportTicketCommentRequest;
use App\Http\Requests\SupportTickets\StoreSupportTicketRequest;
use App\Http\Requests\SupportTickets\TransitionSupportTicketRequest;
use App\Http\Requests\SupportTickets\UpdateSupportTicketRequest;
use App\Http\Resources\SupportTickets\SupportTicketCommentResource;
use App\Http\Resources\SupportTickets\SupportTicketResource;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\SalesOrder;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\Company\CompanyQueryScope;
use App\Support\Company\EmployeeCompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff customer support ticket management (#2291).
 *
 * Scoped strictly by active company and branch; public routes bind on ULID only.
 * Records from another company or branch return 404. Foreign write references return 403 before validation.
 */
class SupportTicketController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as baseCompanyScopeMiddleware;
    }

    public function __construct(
        private readonly SupportTicketAction $tickets,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $companyId = $this->activeCompanyId($request);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = is_string($request->query('search')) ? trim($request->query('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $status = $this->stringQuery($request, 'status');
        $priority = $this->stringQuery($request, 'priority');
        $category = $this->stringQuery($request, 'category');
        $slaState = $this->stringQuery($request, 'sla_state');

        $tickets = SupportTicket::query()
            ->with(SupportTicket::RESOURCE_RELATIONS)
            ->withCount('comments')
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $companyId))
            ->when($scopedBranchId !== null, fn (Builder $q) => $q->where('branch_id', $scopedBranchId))
            ->when(in_array($status, SupportTicket::STATUSES, true), fn (Builder $q) => $q->where('status', $status))
            ->when(in_array($priority, SupportTicket::PRIORITIES, true), fn (Builder $q) => $q->where('priority', $priority))
            ->when(in_array($category, SupportTicket::CATEGORIES, true), fn (Builder $q) => $q->where('category', $category))
            ->when(in_array($slaState, SupportTicket::SLA_STATES, true), fn (Builder $q) => $q->inSlaState($slaState))
            ->when(is_numeric($request->query('assigned_to_user_id')), fn (Builder $q) => $q->where('assigned_to_user_id', (int) $request->query('assigned_to_user_id')))
            ->when(is_numeric($request->query('customer_id')), fn (Builder $q) => $q->where('customer_id', (int) $request->query('customer_id')))
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $sub) => $sub
                ->where('ticket_number', 'like', $term)
                ->orWhere('subject', 'like', $term)
                ->orWhere('description', 'like', $term)
                ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', $term))))
            ->orderByDesc('id')
            ->paginate($perPage);

        return SupportTicketResource::collection($tickets)->response();
    }

    public function store(StoreSupportTicketRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $allowedBranchId = $this->resolveBranchScope(null);

        $branchId = $this->resolveBranchId($validated, $allowedBranchId);
        $validated = $this->validateAndAlignLinks($validated, null, $allowedBranchId);

        if ($branchId === null && isset($validated['customer_id'])) {
            $branchId = Customer::query()->whereKey((int) $validated['customer_id'])->value('branch_id');
        }

        $ticket = $this->tickets->create(
            data: $validated,
            companyId: $companyId,
            branchId: $branchId !== null ? (int) $branchId : null,
            staffActor: $this->actor($request),
        );

        return $this->presentDetail($ticket, 201);
    }

    public function show(SupportTicket $supportTicket): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($supportTicket->branch_id, $this->resolveBranchScope(null));

        return $this->presentDetail($supportTicket);
    }

    public function update(UpdateSupportTicketRequest $request, SupportTicket $supportTicket): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->ensureRecordInAllowedBranch($supportTicket->branch_id, $allowedBranchId);

        $validated = $request->validated();
        $validated = $this->validateAndAlignLinks($validated, $supportTicket, $allowedBranchId);

        $updated = $this->tickets->update($supportTicket, $validated);

        return $this->presentDetail($updated);
    }

    public function destroy(SupportTicket $supportTicket): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($supportTicket->branch_id, $this->resolveBranchScope(null));
        $this->tickets->delete($supportTicket);

        return response()->json(['message' => __('support_tickets.deleted')]);
    }

    /**
     * Extend ResolvesCompanyScope middleware with pre-validation checks for assigned_to_user_id
     * (users do not have a direct company_id column) and branch_id scope on store.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->baseCompanyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensureAssigneeInCompanyScope($request);
                    }

                    if ($request->isMethod('POST') && $request->route()?->getActionMethod() === 'store') {
                        $branchId = StrictPositiveInt::coerce($request->input('branch_id'));
                        if ($branchId !== null) {
                            $this->ensureRecordInAllowedBranch($branchId, $this->resolveBranchScope(null));
                        }
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    public function transition(TransitionSupportTicketRequest $request, SupportTicket $supportTicket): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($supportTicket->branch_id, $this->resolveBranchScope(null));

        $updated = $this->tickets->transition($supportTicket, (string) $request->validated('status'));

        return $this->presentDetail($updated);
    }

    public function storeComment(StoreSupportTicketCommentRequest $request, SupportTicket $supportTicket): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($supportTicket->branch_id, $this->resolveBranchScope(null));

        $comment = $this->tickets->addStaffComment(
            ticket: $supportTicket,
            actor: $this->actor($request),
            body: (string) $request->validated('body'),
            isInternal: $request->boolean('is_internal'),
        );

        $comment->load('authorUser:id,name');

        return (new SupportTicketCommentResource($comment))->response()->setStatusCode(201);
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * @return array<string, class-string<Model>>
     */
    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'customer_invoice_id' => CustomerInvoice::class,
            'sales_order_id' => SalesOrder::class,
        ];
    }

    private function ensureAssigneeInCompanyScope(Request $request): void
    {
        $assigneeId = StrictPositiveInt::coerce($request->input('assigned_to_user_id'));

        if ($assigneeId === null) {
            return;
        }

        $routeTicket = $request->route('supportTicket');
        if ($routeTicket instanceof SupportTicket && (int) $routeTicket->assigned_to_user_id === $assigneeId) {
            return;
        }

        $user = User::query()
            ->whereKey($assigneeId)
            ->with(['employee:id,user_id', 'employee.currentEmployment:id,employee_id,branch_id'])
            ->first();

        if ($user === null) {
            return;
        }

        $employee = $user->employee;

        if ($employee === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $companyId = $this->activeCompanyId($request);
        $inCompany = Employee::query()
            ->whereKey($employee->id)
            ->tap(fn (Builder $q) => EmployeeCompanyQueryScope::apply($q, $companyId))
            ->exists();

        if (! $inCompany) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null) {
            $employeeBranchId = $employee->currentEmployment?->branch_id;

            if ($employeeBranchId === null || (int) $employeeBranchId !== $allowedBranchId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function resolveBranchId(array $validated, ?int $allowedBranchId): ?int
    {
        if ($allowedBranchId !== null) {
            return $allowedBranchId;
        }

        return isset($validated['branch_id']) ? (int) $validated['branch_id'] : null;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function validateAndAlignLinks(array $validated, ?SupportTicket $existing, ?int $allowedBranchId): array
    {
        $customerId = array_key_exists('customer_id', $validated)
            ? ($validated['customer_id'] !== null ? (int) $validated['customer_id'] : null)
            : $existing?->customer_id;

        if (isset($validated['customer_id']) && $allowedBranchId !== null) {
            $branchId = Customer::query()->whereKey((int) $validated['customer_id'])->value('branch_id');
            if ($branchId === null || (int) $branchId !== $allowedBranchId) {
                throw ValidationException::withMessages([
                    'customer_id' => [__('support_tickets.error.link_not_in_branch')],
                ]);
            }
        }

        if (isset($validated['customer_invoice_id'])) {
            $invoice = CustomerInvoice::query()->whereKey((int) $validated['customer_invoice_id'])->first(['id', 'customer_id', 'branch_id']);
            if ($invoice !== null && $allowedBranchId !== null && (int) $invoice->branch_id !== $allowedBranchId) {
                throw ValidationException::withMessages([
                    'customer_invoice_id' => [__('support_tickets.error.link_not_in_branch')],
                ]);
            }
            if ($invoice !== null && $customerId !== null && (int) $invoice->customer_id !== $customerId) {
                throw ValidationException::withMessages([
                    'customer_invoice_id' => [__('support_tickets.error.invoice_customer_mismatch')],
                ]);
            }
            if ($invoice !== null && $customerId === null) {
                $customerId = (int) $invoice->customer_id;
                $validated['customer_id'] = $customerId;
            }
        }

        if (isset($validated['sales_order_id'])) {
            $order = SalesOrder::query()->whereKey((int) $validated['sales_order_id'])->first(['id', 'customer_id', 'branch_id']);
            if ($order !== null && $allowedBranchId !== null && (int) $order->branch_id !== $allowedBranchId) {
                throw ValidationException::withMessages([
                    'sales_order_id' => [__('support_tickets.error.link_not_in_branch')],
                ]);
            }
            if ($order !== null && $customerId !== null && (int) $order->customer_id !== $customerId) {
                throw ValidationException::withMessages([
                    'sales_order_id' => [__('support_tickets.error.order_customer_mismatch')],
                ]);
            }
            if ($order !== null && $customerId === null) {
                $validated['customer_id'] = (int) $order->customer_id;
            }
        }

        return $validated;
    }

    private function stringQuery(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim($value) : '';
    }

    private function presentDetail(SupportTicket $ticket, int $status = 200): JsonResponse
    {
        $ticket->load(SupportTicket::DETAIL_RELATIONS);

        return (new SupportTicketResource($ticket))->response()->setStatusCode($status);
    }

    private function actor(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
