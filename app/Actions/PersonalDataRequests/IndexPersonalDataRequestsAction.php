<?php

declare(strict_types=1);

namespace App\Actions\PersonalDataRequests;

use App\Http\Requests\PersonalDataRequests\IndexPersonalDataRequestRequest;
use App\Models\PersonalDataRequest;
use App\Support\Company\CompanyQueryScope;
use App\Support\Privacy\PersonalDataMap;
use App\Support\Privacy\PersonalDataSubjectLocator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Daftar permintaan data pribadi satu perusahaan; yang terbuka dan paling dekat batas waktunya lebih dulu (#2263).
 */
final class IndexPersonalDataRequestsAction
{
    public function __construct(private readonly PersonalDataSubjectLocator $subjects) {}

    public function execute(IndexPersonalDataRequestRequest $request, int $companyId, ?int $branchId): LengthAwarePaginator
    {
        $filters = $request->validated();
        $query = PersonalDataRequest::query()->with(PersonalDataRequest::RESOURCE_RELATIONS);
        CompanyQueryScope::apply($query, $companyId);

        $query->when($branchId !== null, fn (Builder $rows) => $rows->where('branch_id', $branchId));

        foreach (['type', 'status', 'subject_type'] as $column) {
            $query->when($filters[$column] ?? null, fn (Builder $rows, string $value) => $rows->where($column, $value));
        }

        $query->when($filters['deadline'] ?? null, fn (Builder $rows, string $state) => $rows->scopes(['inDeadlineState' => [$state]]));
        $query->when($filters['search'] ?? null, fn (Builder $rows, string $search) => $this->search($rows, $search, $companyId));

        $requests = $query
            ->orderByRaw('case when status in (?, ?, ?) then 0 else 1 end', PersonalDataRequest::OPEN_STATUSES)
            ->orderByRaw('case when status in (?, ?, ?) then due_at end', PersonalDataRequest::OPEN_STATUSES)
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 15));

        $this->loadSubjectNames($requests->getCollection(), $companyId);

        return $requests;
    }

    /**
     * Nama dibaca dari data subjek saat ini, satu query per jenis subjek; tidak ada salinannya di permintaan.
     *
     * @param  Collection<int, PersonalDataRequest>  $requests
     */
    public function loadSubjectNames(Collection $requests, int $companyId): void
    {
        foreach ($requests->groupBy('subject_type') as $subjectType => $group) {
            $names = $this->subjects->query((string) $subjectType, $companyId)
                ->whereKey($group->pluck('subject_id')->unique()->all())
                ->pluck('name', 'id');

            $group->each(function (PersonalDataRequest $request) use ($names): void {
                $request->subjectName = $names[$request->subject_id] ?? null;
            });
        }
    }

    /**
     * @param  Builder<PersonalDataRequest>  $query
     */
    private function search(Builder $query, string $search, int $companyId): void
    {
        $query->where(function (Builder $match) use ($search, $companyId): void {
            $match->where('request_number', 'like', '%' . addcslashes($search, '%_\\') . '%');

            foreach (array_keys(PersonalDataMap::SUBJECTS) as $subjectType) {
                $subjects = $this->subjects->query($subjectType, $companyId);
                PersonalDataSubjectLocator::search($subjects, $search);
                $match->orWhere(fn (Builder $row) => $row
                    ->where('subject_type', $subjectType)
                    ->whereIn('subject_id', $subjects->select('id')));
            }
        });
    }
}
