<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\VehicleDrivers\StoreVehicleDriverRequest;
use App\Http\Requests\VehicleDrivers\UpdateVehicleDriverRequest;
use App\Http\Resources\VehicleDrivers\VehicleDriverResource;
use App\Models\Employee;
use App\Models\VehicleDriver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VehicleDriverController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $drivers = VehicleDriver::query()
            ->with('employee')
            ->forCompany($this->activeCompanyId($request))
            ->orderByDesc('id')
            ->paginate(20);

        return response()->json($drivers);
    }

    public function store(StoreVehicleDriverRequest $request): JsonResponse
    {
        $driver = VehicleDriver::create($request->validated());

        return (new VehicleDriverResource($driver))->response()->setStatusCode(201);
    }

    public function show(VehicleDriver $vehicleDriver): JsonResponse
    {
        return (new VehicleDriverResource($vehicleDriver->load('employee')))->response();
    }

    public function update(UpdateVehicleDriverRequest $request, VehicleDriver $vehicleDriver): JsonResponse
    {
        $vehicleDriver->update($request->validated());

        return (new VehicleDriverResource($vehicleDriver))->response();
    }

    public function destroy(VehicleDriver $vehicleDriver): JsonResponse
    {
        return $this->destroyModel($vehicleDriver);
    }

    protected function payloadReferences(): array
    {
        return [
            'employee_id' => Employee::class,
        ];
    }
}
