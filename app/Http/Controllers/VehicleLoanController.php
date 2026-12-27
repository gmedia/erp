<?php

namespace App\Http\Controllers;

use App\Actions\VehicleLoans\ExportVehicleLoansAction;
use App\Actions\VehicleLoans\GenerateVehicleLoanCodeAction;
use App\Actions\VehicleLoans\HandoverVehicleLoanKeyAction;
use App\Actions\VehicleLoans\ListMyVehicleLoansAction;
use App\Actions\VehicleLoans\ReviewVehicleLoanAssignmentAction;
use App\Actions\VehicleLoans\StoreVehicleLoanPickupAction;
use App\Actions\VehicleLoans\StoreVehicleLoanReturnAction;
use App\Actions\VehicleLoans\SubmitVehicleLoanAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\VehicleLoans\ExportVehicleLoansRequest;
use App\Http\Requests\VehicleLoans\HandoverVehicleLoanKeyRequest;
use App\Http\Requests\VehicleLoans\IndexVehicleLoanRequest;
use App\Http\Requests\VehicleLoans\ReviewVehicleLoanAssignmentRequest;
use App\Http\Requests\VehicleLoans\StoreVehicleLoanPickupRequest;
use App\Http\Requests\VehicleLoans\StoreVehicleLoanRequest;
use App\Http\Requests\VehicleLoans\StoreVehicleLoanReturnRequest;
use App\Http\Requests\VehicleLoans\UpdateVehicleLoanRequest;
use App\Http\Resources\VehicleLoans\VehicleLoanResource;
use App\Models\ApprovalRequest;
use App\Models\VehicleDriver;
use App\Models\VehicleLoan;
use App\Models\VehicleLoanPickup;
use App\Models\VehicleUnit;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class VehicleLoanController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(IndexVehicleLoanRequest $request): AnonymousResourceCollection
    {
        $query = VehicleLoan::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->with(['requester', 'department', 'driver.employee', 'vehicleUnit.asset', 'pickup', 'returns'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when(
                $request->filled('date_from'),
                fn ($q) => $q->whereDate('start_at', '>=', $request->date('date_from')),
            )
            ->when(
                $request->filled('date_to'),
                fn ($q) => $q->whereDate('end_at', '<=', $request->date('date_to')),
            )
            ->when($request->boolean('mine'), fn ($q) => $q->where('requester_id', Auth::id()))
            ->when(
                $this->resolveBranchFromRequest($request) !== null,
                fn ($q) => $q->where('branch_id', $this->resolveBranchFromRequest($request)),
            )
            ->orderByDesc('id');

        return VehicleLoanResource::collection($query->paginate($request->integer('per_page', 15)));
    }

    public function store(StoreVehicleLoanRequest $request, GenerateVehicleLoanCodeAction $generateCode): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $employment = Auth::user()?->employee?->currentEmployment;
        $branchId = $employment?->branch_id;

        // Pemegang view_all_companies bisa meminjam di perusahaan lain; cabang penempatannya tidak ikut ke sana.
        if ($branchId !== null && $this->branchCompanyId($branchId) !== $companyId) {
            $branchId = null;
        }

        $loan = DB::transaction(fn () => VehicleLoan::create([
            ...$request->validated(),
            'code' => $generateCode->execute(now()),
            'requester_id' => Auth::id(),
            'department_id' => $employment?->department_id,
            'branch_id' => $branchId,
            'company_id' => $companyId,
            'status' => 'draft',
        ]));

        return (new VehicleLoanResource($loan))->response()->setStatusCode(201);
    }

    public function show(VehicleLoan $vehicleLoan): JsonResponse
    {
        $this->authorizeLoan('view', $vehicleLoan);

        return (new VehicleLoanResource($vehicleLoan->load([
            'requester', 'department', 'branch', 'company', 'driver.employee', 'vehicleUnit.asset',
            'pickup', 'returns', 'approvalRequests.steps.flowStep.user', 'activityLogs.actor',
        ])))->response();
    }

    public function update(UpdateVehicleLoanRequest $request, VehicleLoan $vehicleLoan): JsonResponse
    {
        $this->authorizeLoan('update', $vehicleLoan);

        if ($vehicleLoan->status !== 'draft') {
            throw ApiErrorException::translated(
                422,
                'vehicle_loan.not_draft',
                'vehicle_loan_api.only_draft_can_be_updated',
            );
        }

        $vehicleLoan->update($request->validated());

        return (new VehicleLoanResource($vehicleLoan))->response();
    }

    public function destroy(VehicleLoan $vehicleLoan): JsonResponse
    {
        $this->authorizeLoan('delete', $vehicleLoan);

        if (! in_array($vehicleLoan->status, ['draft', 'rejected'], true)) {
            throw ApiErrorException::translated(
                422,
                'vehicle_loan.not_cancellable',
                'vehicle_loan_api.only_draft_or_rejected_can_be_cancelled',
            );
        }

        $vehicleLoan->update(['status' => 'cancelled']);

        return response()->json(['message' => __('vehicle_loan_api.cancelled')]);
    }

    public function assignmentOptions(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);

        return response()->json([
            'drivers' => VehicleDriver::query()
                ->forCompany($companyId)
                ->where('is_active', true)
                ->with('employee')
                ->orderBy('id')
                ->get()
                ->map(fn (VehicleDriver $driver): array => [
                    'id' => $driver->id,
                    'name' => $driver->employee->name,
                    'license_expiry' => $driver->license_expiry?->toDateString(),
                ]),
            'units' => VehicleUnit::query()
                ->forCompany($companyId)
                ->where('is_active', true)
                ->with('asset')
                ->orderBy('id')
                ->get()
                ->map(fn (VehicleUnit $unit): array => [
                    'id' => $unit->id,
                    'plate_number' => $unit->plate_number,
                    'vehicle_type' => $unit->vehicle_type,
                ]),
        ]);
    }

    public function mobileConfig(): JsonResponse
    {
        return response()->json([
            'public_base_url' => config('vehicle_loan.public_base_url'),
            'deep_link_scheme' => trim((string) config('vehicle_loan.deep_link_scheme')) ?: null,
            'deep_link_paths' => config('vehicle_loan.deep_link_paths'),
            'web_paths' => config('vehicle_loan.qr_paths'),
            'qr_paths' => config('vehicle_loan.qr_paths'),
            'photo_max_mb' => (int) config('vehicle_loan.photo_max_mb'),
        ]);
    }

    public function export(
        ExportVehicleLoansRequest $request,
        ExportVehicleLoansAction $action,
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    public function submit(
        VehicleLoan $vehicleLoan,
        SubmitVehicleLoanAction $action,
    ): JsonResponse {
        $this->authorizeRequester($vehicleLoan);

        $this->businessRule(fn () => $action->execute($vehicleLoan));

        return (new VehicleLoanResource($vehicleLoan->fresh()))->response();
    }

    public function reviewAssignment(
        ReviewVehicleLoanAssignmentRequest $request,
        VehicleLoan $vehicleLoan,
        ReviewVehicleLoanAssignmentAction $action,
    ): JsonResponse {
        /** @var ApprovalRequest|null $approval */
        $approval = $vehicleLoan->approvalRequests()->latest()->first();

        if (! $approval) {
            throw ApiErrorException::translated(
                404,
                'vehicle_loan.approval_request_not_found',
                'vehicle_loan_api.approval_request_not_found',
            );
        }

        $action->execute($vehicleLoan, $approval, $request->validated());

        return (new VehicleLoanResource($vehicleLoan->fresh()))->response();
    }

    public function my(Request $request, ListMyVehicleLoansAction $action): AnonymousResourceCollection
    {
        return VehicleLoanResource::collection(
            $action->execute($request->user(), companyId: $this->activeCompanyId($request)),
        );
    }

    public function securityQueue(Request $request): AnonymousResourceCollection
    {
        $branchId = $this->resolveBranchFromRequest($request);

        $query = VehicleLoan::whereIn('status', ['approved', 'pickup_done'])
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->with([
                'requester',
                'department',
                'driver.employee',
                'vehicleUnit.asset',
                'pickup',
                'approvalRequests.steps.flowStep.user',
            ]);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        $loans = $query->orderBy('start_at')->paginate(20);

        return VehicleLoanResource::collection($loans);
    }

    /**
     * Loans the active requester may pick up right now.
     *
     * Mirrors StoreVehicleLoanPickupAction authorization: only the loan's
     * requester can submit a pickup, and only approved loans without an
     * existing pickup are actionable.
     */
    public function pickupQueue(Request $request): AnonymousResourceCollection
    {
        $query = VehicleLoan::query()
            ->tap(fn (Builder $q) => CompanyQueryScope::apply($q, $this->activeCompanyId($request)))
            ->with(['requester', 'department', 'driver.employee', 'vehicleUnit.asset', 'pickup'])
            ->where('requester_id', Auth::id())
            ->where('status', 'approved')
            ->whereDoesntHave('pickup')
            ->orderBy('start_at');

        $perPage = min(max($request->integer('per_page', 50), 1), 100);

        return VehicleLoanResource::collection($query->paginate($perPage));
    }

    public function storePickup(
        StoreVehicleLoanPickupRequest $request,
        VehicleLoan $vehicleLoan,
        StoreVehicleLoanPickupAction $action,
    ): JsonResponse {
        $this->authorizeRequester($vehicleLoan);

        $pickup = $this->businessRule(fn () => $action->execute($vehicleLoan, $request->validated()));

        return response()->json($pickup, 201);
    }

    public function handoverKey(
        HandoverVehicleLoanKeyRequest $request,
        VehicleLoanPickup $vehicleLoanPickup,
        HandoverVehicleLoanKeyAction $action,
    ): JsonResponse {
        $this->authorizePickupBranch($vehicleLoanPickup);

        $this->businessRule(fn () => $action->execute($vehicleLoanPickup));

        return response()->json($vehicleLoanPickup->fresh());
    }

    public function storeReturn(
        StoreVehicleLoanReturnRequest $request,
        VehicleLoanPickup $vehicleLoanPickup,
        StoreVehicleLoanReturnAction $action,
    ): JsonResponse {
        $this->authorizeRequester($vehicleLoanPickup->loan);

        $return = $this->businessRule(fn () => $action->execute($vehicleLoanPickup, $request->validated()));

        return response()->json($return, 201);
    }

    protected function payloadReferences(): array
    {
        return [
            'driver_id' => VehicleDriver::class,
            'vehicle_unit_id' => VehicleUnit::class,
        ];
    }

    /**
     * Translate business-rule violations into 422 responses.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function businessRule(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['business_rule' => $exception->getMessage()]);
        }
    }

    /**
     * Security hanya boleh menyerahkan kunci untuk pickup di cabangnya sendiri
     * (pola yang sama dengan securityQueue via ResolvesBranchScope).
     */
    private function authorizePickupBranch(VehicleLoanPickup $pickup): void
    {
        $scopedBranchId = $this->resolveBranchScope(null);

        if ($scopedBranchId === null) {
            return;
        }

        if ($pickup->loan->branch_id !== $scopedBranchId) {
            throw ApiErrorException::translated(
                403,
                'vehicle_loan.access_denied',
                'vehicle_loan_api.access_denied',
            );
        }
    }

    /**
     * Memanggil VehicleLoanPolicy dan merespons 403 dengan error_code yang
     * konsisten dengan authorizeRequester (bukan respons default AuthorizationException).
     */
    private function authorizeLoan(string $ability, VehicleLoan $loan): void
    {
        if (Gate::forUser(Auth::user())->denies($ability, $loan)) {
            throw ApiErrorException::translated(
                403,
                'vehicle_loan.access_denied',
                'vehicle_loan_api.access_denied',
            );
        }
    }

    private function authorizeRequester(VehicleLoan $loan): void
    {
        if ($loan->requester_id !== Auth::id()) {
            throw ApiErrorException::translated(
                403,
                'vehicle_loan.only_requester_can_perform_action',
                'vehicle_loan_api.only_requester_can_perform_action',
            );
        }
    }
}
