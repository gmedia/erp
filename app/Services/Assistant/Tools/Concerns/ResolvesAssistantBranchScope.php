<?php

namespace App\Services\Assistant\Tools\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;

/**
 * Helper bersama tool asisten: menentukan cabang efektif secara strict dan
 * tidak pernah membaca Auth::user(). User selalu diteruskan eksplisit.
 */
trait ResolvesAssistantBranchScope
{
    /**
     * @return int|null null = semua cabang (hanya untuk view_all_branches); int = cabang yang diizinkan
     *
     * @throws ApiErrorException 403 bila cabang tidak diizinkan
     */
    protected function resolveStrictBranch(User $user, ?int $requestedBranchId): ?int
    {
        return app(BranchScopeResolver::class)->resolve($user, $requestedBranchId, strict: true);
    }
}
