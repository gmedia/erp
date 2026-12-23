<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Branch\BranchResolverRegistry;
use App\Exceptions\ApiErrorException;
use App\Models\Concerns\HasPublicUlid;
use App\Models\IntercompanyTransaction;
use App\Models\PurchaseRequest;
use Illuminate\Database\Eloquent\Model;

/**
 * Dokumen pada route polimorfik `entity-states/{entityType}/{entityId}`. Parameternya string, sehingga middleware
 * ResolvesCompanyScope tidak melihat dokumennya: perusahaan dan cabang diperiksa di sini, sama seperti halaman
 * dokumennya. Dokumen di luar cakupan dijawab 404 yang sama dengan dokumen yang tidak ada.
 */
trait ResolvesScopedEntity
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * Dokumen yang halamannya sendiri tidak dibatasi satu cabang: permintaan pembelian tampil untuk semua cabang,
     * transaksi antar perusahaan punya dua sisi.
     */
    private const ENTITIES_WITHOUT_BRANCH_LIMIT = [
        IntercompanyTransaction::class,
        PurchaseRequest::class,
    ];

    /**
     * @param  class-string<Model>  $modelClass
     */
    protected function resolveScopedEntity(string $modelClass, string $entityId): Model
    {
        $modelInstance = app($modelClass);

        // Resolusi route binding yang sadar ULID: fallback id numerik hanya berlaku bila
        // config('ulid.numeric_route_fallback') aktif. Segmen URL mentah tidak boleh diteruskan ke query,
        // karena MariaDB meng-coerce '01...' menjadi id 1 sehingga dokumen lain bocor (IDOR).
        $usesPublicUlid = in_array(HasPublicUlid::class, class_uses_recursive($modelClass), true)
            || $modelInstance->getRouteKeyName() === 'ulid';

        $entity = $usesPublicUlid
            ? $modelInstance->resolveRouteBinding($entityId)
            : ($modelInstance->resolveRouteBinding($entityId) ?? $modelInstance->find($entityId));

        if ($entity === null || ! $this->entityInCompanyScope($entity) || ! $this->entityInBranchScope($entity)) {
            throw ApiErrorException::translated(
                404,
                'entity_state.entity_not_found',
                'entity_state_api.entity_not_found',
            );
        }

        return $entity;
    }

    private function entityInCompanyScope(Model $entity): bool
    {
        $attributes = $entity->getAttributes();
        $companyIds = array_key_exists('company_id', $attributes)
            ? [$attributes['company_id']]
            : [$attributes['source_company_id'] ?? null, $attributes['target_company_id'] ?? null];
        $companyIds = array_map(
            fn (mixed $id): ?int => $this->companyScopeResolver()->normalizeCompanyId($id !== null ? (int) $id : null),
            $companyIds,
        );

        return in_array($this->activeCompanyId(request()), $companyIds, true);
    }

    private function entityInBranchScope(Model $entity): bool
    {
        if (in_array($entity::class, self::ENTITIES_WITHOUT_BRANCH_LIMIT, true)) {
            return true;
        }

        $allowedBranchId = $this->resolveBranchScope(null);

        return $allowedBranchId === null
            || app(BranchResolverRegistry::class)->resolve($entity) === $allowedBranchId;
    }
}
