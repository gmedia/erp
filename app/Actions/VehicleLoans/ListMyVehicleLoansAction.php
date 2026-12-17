<?php

namespace App\Actions\VehicleLoans;

use App\Models\User;
use App\Models\VehicleLoan;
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
     * @return LengthAwarePaginator<int, VehicleLoan>
     */
    public function execute(User $user, int $perPage = 15, ?string $status = null): LengthAwarePaginator
    {
        return VehicleLoan::where('requester_id', $user->id)
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->with(['requester', 'branch', 'driver.employee', 'vehicleUnit.asset', 'pickup', 'returns'])
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
