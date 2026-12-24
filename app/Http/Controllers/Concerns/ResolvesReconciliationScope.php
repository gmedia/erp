<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Models\BankReconciliation;
use App\Models\JournalEntryLine;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Visibilitas record rekonsiliasi bank (T5B-PR9, #1301).
 *
 * `bank_reconciliations` legacy tidak punya `company_id`; perusahaan diturunkan lewat
 * `ReconciliationCompanyResolver`. Record perusahaan lain dijawab 404 agar keberadaan
 * data lintas tenant tidak bocor.
 *
 * Baris jurnal pada payload (item dan pencocokan manual) wajib milik perusahaan (403) dan cabang
 * pengguna (404); keduanya diperiksa sebelum validasi (#2033).
 */
trait ResolvesReconciliationScope
{
    use GuardsBranchReferences {
        getMiddleware as protected referenceScopeMiddleware;
    }

    /**
     * Middleware controller: visibilitas rekonsiliasi route-bound diperiksa SEBELUM rujukan payload
     * dan FormRequest, sehingga ULID milik perusahaan lain tetap 404 seragam (bukan 403 atau 422
     * yang membocorkan keberadaan data).
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    $bankReconciliation = $request->route('bank_reconciliation');

                    if ($bankReconciliation instanceof BankReconciliation) {
                        $this->assertReconciliationVisible($request, $bankReconciliation);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
            ...$this->referenceScopeMiddleware(),
        ];
    }

    /**
     * Rekonsiliasi bank yang tidak punya `company_id` tetap disaring lewat resolver khusus;
     * record perusahaan lain selalu 404, bukan 403.
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    protected function payloadReferences(): array
    {
        return [
            'journal_entry_line_id' => JournalEntryLine::class,
            'items.*.journal_entry_line_id' => JournalEntryLine::class,
        ];
    }

    protected function branchReferences(): array
    {
        return $this->payloadReferences();
    }

    protected function assertReconciliationVisible(Request $request, BankReconciliation $bankReconciliation): void
    {
        // Cross-tenant 404 diperiksa lebih dulu agar keberadaan record perusahaan lain tidak bocor
        // lewat 403 cabang.
        $companyId = $this->activeCompanyId($request);
        $recordCompanyId = app(ReconciliationCompanyResolver::class)->resolve($bankReconciliation);

        if ($recordCompanyId !== null && $recordCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }

        $this->abortUnlessBranchInScope($bankReconciliation->branch_id);
    }
}
