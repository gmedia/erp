<?php

namespace App\Http\Controllers;

use App\Actions\Reports\GetReportDefaultFiltersAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReportDefaultFiltersController extends Controller
{
    use ResolvesCompanyScope;

    public function index(Request $request, GetReportDefaultFiltersAction $action): JsonResponse
    {
        return response()->json($action->execute($this->activeCompanyId($request)));
    }
}
