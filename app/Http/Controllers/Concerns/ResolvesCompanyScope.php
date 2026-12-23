<?php

namespace App\Http\Controllers\Concerns;

use App\Contracts\HasOwningCompany;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Warehouse;
use App\Support\Company\CompanyQueryScope;
use App\Support\Company\EmployeeCompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
     * sebelum aksi mutasi apa pun. Model tanpa `company_id` diperiksa bila memakai {@see HasOwningCompany};
     * selain itu (data bersama) lolos.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [[
            'middleware' => function (Request $request, Closure $next): Response {
                // Payload tulis diperiksa SEBELUM FormRequest divalidasi: id milik perusahaan lain -> 403 seragam,
                // bukan 422 `exists` yang membocorkan keberadaan data.
                if (! $request->isMethodSafe()) {
                    $this->ensurePayloadInCompanyScope($request, $request->all());
                } elseif ($this->foreignRecordsAreReadable()) {
                    return $next($request);
                }

                foreach ($request->route()?->parameters() ?? [] as $parameter) {
                    if ($parameter instanceof HasOwningCompany) {
                        $recordCompanyId = $parameter->owningCompanyId();
                    } elseif ($parameter instanceof Model && array_key_exists('company_id', $parameter->getAttributes())) {
                        $companyId = $parameter->getAttribute('company_id');
                        // Baris legacy tanpa company_id = perusahaan default (selaras filter daftar & backfill).
                        $recordCompanyId = $companyId !== null ? (int) $companyId : $this->companyScopeResolver()->defaultCompanyId();
                    } else {
                        continue;
                    }

                    if ($this->hidesForeignCompanyRecords() && $recordCompanyId !== null && $recordCompanyId !== $this->activeCompanyId($request)) {
                        throw new NotFoundHttpException;
                    }

                    $this->abortUnlessCompanyInScope($request, $recordCompanyId);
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

    /**
     * Controller master yang boleh dibaca semua perusahaan, tetapi hanya boleh diubah perusahaan pemiliknya,
     * meng-override ini menjadi true (mis. tarif pajak).
     */
    protected function foreignRecordsAreReadable(): bool
    {
        return false;
    }

    /**
     * Id data lain pada payload tulis: jalur payload => model, mis. `'items.*.product_id' => Product::class`.
     * Rujukan milik perusahaan lain ditolak middleware dengan 403 sebelum validasi. `company_id`, cabang, dan gudang
     * tingkat atas sudah diperiksa tanpa didaftarkan di sini.
     *
     * @return array<string, class-string<Model>>
     */
    protected function payloadReferences(): array
    {
        return [];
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
     * `company_id`, cabang, gudang, dan {@see payloadReferences()} yang milik perusahaan lain ditolak 403
     * `company.scope_forbidden` (fail-closed). Cabang/gudang tanpa `company_id` (data legacy) dianggap milik perusahaan
     * default. Dipanggil middleware controller untuk semua request non-baca sebelum validasi; endpoint baca yang menerima
     * id dari query memanggilnya sendiri.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensurePayloadInCompanyScope(Request $request, array $payload): void
    {
        // `company_id` eksplisit pada payload tulis tidak boleh menunjuk perusahaan lain (anti tamper lintas tenant).
        // Semua id dibaca seperti database membacanya, supaya "05" atau 5.0 tidak melewati pemeriksaan ini.
        $payloadCompanyId = StrictPositiveInt::coerce($payload['company_id'] ?? null);
        if ($payloadCompanyId !== null) {
            $this->abortUnlessCompanyInScope($request, $payloadCompanyId);
        }

        foreach (['branch_id', 'from_branch_id'] as $key) {
            $id = StrictPositiveInt::coerce($payload[$key] ?? null);
            if ($id !== null) {
                $this->abortUnlessCompanyInScope($request, $this->branchCompanyId($id));
            }
        }

        foreach (['warehouse_id', 'from_warehouse_id', 'to_warehouse_id'] as $key) {
            $id = StrictPositiveInt::coerce($payload[$key] ?? null);
            if ($id !== null) {
                $this->abortUnlessCompanyInScope($request, $this->warehouseCompanyId($id));
            }
        }

        $this->ensureReferencesInCompanyScope($request, $payload);
    }

    /**
     * Satu query per model. Data yang sudah dihapus (soft delete) tetap diperiksa; id yang tidak ada dibiarkan ke rules
     * validasi (422). Rujukan yang sudah tersimpan di dokumen route boleh dikirim ulang, supaya dokumen lama tetap bisa
     * diubah setelah mis. karyawannya pindah perusahaan atau pajaknya menjadi milik perusahaan lain.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensureReferencesInCompanyScope(Request $request, array $payload): void
    {
        $references = $this->payloadReferences();

        foreach (array_unique($references) as $model) {
            $idsByPath = [];

            foreach (array_keys($references, $model, true) as $path) {
                foreach (Arr::flatten([data_get($payload, $path)]) as $value) {
                    $id = StrictPositiveInt::coerce($value);

                    if ($id !== null && ! $this->routeRecordRefersTo($request, $path, $id)) {
                        $idsByPath[$path][] = $id;
                    }
                }
            }

            if ($idsByPath === []) {
                continue;
            }

            $ids = array_values(array_unique(Arr::flatten($idsByPath)));
            $owned = $this->recordsOfCompany($model, $this->activeCompanyId($request))->whereKey($ids);
            $keyName = $owned->getModel()->getQualifiedKeyName();
            $foreignIds = $model::query()->withoutGlobalScopes()
                ->whereKey($ids)
                ->whereNotIn($keyName, $owned->select($keyName))
                ->pluck($keyName)
                ->all();

            foreach ($idsByPath as $path => $pathIds) {
                $foreignInPath = array_intersect($pathIds, $foreignIds);

                if ($foreignInPath !== [] && array_diff($foreignInPath, $this->routeRecordLineReferences($request, $path)) !== []) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }
    }

    /**
     * Rujukan di kepala dokumen route.
     */
    private function routeRecordRefersTo(Request $request, string $column, int $id): bool
    {
        foreach ($request->route()?->parameters() ?? [] as $record) {
            if ($record instanceof Model && StrictPositiveInt::coerce($record->getAttributes()[$column] ?? null) === $id) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rujukan di baris dokumen route: `items.*.tax_rule_id` dibaca dari kolom `tax_rule_id` pada relasi `items`.
     * Payload tidak membawa id baris, jadi yang dibandingkan adalah semua baris dokumen itu.
     *
     * @return list<int>
     */
    private function routeRecordLineReferences(Request $request, string $path): array
    {
        [$relation, $column] = array_pad(explode('.*.', $path, 2), 2, null);

        if ($column === null) {
            return [];
        }

        $ids = [];

        foreach ($request->route()?->parameters() ?? [] as $record) {
            if ($record instanceof Model && $record->isRelation($relation)) {
                foreach ($record->{$relation}()->toBase()->get() as $line) {
                    $ids[] = StrictPositiveInt::coerce($line->{$column} ?? null);
                }
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Baris $model yang boleh dipakai sebuah perusahaan, menurut aturan kepemilikan model itu sendiri.
     *
     * @param  class-string<Model>  $model
     * @return Builder<Model>
     */
    private function recordsOfCompany(string $model, int $companyId): Builder
    {
        $query = $model::query()->withoutGlobalScopes();

        if ($model === Employee::class) {
            EmployeeCompanyQueryScope::apply($query, $companyId);
        } elseif ($query->hasNamedScope('visibleToCompany')) {
            $query->scopes(['visibleToCompany' => [$companyId]]);
        } elseif ($query->hasNamedScope('forCompany')) {
            $query->scopes(['forCompany' => [$companyId]]);
        } else {
            CompanyQueryScope::apply($query, $companyId);
        }

        return $query;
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
