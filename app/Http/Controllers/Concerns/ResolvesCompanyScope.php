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
                        $recordCompanyId = $companyId !== null ? (int) $companyId : $this->companyScopeResolver()->defaultCompanyId();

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
     * 404 bila cabang (mis. cabang dokumen sumber) milik perusahaan lain; null/cabang tak ada = lolos
     * (validasi/lookup lain yang menjawab). Dipakai guard payload yang merujuk dokumen via id.
     */
    protected function abortUnlessBranchInActiveCompany(Request $request, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        $branchCompanyId = $this->branchCompanyId($branchId);

        if ($branchCompanyId !== null && $branchCompanyId !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Tolak 403 bila gudang query/payload milik perusahaan lain (dipakai endpoint baca yang menerima `warehouse_id`).
     */
    protected function abortUnlessWarehouseInCompanyScope(Request $request, mixed $warehouseId): void
    {
        if (! empty($warehouseId) && is_numeric($warehouseId)) {
            $this->abortUnlessCompanyInScope($request, $this->warehouseCompanyId((int) $warehouseId));
        }
    }

    /**
     * `company_id`, cabang, dan gudang pada payload tulis yang milik perusahaan lain ditolak 403 `company.scope_forbidden`
     * (fail-closed). Cabang/gudang tanpa `company_id` (data legacy) dianggap milik perusahaan aktif.
     * Dipanggil middleware controller untuk semua request non-baca sebelum validasi.
     *
     * @param  array<string, mixed>  $validated
     */
    private function ensurePayloadInCompanyScope(Request $request, array $validated): void
    {
        // `company_id` eksplisit pada payload tulis tidak boleh menunjuk perusahaan lain (anti tamper lintas
        // tenant). Parsing integer disatukan dengan rule `integer` Laravel (`true` -> 1, "+1", 2.0) agar tidak
        // ada parser differential; non-skalar/array dibiarkan ke rules validasi (422).
        $payloadCompanyId = $this->parsePayloadInt($validated['company_id'] ?? null);
        if ($payloadCompanyId !== null) {
            $this->abortUnlessCompanyInScope($request, $payloadCompanyId);
        }

        foreach (['branch_id', 'from_branch_id'] as $key) {
            $id = $this->parsePayloadInt($validated[$key] ?? null, positive: true);
            if ($id !== null) {
                $this->abortUnlessCompanyInScope($request, $this->branchCompanyId($id));
            }
        }

        foreach (['warehouse_id', 'from_warehouse_id', 'to_warehouse_id'] as $key) {
            $id = $this->parsePayloadInt($validated[$key] ?? null, positive: true);
            if ($id !== null) {
                $this->abortUnlessCompanyInScope($request, $this->warehouseCompanyId($id));
            }
        }
    }

    /**
     * Parse integer identik dengan rule `integer` Laravel (`filter_var(FILTER_VALIDATE_INT)`); null bila bukan integer.
     */
    private function parsePayloadInt(mixed $value, bool $positive = false): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        if ($id === false || ($positive && $id < 1)) {
            return null;
        }

        return $id;
    }

    /**
     * null = baris tidak ada (validasi `exists` yang menolak); baris ada tanpa `company_id` (legacy)
     * = perusahaan default, konsisten dengan CompanyQueryScope.
     */
    private function branchCompanyId(int $branchId): ?int
    {
        $branch = Branch::query()->whereKey($branchId)->first(['id', 'company_id']);

        if ($branch === null) {
            return null;
        }

        return $branch->company_id !== null
            ? (int) $branch->company_id
            : $this->companyScopeResolver()->defaultCompanyId();
    }

    private function warehouseCompanyId(int $warehouseId): ?int
    {
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id', 'company_id']);

        if ($warehouse === null) {
            return null;
        }

        if ($warehouse->company_id !== null) {
            return (int) $warehouse->company_id;
        }

        return $warehouse->branch_id !== null
            ? $this->branchCompanyId((int) $warehouse->branch_id)
            : $this->companyScopeResolver()->defaultCompanyId();
    }

    private function companyScopeResolver(): CompanyScopeResolver
    {
        return app(CompanyScopeResolver::class);
    }
}
