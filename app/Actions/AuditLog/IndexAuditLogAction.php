<?php

namespace App\Actions\AuditLog;

use App\Actions\Concerns\InteractsWithAuditTrailIndex;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuditLogs\IndexAuditLogRequest;
use App\Models\PortalAccount;
use App\Models\User;
use App\Support\Company\UserCompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Spatie\Activitylog\Models\Activity;

class IndexAuditLogAction
{
    use InteractsWithAuditTrailIndex;

    public function execute(IndexAuditLogRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $query = Activity::query()->with('causer');
        $this->limitToCompany($query, $companyId);

        $this->applyCreatedAtDateRange($request, $query);

        if ($request->filled('log_name')) {
            $query->where('log_name', $request->log_name);
        }

        if ($request->filled('event')) {
            $query->where('event', $request->event);
        }

        if ($request->filled('subject_type')) {
            // Nama singkat (mis. "JournalEntry") dicocokkan sebagai substring;
            // FQCN penuh dicocokkan persis karena backslash adalah escape LIKE MySQL.
            $subjectType = $request->subject_type;

            if (str_contains($subjectType, '\\')) {
                $query->where('subject_type', $subjectType);
            } else {
                $query->where('subject_type', 'like', '%' . $subjectType);
            }
        }

        if ($request->filled('causer_id')) {
            $query->where('causer_id', $request->causer_id);
        }

        if ($request->filled('subject_id')) {
            $query->where('subject_id', $request->subject_id);
        }

        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';

            $query->where(function (Builder $q) use ($search) {
                $q->where('description', 'like', $search)
                    ->orWhere('subject_id', 'like', $search);
            });
        }

        $this->applyUserSortableOrdering(
            $request,
            $query,
            'activity_log',
            'causer_id',
            'activity_log.causer_id',
        );

        return $this->exportOrPaginate($request, $query);
    }

    /**
     * Baris milik perusahaan pelakunya: user, atau akun portal pelanggan/vendor. Baris tanpa pelaku, termasuk yang
     * akunnya sudah dihapus, milik perusahaan default.
     *
     * @param  Builder<Activity>  $query
     */
    private function limitToCompany(Builder $query, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $query->where(function (Builder $scope) use ($companyId): void {
            // Tipe wajib ikut dicocokkan: id akun portal bisa sama dengan id user perusahaan lain.
            $scope->where(fn (Builder $user) => $user
                ->where('activity_log.causer_type', User::class)
                ->whereIn('activity_log.causer_id', UserCompanyQueryScope::userIds($companyId)));

            $scope->orWhere(fn (Builder $portal) => $portal
                ->where('activity_log.causer_type', PortalAccount::class)
                ->whereIn('activity_log.causer_id', PortalAccount::query()->select('id')->where('company_id', $companyId)));

            if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
                $scope->orWhereNull('activity_log.causer_type')
                    ->orWhereNotIn('activity_log.causer_type', [User::class, PortalAccount::class])
                    ->orWhereDoesntHaveMorph('causer', [User::class, PortalAccount::class]);
            }
        });
    }
}
