<?php

namespace App\Http\Controllers;

use App\Actions\Branches\ExportBranchesAction;
use App\Actions\Branches\IndexBranchesAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Branches\ExportBranchRequest;
use App\Http\Requests\Branches\IndexBranchRequest;
use App\Http\Requests\Branches\StoreBranchRequest;
use App\Http\Requests\Branches\UpdateBranchRequest;
use App\Http\Resources\Branches\BranchCollection;
use App\Http\Resources\Branches\BranchResource;
use App\Models\Branch;
use App\Models\Company;
use App\Models\IntercompanyTransaction;
use App\Models\JobApplicant;
use App\Models\JobVacancy;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\ShiftPattern;
use App\Models\ShiftSwapRequest;
use App\Models\SubcontractOrder;
use App\Models\WorkCenter;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Http\JsonResponse;

/**
 * Controller for branch management operations.
 *
 * Handles CRUD operations and export functionality for branches.
 */
class BranchController extends Controller
{
    use ResolvesCompanyScope;

    /**
     * Display a listing of the branches.
     *
     * Supports pagination, search filtering, and sorting. Hanya cabang perusahaan aktif; pemegang `view_all_companies`
     * bisa meminta semuanya dengan `all_companies=1` (formulir karyawan, untuk mutasi antar perusahaan).
     */
    public function index(IndexBranchRequest $request): JsonResponse
    {
        $allCompanies = $request->boolean('all_companies')
            && $this->companyScopeResolver()->userCanViewAllCompanies($request->user());
        $branches = (new IndexBranchesAction($allCompanies ? null : $this->activeCompanyId($request)))->execute($request);

        return (new BranchCollection($branches))->response();
    }

    /**
     * Store a newly created branch in storage.
     */
    public function store(StoreBranchRequest $request): JsonResponse
    {
        // Cabang baru mengikuti perusahaan aktif request; bila tidak ada, pakai perusahaan default.
        $branch = Branch::create([
            ...$request->validated(),
            'company_id' => app(CompanyScopeResolver::class)->resolve($request)
                ?? Company::query()->orderByDesc('is_default')->orderBy('id')->value('id'),
        ]);

        return (new BranchResource($branch))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified branch.
     */
    public function show(Branch $branch): JsonResponse
    {
        return (new BranchResource($branch))->response();
    }

    /**
     * Update the specified branch in storage.
     */
    public function update(UpdateBranchRequest $request, Branch $branch): JsonResponse
    {
        $validated = $request->validated();
        unset($validated[StaleRecordGuard::FIELD]);

        StaleRecordGuard::updateIfCurrent(
            $branch,
            $request->validated(),
            fn (Branch $locked) => $locked->update($validated),
        );

        return (new BranchResource($branch->refresh()))->response();
    }

    /**
     * Remove the specified branch from storage.
     */
    public function destroy(Branch $branch): JsonResponse
    {
        if (IntercompanyTransaction::referencesMaster('branch', (int) $branch->id)) {
            throw ApiErrorException::translated(422, 'intercompany.in_use', 'intercompany.in_use');
        }

        // FK qc_inspection_plans/qc_inspections.branch_id RESTRICT: 422 in-use, bukan 500.
        if (QcInspectionPlan::query()->where('branch_id', $branch->id)->exists()
            || QcInspection::query()->where('branch_id', $branch->id)->exists()) {
            throw ApiErrorException::translated(422, 'qc.branch_in_use', 'qc_api.branch_in_use');
        }

        // FK subcontract_orders.branch_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (SubcontractOrder::query()->where('branch_id', $branch->id)->exists()) {
            throw ApiErrorException::translated(422, 'branch.has_subcontract_orders', 'branch.cannot_delete_has_subcontract_orders');
        }

        // FK work_centers.branch_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (WorkCenter::query()->where('branch_id', $branch->id)->exists()) {
            throw ApiErrorException::translated(422, 'branch.has_work_centers', 'branch.cannot_delete_has_work_centers');
        }

        // FK shift_patterns/shift_swap_requests.branch_id bersifat RESTRICT (T6D-PR5): tolak 422, bukan 500.
        if (ShiftPattern::query()->where('branch_id', $branch->id)->exists()) {
            throw ApiErrorException::translated(422, 'branch.has_shift_patterns', 'branch.cannot_delete_has_shift_patterns');
        }

        if (ShiftSwapRequest::query()->where('branch_id', $branch->id)->exists()) {
            throw ApiErrorException::translated(422, 'branch.has_shift_swap_requests', 'branch.cannot_delete_has_shift_swap_requests');
        }

        // FK job_vacancies/job_applicants.branch_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (JobVacancy::query()->where('branch_id', $branch->id)->exists()
            || JobApplicant::query()->where('branch_id', $branch->id)->exists()) {
            throw ApiErrorException::translated(422, 'recruitment.branch_in_use', 'recruitment.branch_in_use');
        }

        return $this->destroyModel($branch);
    }

    /**
     * Export branches to Excel based on filters.
     */
    public function export(ExportBranchRequest $request): JsonResponse
    {
        return (new ExportBranchesAction($this->activeCompanyId($request)))->execute($request);
    }
}
