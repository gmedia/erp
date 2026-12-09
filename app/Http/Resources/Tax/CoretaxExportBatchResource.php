<?php

namespace App\Http\Resources\Tax;

use App\Models\CoretaxExportBatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * JSON memuat `id` (FK numerik) dan `ulid` (kunci URL publik). Checksum ikut agar klien dapat
 * memverifikasi unduhan; lokasi internal berkas (`storage_path`) TIDAK diekspos, isi berkas hanya lewat
 * endpoint download (`has_file` menandai berkas tersedia).
 *
 * @mixin CoretaxExportBatch
 */
class CoretaxExportBatchResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'branch_id' => $this->branch_id,
            'company_id' => $this->company_id,
            'batch_number' => $this->batch_number,
            'export_type' => $this->export_type,
            'coretax_export_template_id' => $this->coretax_export_template_id,
            'schema_version' => $this->schema_version,
            'tax_period_month' => $this->tax_period_month,
            'tax_period_year' => $this->tax_period_year,
            'is_simulation' => $this->is_simulation,
            'record_count' => $this->record_count,
            'total_dpp_idr' => $this->total_dpp_idr,
            'total_tax_idr' => $this->total_tax_idr,
            'status' => $this->status,
            'has_file' => $this->storage_path !== null,
            'checksum_sha256' => $this->checksum_sha256,
            'consultant_signoff_ref' => $this->consultant_signoff_ref,
            'error_message' => $this->error_message,
            'requested_by' => $this->requested_by,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
