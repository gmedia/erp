<?php

namespace App\Http\Controllers\Concerns;

use App\Support\Validation\StrictPositiveInt;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Dokumen yang dirujuk payload tulis (faktur, tagihan) wajib milik cabang pengguna (#2020).
 *
 * Perusahaan diperiksa lebih dulu (403 `company.scope_forbidden`). Dokumen cabang lain lalu dijawab 404 SEBELUM
 * FormRequest divalidasi, supaya pesan 422 tidak membocorkan pelanggan, status, atau sisa nilainya. Pemegang
 * `view_all_branches` dan pengguna tanpa cabang tidak dibatasi.
 */
trait GuardsBranchReferences
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope {
        getMiddleware as protected companyScopeMiddleware;
    }

    /**
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [
            ...$this->companyScopeMiddleware(),
            [
                'middleware' => function (Request $request, Closure $next): Response {
                    if (! $request->isMethodSafe()) {
                        $this->ensureReferencesInBranchScope($request);
                    }

                    return $next($request);
                },
                'options' => [],
            ],
        ];
    }

    /**
     * Jalur payload => model, dengan format yang sama seperti `payloadReferences()`. Cabangnya dibaca dari kolom
     * `branch_id`, atau dari scope `forBranch` bila model punya aturan sendiri (baris jurnal).
     *
     * @return array<string, class-string<Model>>
     */
    abstract protected function branchReferences(): array;

    /**
     * Rujukan yang sudah tersimpan di dokumen route boleh dikirim ulang, supaya dokumen lama tetap bisa diubah.
     */
    private function ensureReferencesInBranchScope(Request $request): void
    {
        $branchId = $this->resolveBranchScope(null);

        if ($branchId === null) {
            return;
        }

        foreach ($this->branchReferences() as $path => $model) {
            $ids = collect(Arr::flatten([data_get($request->all(), $path)]))
                ->map(StrictPositiveInt::coerce(...))
                ->filter()
                ->unique()
                ->reject(fn (int $id): bool => $this->routeRecordRefersTo($request, $path, $id))
                ->diff($this->routeRecordLineReferences($request, $path));

            if ($ids->isEmpty()) {
                continue;
            }

            $owned = $model::query()->whereKey($ids->all());
            $keyName = $owned->getModel()->getQualifiedKeyName();

            if ($owned->hasNamedScope('forBranch')) {
                $owned->scopes(['forBranch' => [$branchId]]);
            } else {
                $owned->where('branch_id', $branchId);
            }

            $hasForeignBranch = $model::query()
                ->whereKey($ids->all())
                ->whereNotIn($keyName, $owned->select($keyName))
                ->exists();

            if ($hasForeignBranch) {
                throw new NotFoundHttpException;
            }
        }
    }
}
