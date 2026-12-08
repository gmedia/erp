<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Warehouse;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Helper controller untuk perusahaan aktif (T4D-PR3a, #1082). Nilai berasal dari middleware
 * `ResolveCompanyContext`; bila belum ada (mis. rute di luar grup API), di-resolve ulang dari request.
 */
trait ResolvesCompanyScope
{
    /**
     * Middleware controller (T4D-PR3b, #1121): record route-bound milik perusahaan lain ditolak 403
     * `company.scope_forbidden` SEBELUM FormRequest divalidasi (anti-oracle 422 lintas perusahaan) dan
     * sebelum aksi mutasi apa pun. Record tanpa `company_id` (data bersama/legacy) lolos.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [[
            'middleware' => function (Request $request, Closure $next): Response {
                // Payload tulis (cabang/gudang) diperiksa SEBELUM FormRequest divalidasi: id milik perusahaan
                // lain -> 403 seragam, bukan 422 `exists` yang membocorkan keberadaan data.
                if (! $request->isMethodSafe()) {
                    $this->ensurePayloadInCompanyScope($request, $request->all());
                }

                foreach ($request->route()?->parameters() ?? [] as $parameter) {
                    if ($parameter instanceof Model && array_key_exists('company_id', $parameter->getAttributes())) {
                        $companyId = $parameter->getAttribute('company_id');
                        // Baris legacy tanpa company_id = perusahaan default (selaras filter daftar & backfill).
                        $recordCompanyId = $companyId !== null ? (int) $companyId : app(CompanyScopeResolver::class)->defaultCompanyId();

                        if ($this->hidesForeignCompanyRecords() && $recordCompanyId !== null && $recordCompanyId !== $this->activeCompanyId($request)) {
                            throw new NotFoundHttpException;
                        }

                        $this->abortUnlessCompanyInScope($request, $recordCompanyId);
                    }
                }

                return $next($request);
            },
            'options' => [],
        ]];
    }

    /**
     * Controller yang kontraknya menyembunyikan keberadaan record perusahaan lain (404, bukan 403)
     * meng-override ini menjadi true (mis. profitabilitas & serapan tenaga kerja proyek, #1105).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return false;
    }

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

    /**
     * Isi `company_id` payload tulis dengan perusahaan aktif (T4D-PR3b, #1121). Kepemilikan cabang/gudang
     * payload sudah dijaga middleware controller sebelum validasi.
     *
     * @param  array<string, mixed>  $validated
     */
    protected function stampActiveCompany(Request $request, array &$validated): int
    {
        $companyId = $this->activeCompanyId($request);
        $validated['company_id'] = $companyId;

        return $companyId;
    }

    /**
     * Cabang/gudang pada payload tulis yang milik perusahaan lain ditolak 403 `company.scope_forbidden`
     * (fail-closed). Cabang/gudang tanpa `company_id` (data legacy) dianggap milik perusahaan aktif.
     * Dipanggil middleware controller untuk semua request non-baca sebelum validasi.
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        foreach (['branch_id', 'from_branch_id'] as $key) {
            if (! empty($validated[$key]) && is_numeric($validated[$key])) {
                $this->abortUnlessCompanyInScope($request, $this->branchCompanyId((int) $validated[$key]));
            }
        }

        foreach (['warehouse_id', 'from_warehouse_id', 'to_warehouse_id'] as $key) {
            if (! empty($validated[$key]) && is_numeric($validated[$key])) {
                $this->abortUnlessCompanyInScope($request, $this->warehouseCompanyId((int) $validated[$key]));
            }
        }
    }

    private function branchCompanyId(int $branchId): ?int
    {
        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        return $companyId !== null ? (int) $companyId : null;
    }

    private function warehouseCompanyId(int $warehouseId): ?int
    {
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            return null;
        }

        $companyId = $warehouse->company_id ?? ($warehouse->branch_id !== null ? $this->branchCompanyId((int) $warehouse->branch_id) : null);

        return $companyId !== null ? (int) $companyId : null;
    }
}
