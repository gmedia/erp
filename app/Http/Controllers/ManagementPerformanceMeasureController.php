<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Reports\ManagementPerformanceMeasureRequest;
use App\Http\Resources\Reports\ManagementPerformanceMeasureResource;
use App\Models\Account;
use App\Models\ManagementPerformanceMeasure;
use App\Services\Accounting\IncomeStatementCategoryResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ManagementPerformanceMeasureController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $query = ManagementPerformanceMeasure::query()->ordered();
        CompanyQueryScope::apply($query, $this->activeCompanyId($request));

        if ($request->boolean('active_only')) {
            $query->active();
        }

        return ManagementPerformanceMeasureResource::collection($query->get())->response();
    }

    public function store(ManagementPerformanceMeasureRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);

        $measure = ManagementPerformanceMeasure::query()->create($validated);

        return (new ManagementPerformanceMeasureResource($measure))
            ->response()
            ->setStatusCode(201);
    }

    public function show(ManagementPerformanceMeasure $managementPerformanceMeasure): JsonResponse
    {
        return (new ManagementPerformanceMeasureResource($managementPerformanceMeasure))->response();
    }

    public function update(
        ManagementPerformanceMeasureRequest $request,
        ManagementPerformanceMeasure $managementPerformanceMeasure,
    ): JsonResponse {
        $validated = $request->validated();
        unset($validated['company_id']);

        $managementPerformanceMeasure->update($validated);

        return (new ManagementPerformanceMeasureResource($managementPerformanceMeasure->refresh()))->response();
    }

    public function destroy(ManagementPerformanceMeasure $managementPerformanceMeasure): JsonResponse
    {
        $managementPerformanceMeasure->delete();

        return response()->json(null, 204);
    }

    public function accounts(Request $request): JsonResponse
    {
        $this->activeCompanyId($request);
        $fiscalYearId = $request->integer('fiscal_year_id');

        $query = Account::query()
            ->whereHas('coaVersion', function ($coaQuery) use ($fiscalYearId): void {
                $coaQuery->where('status', 'active');

                if ($fiscalYearId > 0) {
                    $coaQuery->where('fiscal_year_id', $fiscalYearId);
                }
            })
            ->whereIn('type', IncomeStatementCategoryResolver::ACCOUNT_TYPES)
            ->where('is_active', true)
            ->orderBy('code')
            ->orderByDesc('id');

        $rows = $query->get(['code', 'name', 'type'])
            ->unique('code')
            ->values()
            ->map(static fn (Account $account): array => [
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type,
            ]);

        return response()->json(['data' => $rows]);
    }
}
