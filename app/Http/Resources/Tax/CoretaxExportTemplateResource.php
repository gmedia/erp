<?php

namespace App\Http\Resources\Tax;

use App\Models\CoretaxExportTemplate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CoretaxExportTemplate
 */
class CoretaxExportTemplateResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'company_id' => $this->company_id,
            'code' => $this->code,
            'name' => $this->name,
            'export_type' => $this->export_type,
            'schema_version' => $this->schema_version,
            'xml_namespace' => $this->xml_namespace,
            'mapping_config' => $this->mapping_config,
            'is_active' => $this->is_active,
            'consultant_approved_at' => $this->consultant_approved_at?->toIso8601String(),
            'consultant_approved_by_name' => $this->consultant_approved_by_name,
            'consultant_license_ref' => $this->consultant_license_ref,
            'u6_verification_notes' => $this->u6_verification_notes,
            'is_u6_approved' => $this->isConsultantApproved(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
