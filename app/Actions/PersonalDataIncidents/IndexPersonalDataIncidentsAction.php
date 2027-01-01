<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataIncidents;

use App\Http\Requests\PersonalDataIncidents\IndexPersonalDataIncidentRequest;
use App\Models\PersonalDataIncident;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Daftar insiden data pribadi satu perusahaan; yang terbuka dan paling dekat batas waktu 72 jam muncul lebih dulu (#2282).
 */
final class IndexPersonalDataIncidentsAction
{
    public function execute(IndexPersonalDataIncidentRequest $request, int $companyId, ?int $branchId): LengthAwarePaginator
    {
        $filters = $request->validated();
        $query = PersonalDataIncident::query()->with(PersonalDataIncident::RESOURCE_RELATIONS);
        CompanyQueryScope::apply($query, $companyId);

        $query->when($branchId !== null, fn (Builder $rows) => $rows->where('branch_id', $branchId));

        foreach (['severity', 'status'] as $column) {
            $query->when($filters[$column] ?? null, fn (Builder $rows, string $value) => $rows->where($column, $value));
        }

        $query->when(
            $filters['deadline'] ?? null,
            fn (Builder $rows, string $state) => $rows->scopes(['inDeadlineState' => [$state]]),
        );

        $query->when($filters['search'] ?? null, function (Builder $rows, string $search): void {
            $like = '%' . addcslashes($search, '%_\\') . '%';
            $rows->where(fn (Builder $match) => $match
                ->where('incident_number', 'like', $like)
                ->orWhere('title', 'like', $like)
                ->orWhere('notification_reference', 'like', $like));
        });

        return $query
            ->orderByRaw('case when status in (?, ?, ?) then 0 else 1 end', PersonalDataIncident::OPEN_STATUSES)
            ->orderByRaw('case when status in (?, ?, ?) then deadline_at end', PersonalDataIncident::OPEN_STATUSES)
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));
    }
}
