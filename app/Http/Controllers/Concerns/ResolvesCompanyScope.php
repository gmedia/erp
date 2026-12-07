<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use Illuminate\Http\Request;

/**
 * Helper controller untuk perusahaan aktif (T4D-PR3a, #1082). Nilai berasal dari middleware
 * `ResolveCompanyContext`; bila belum ada (mis. rute di luar grup API), di-resolve ulang dari request.
 */
trait ResolvesCompanyScope
{
    protected function activeCompanyId(Request $request): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($request);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    /**
     * Tolak 403 bila $companyId (mis. milik record) bukan perusahaan aktif request.
     */
    protected function abortUnlessCompanyInScope(Request $request, ?int $companyId): void
    {
        if ($companyId === null) {
            return;
        }

        if ($companyId !== $this->activeCompanyId($request)) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }
}
