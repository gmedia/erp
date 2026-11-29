<?php

namespace App\Http\Controllers;

use App\Actions\Reports\GetReportDefaultFiltersAction;
use Illuminate\Http\JsonResponse;

class ReportDefaultFiltersController extends Controller
{
    public function index(GetReportDefaultFiltersAction $action): JsonResponse
    {
        return response()->json($action->execute());
    }
}
