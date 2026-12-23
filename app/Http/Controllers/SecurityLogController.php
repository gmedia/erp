<?php

namespace App\Http\Controllers;

use App\Actions\SecurityLogs\ExportSecurityLogAction;
use App\Actions\SecurityLogs\IndexSecurityLogAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\SecurityLogs\ExportSecurityLogRequest;
use App\Http\Requests\SecurityLogs\IndexSecurityLogRequest;
use App\Http\Resources\SecurityLogs\SecurityLogCollection;
use Illuminate\Http\JsonResponse;

class SecurityLogController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexSecurityLogRequest $request,
        IndexSecurityLogAction $action,
    ): SecurityLogCollection {
        return new SecurityLogCollection($action->execute($request, $this->activeCompanyId($request)));
    }

    public function export(
        ExportSecurityLogRequest $request,
        ExportSecurityLogAction $action,
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }
}
