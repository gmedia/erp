<?php

namespace App\Http\Resources\AssetMovements;

use App\Models\Asset;
use App\Models\AssetMovement;
use App\Models\JournalEntry;
use App\Support\ExportStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * @mixin AssetMovement
 */
class AssetMovementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $disposalJournal = $this->disposalJournal();
        $asset = $this->whenLoaded('asset');
        $assetPayload = null;

        if (! $asset instanceof MissingValue && $asset !== null) {
            $assetPayload = [
                'id' => $asset->id,
                'name' => $asset->name,
                'asset_code' => $asset->asset_code,
            ];
        }

        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'asset_id' => $this->asset_id,
            'asset' => $assetPayload,
            'movement_type' => $this->movement_type,
            'moved_at' => $this->moved_at->toIso8601String(),
            'from_branch_id' => $this->from_branch_id,
            'to_branch_id' => $this->to_branch_id,
            'from_location_id' => $this->from_location_id,
            'to_location_id' => $this->to_location_id,
            'from_department_id' => $this->from_department_id,
            'to_department_id' => $this->to_department_id,
            'from_employee_id' => $this->from_employee_id,
            'to_employee_id' => $this->to_employee_id,
            'from_branch' => $this->fromBranch?->name,
            'to_branch' => $this->toBranch?->name,
            'from_location' => $this->fromLocation?->name,
            'to_location' => $this->toLocation?->name,
            'from_department' => $this->fromDepartment?->name,
            'to_department' => $this->toDepartment?->name,
            'from_employee' => $this->fromEmployee?->name,
            'to_employee' => $this->toEmployee?->name,
            'reference' => $this->reference,
            'notes' => $this->notes,
            'document_path' => $this->document_path,
            'document_name' => $this->document_name,
            'document_url' => $this->document_path
                ? ExportStorage::url($this->document_path)
                : null,
            'sale_amount' => $this->sale_amount !== null ? (float) $this->sale_amount : null,
            'sale_account_id' => $this->sale_account_id,
            'disposal_journal_id' => $disposalJournal?->id,
            'disposal_journal_number' => $disposalJournal?->entry_number,
            'created_by' => $this->createdBy?->name,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Jurnal pelepasan aset (DISP- atau LOSS-) untuk tautan di UI (#442).
     */
    private function disposalJournal(): ?JournalEntry
    {
        if ($this->movement_type !== 'dispose' || ! $this->relationLoaded('asset')) {
            return null;
        }

        $asset = $this->getRelation('asset');

        if (! $asset instanceof Asset) {
            return null;
        }

        $assetCode = $asset->asset_code;

        return JournalEntry::query()
            ->where('journal_type', 'system')
            ->whereIn('reference', ['DISP-' . $assetCode, 'LOSS-' . $assetCode])
            ->first(['id', 'entry_number']);
    }
}
