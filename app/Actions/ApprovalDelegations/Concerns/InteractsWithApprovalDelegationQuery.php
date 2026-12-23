<?php

namespace App\Actions\ApprovalDelegations\Concerns;

use App\Domain\ApprovalDelegations\ApprovalDelegationAccess;
use App\Domain\ApprovalDelegations\ApprovalDelegationFilterService;
use App\Models\ApprovalDelegation;
use Illuminate\Database\Eloquent\Builder;

trait InteractsWithApprovalDelegationQuery
{
    private const SORTABLE_FIELDS = [
        'id',
        'delegator_user_id',
        'delegate_user_id',
        'approvable_type',
        'start_date',
        'end_date',
        'is_active',
        'created_at',
        'updated_at',
    ];

    protected function buildFilteredQuery(
        ApprovalDelegationFilterService $filterService,
        array $filters
    ): Builder {
        $query = ApprovalDelegation::query()
            ->with(['delegator:id,name', 'delegate:id,name']);

        if (filled($filters['search'] ?? null)) {
            $filterService->applySearch(
                $query,
                $filters['search'],
                ['reason'],
                [
                    'delegator' => ['name'],
                    'delegate' => ['name'],
                ]
            );
        }

        $filterService->applyAdvancedFilters($query, $filters);
        $this->applyAccessScope($query, $filters);
        $filterService->applySorting(
            $query,
            $filters['sort_by'] ?? 'created_at',
            $filters['sort_direction'] ?? 'desc',
            self::SORTABLE_FIELDS,
        );

        return $query;
    }

    /**
     * Scope akses dari server (perusahaan aktif + kepemilikan); tidak pernah dari input request.
     *
     * @param  Builder<ApprovalDelegation>  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyAccessScope(Builder $query, array $filters): void
    {
        if (isset($filters['scope_company_id'])) {
            $query->whereIn(
                'delegator_user_id',
                app(ApprovalDelegationAccess::class)->userIdsInCompany((int) $filters['scope_company_id'])
            );
        }

        if (isset($filters['scope_participant_user_id'])) {
            $participantId = (int) $filters['scope_participant_user_id'];
            $query->where(function (Builder $participant) use ($participantId): void {
                $participant->where('delegator_user_id', $participantId)
                    ->orWhere('delegate_user_id', $participantId);
            });
        }
    }
}
