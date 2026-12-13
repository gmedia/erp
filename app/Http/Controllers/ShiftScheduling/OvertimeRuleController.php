<?php

namespace App\Http\Controllers\ShiftScheduling;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\ShiftScheduling\StoreOvertimeRuleRequest;
use App\Http\Requests\ShiftScheduling\UpdateOvertimeRuleRequest;
use App\Models\OvertimeRule;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * CRUD aturan pengali lembur (T6D-PR5, #1395). Permission: shift_schedule.* (aturan lembur dikelola
 * melalui penjadwalan shift). Unik (perusahaan, shift) ditangani 422 bukan 500.
 */
class OvertimeRuleController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $items = OvertimeRule::query()
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $this->activeCompanyId($request)))
            ->orderBy('work_shift_id')
            ->paginate($perPage);

        return response()->json($items);
    }

    public function show(OvertimeRule $overtimeRule): JsonResponse
    {
        return response()->json(['data' => $overtimeRule]);
    }

    public function store(StoreOvertimeRuleRequest $request): JsonResponse
    {
        $rule = $this->persist(fn () => OvertimeRule::query()->create([
            ...$request->validated(),
            'company_id' => $this->activeCompanyId($request),
        ]));

        return response()->json(['data' => $rule], 201);
    }

    public function update(UpdateOvertimeRuleRequest $request, OvertimeRule $overtimeRule): JsonResponse
    {
        $overtimeRule->fill(array_filter($request->validated(), fn ($value) => $value !== null));

        $rule = $this->persist(function () use ($overtimeRule): OvertimeRule {
            $overtimeRule->save();

            return $overtimeRule->refresh();
        });

        return response()->json(['data' => $rule]);
    }

    public function destroy(OvertimeRule $overtimeRule): JsonResponse
    {
        return $this->destroyModel($overtimeRule);
    }

    /**
     * Aturan lembur milik perusahaan lain disembunyikan (404), bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * Pelanggaran unik (perusahaan, shift) dipetakan ke 422 (bukan 500) saat dua permintaan lolos pre-check.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function persist(callable $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw ApiErrorException::translated(422, 'shift_scheduling.overtime_rule_duplicate', 'shift_scheduling.overtime_rule_duplicate');
            }

            throw $exception;
        }
    }
}
