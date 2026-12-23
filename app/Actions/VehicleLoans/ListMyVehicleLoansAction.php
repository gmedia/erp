<?php

namespace App\Actions\VehicleLoans;

use App\Models\User;
use App\Models\VehicleLoan;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Daftar peminjaman kendaraan milik seorang user (requester_id = $user->id).
 *
 * Tidak membaca Auth::* — caller wajib meneruskan user secara eksplisit,
 * sehingga aman dipanggil dari queue worker maupun tool Asisten AI.
 */
class ListMyVehicleLoansAction
{
    /**
     * @param  int|null  $companyId  Perusahaan aktif request; null (tool Asisten AI) = tanpa batas perusahaan.
     * @return LengthAwarePaginator<int, VehicleLoan>
     */
    public function execute(User $user, int $perPage = 15, ?string $status = null, ?int $companyId = null): LengthAwarePaginator
    {
        return VehicleLoan::where('requester_id', $user->id)
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->with(['requester', 'branch', 'driver.employee', 'vehicleUnit.asset', 'pickup', 'returns'])
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
