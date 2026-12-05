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
    public function execute(User $user, int $perPage = 15): LengthAwarePaginator
    {
        return VehicleLoan::where('requester_id', $user->id)
            ->with(['requester', 'driver.employee', 'vehicleUnit.asset', 'pickup', 'returns'])
            ->orderByDesc('id')
            ->paginate($perPage);
    }
}
