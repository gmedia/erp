<?php

namespace App\Http\Controllers\Concerns;

use App\Exceptions\ApiErrorException;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Database\Eloquent\Model;

/**
 * Rujukan cabang pada payload tulis: record milik cabang lain ditolak 403
 * `company.scope_forbidden` sebelum validasi. Baris tanpa cabang (company-wide) tetap boleh.
 */
trait AssertsBranchReferenceScope
{
    /**
     * @param  class-string<Model>  $modelClass
     */
    protected function assertReferenceInBranchScope(mixed $id, string $modelClass, int $branchId): void
    {
        $coerced = StrictPositiveInt::coerce($id);

        if ($coerced === null) {
            return;
        }

        $recordBranchId = $modelClass::query()->whereKey($coerced)->value('branch_id');

        if ($recordBranchId === null) {
            return;
        }

        if ((int) $recordBranchId !== $branchId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }
    }
}
