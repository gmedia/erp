<?php

namespace App\Http\Middleware;

use App\Domain\Company\CompanyScopeResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Menetapkan perusahaan aktif request di `$request->attributes` (T4D-PR3a, #1082).
 * Stateless: tidak ada state yang hidup lebih lama dari request (aman untuk Octane).
 */
class ResolveCompanyContext
{
    public function __construct(private readonly CompanyScopeResolver $resolver) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('sanctum');

        // Tanpa user terautentikasi, biarkan lapisan auth menjawab 401 (bukan 403 perusahaan).
        $companyId = $user === null ? null : $this->resolver->resolve($request, $user, includeQuery: false);

        if ($companyId !== null) {
            $request->attributes->set(CompanyScopeResolver::ATTRIBUTE, $companyId);
        } else {
            // Kebersihan Octane: jangan mewarisi atribut dari request sebelumnya / pemanggil lain.
            $request->attributes->remove(CompanyScopeResolver::ATTRIBUTE);
        }

        return $next($request);
    }
}
