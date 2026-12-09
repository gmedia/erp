<?php

namespace App\Actions\ApprovalDelegations\Concerns;

use App\Domain\ApprovalDelegations\ApprovalDelegationAccess;
use App\Domain\ApprovalDelegations\ApprovalDelegationFilterService;
use App\Models\ApprovalDelegation;
use Illuminate\Database\Eloquent\Builder;

trait InteractsWithApprovalDelegationQuery
{
    protected function buildFilteredQuery(
        ApprovalDelegationFilterService $filterService,
        array $filters,
        array $sortableFields
    ): Builder {
        $query = ApprovalDelegation::query()
            ->with(['delegator:id,name', 'delegate:id,name']);

        if (! empty($filters['search'])) {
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
            $sortableFields,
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
