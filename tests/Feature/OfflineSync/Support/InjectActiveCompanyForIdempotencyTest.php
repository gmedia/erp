<?php

namespace Tests\Feature\OfflineSync\Support;

use App\Domain\Company\CompanyScopeResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware uji: menyuntikkan perusahaan aktif per request, meniru hasil ResolveCompanyContext.
 * Nilai dibaca dari static agar setiap test bisa berpindah perusahaan.
 */
class InjectActiveCompanyForIdempotencyTest
{
    public static int $companyId = 0;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(CompanyScopeResolver::ATTRIBUTE, self::$companyId);

        return $next($request);
    }
}
