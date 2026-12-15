<?php

namespace App\Http\Requests\Marketplace\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Support\Access\BranchScopeResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cek cakupan cabang koneksi marketplace sebelum validasi payload (anti-oracle 422/404).
 * Cakupan perusahaan sudah ditegakkan middleware controller `ResolvesCompanyScope`.
 */
trait AssertsMarketplaceScope
{
    protected function assertMarketplaceRouteConnectionInScope(): void
    {
        $connection = $this->route('connection');

        if ($connection instanceof MarketplaceConnection) {
            $this->assertMarketplaceConnectionInBranchScope($connection);
        }
    }

    protected function assertMarketplaceConnectionInBranchScope(MarketplaceConnection $connection): void
    {
        $allowedBranchId = $this->allowedMarketplaceBranchId();

        if ($allowedBranchId !== null && (int) $connection->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    protected function assertMarketplacePayloadBranchInScope(): void
    {
        $branchId = $this->positiveInt($this->input('branch_id'));

        if ($branchId === null) {
            return;
        }

        $allowedBranchId = $this->allowedMarketplaceBranchId();

        if ($allowedBranchId !== null && $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    protected function assertMarketplaceRouteMappingBelongsToConnection(): void
    {
        $mapping = $this->route('mapping');
        $connection = $this->route('connection');

        if (
            $mapping instanceof MarketplaceProductMapping
            && $connection instanceof MarketplaceConnection
            && (int) $mapping->marketplace_connection_id !== (int) $connection->getKey()
        ) {
            throw new NotFoundHttpException;
        }
    }

    private function allowedMarketplaceBranchId(): ?int
    {
        $user = $this->user();
        $companyId = app(CompanyScopeResolver::class)->resolve($this, $user);

        return app(BranchScopeResolver::class)->resolve($user, null, companyId: $companyId);
    }

    private function positiveInt(mixed $raw): ?int
    {
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }

        if (is_string($raw) && preg_match('/\A[1-9]\d{0,17}\z/', $raw) === 1) {
            return (int) $raw;
        }

        return null;
    }
}
