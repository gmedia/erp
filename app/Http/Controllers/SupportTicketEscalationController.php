<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\SupportTickets\IndexSupportTicketEscalationRequest;
use App\Http\Resources\SupportTickets\SupportTicketEscalationResource;
use App\Models\SupportTicketEscalation;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Support ticket SLA escalation history list (#2361).
 */
class SupportTicketEscalationController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /** @var list<string> */
    private const RELATIONS = [
        'branch:id,name',
        'ticket:id,ulid,ticket_number,subject',
        'escalatedTo:id,name',
    ];

    public function index(IndexSupportTicketEscalationRequest $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $search = trim((string) ($request->validated('search') ?? ''));
        $like = '%' . addcslashes($search, '%_\\') . '%';
        $level = (string) ($request->validated('level') ?? '');
        $slaType = (string) ($request->validated('sla_type') ?? '');

        $escalations = SupportTicketEscalation::query()
            ->with(self::RELATIONS)
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when(
                in_array($level, SupportTicketEscalation::LEVELS, true),
                fn (Builder $query) => $query->where('level', $level),
            )
            ->when(
                in_array($slaType, SupportTicketEscalation::SLA_TYPES, true),
                fn (Builder $query) => $query->where('sla_type', $slaType),
            )
            ->when($search !== '', fn (Builder $query) => $query->whereHas(
                'ticket',
                fn (Builder $ticket) => $ticket
                    ->where('ticket_number', 'like', $like)
                    ->orWhere('subject', 'like', $like),
            ))
            ->orderByDesc('triggered_at')
            ->orderByDesc('id')
            ->paginate(min(100, max(1, (int) $request->integer('per_page', 15))));

        return SupportTicketEscalationResource::collection($escalations)->response();
    }

    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }
}
