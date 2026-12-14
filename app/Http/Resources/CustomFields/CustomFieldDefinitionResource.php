<?php

namespace App\Http\Resources\CustomFields;

use App\Models\CustomFieldDefinition;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Definisi field kustom (T6A-PR1, #1413). `ulid` adalah kunci URL publik (Rule 10); `id` tetap untuk FK.
 *
 * @property CustomFieldDefinition $resource
 *
 * @mixin CustomFieldDefinition
 */
class CustomFieldDefinitionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $definition = $this->resource;

        return [
            'id' => $definition->id,
            'ulid' => $definition->ulid,
            'company_id' => $definition->company_id,
            'entity' => $definition->entity,
            'code' => $definition->code,
            'label' => $definition->label,
            'type' => $definition->type,
            'options' => $definition->options ?? null,
            'validation' => $definition->validation ?? null,
            'required' => (bool) $definition->required,
            'is_active' => (bool) $definition->is_active,
            'sort_order' => (int) $definition->sort_order,
            'created_at' => $definition->created_at?->toIso8601String(),
            'updated_at' => $definition->updated_at?->toIso8601String(),
        ];
    }
}
