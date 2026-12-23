<?php

namespace App\Actions\SecurityLogs;

use App\Actions\Concerns\InteractsWithAuditTrailIndex;
use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\SecurityLogs\IndexSecurityLogRequest;
use App\Models\SecurityLog;
use App\Models\User;
use App\Support\Company\UserCompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class IndexSecurityLogAction
{
    use InteractsWithAuditTrailIndex;

    public function execute(IndexSecurityLogRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $query = SecurityLog::query()->with('user');
        $this->limitToCompany($query, $companyId);

        $this->applyCreatedAtDateRange($request, $query);

        if ($request->filled('event')) {
            $query->where('event', $request->event);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->filled('ip_address')) {
            $query->where('ip_address', 'like', $request->ip_address . '%');
        }

        if ($request->filled('search')) {
            $search = '%' . $request->search . '%';

            $query->where(function (Builder $q) use ($search) {
                $q->where('attempted_email', 'like', $search)
                    ->orWhere('ip_address', 'like', $search)
                    ->orWhereHas('user', function (Builder $sq) use ($search) {
                        $sq->where('name', 'like', $search)
                            ->orWhere('email', 'like', $search);
                    });
            });
        }

        $this->applyUserSortableOrdering(
            $request,
            $query,
            'security_logs',
            'user_id',
            'security_logs.user_id',
        );

        return $this->exportOrPaginate($request, $query);
    }

    /**
     * Baris milik perusahaan user-nya. Login gagal tidak menyimpan user, jadi dicocokkan lewat e-mail seperti pada
     * paket audit ITGC. Baris tanpa user yang dikenal milik perusahaan default.
     *
     * @param  Builder<SecurityLog>  $query
     */
    private function limitToCompany(Builder $query, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        $query->where(function (Builder $scope) use ($companyId): void {
            $userIds = UserCompanyQueryScope::userIds($companyId);

            $scope->whereIn('security_logs.user_id', $userIds)
                ->orWhere(fn (Builder $failedLogin) => $failedLogin
                    ->whereNull('security_logs.user_id')
                    ->whereIn('security_logs.attempted_email', User::query()->select('email')->whereIn('id', $userIds)));

            if ($companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
                $scope->orWhere(fn (Builder $unknown) => $unknown
                    ->whereNull('security_logs.user_id')
                    ->where(fn (Builder $email) => $email
                        ->whereNull('security_logs.attempted_email')
                        ->orWhereNotIn('security_logs.attempted_email', User::query()->select('email'))));
            }
        });
    }
}
