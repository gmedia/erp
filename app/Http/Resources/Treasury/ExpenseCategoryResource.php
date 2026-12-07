<?php

namespace App\Http\Resources\Treasury;

use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Kategori beban (T3B-PR1, #1036). `ulid` adalah kunci URL publik; `id` tetap untuk FK (Rule 10).
 *
 * @property ExpenseCategory $resource
 *
 * @mixin ExpenseCategory
 */
class ExpenseCategoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $category = $this->resource;

        return [
            'id' => $category->id,
            'ulid' => $category->ulid,
            'code' => $category->code,
            'name' => $category->name,
            'requires_receipt' => (bool) $category->requires_receipt,
            'max_amount_per_claim' => $category->max_amount_per_claim,
            'is_active' => (bool) $category->is_active,
            'default_account' => $category->defaultAccount?->only(['id', 'code', 'name']),
            'created_at' => $category->created_at?->toIso8601String(),
            'updated_at' => $category->updated_at?->toIso8601String(),
        ];
    }
}
