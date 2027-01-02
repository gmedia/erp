<?php

namespace App\Http\Resources\AssetMaintenanceSchedules;

use App\Models\AssetMaintenanceSchedule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin AssetMaintenanceSchedule
 */
class AssetMaintenanceScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'company_id' => $this->company_id,
            'branch_id' => $this->branch_id,
            'branch' => $this->branch !== null ? [
                'id' => $this->branch->id,
                'name' => $this->branch->name,
            ] : null,
            'asset_id' => $this->asset_id,
            'asset' => $this->asset !== null ? [
                'id' => $this->asset->id,
                'ulid' => $this->asset->ulid,
                'asset_code' => $this->asset->asset_code,
                'name' => $this->asset->name,
            ] : null,
            'title' => $this->title,
            'maintenance_type' => $this->maintenance_type,
            'frequency' => $this->frequency,
            'interval_days' => $this->interval_days,
            'next_due_date' => $this->next_due_date->toDateString(),
            'last_generated_for_date' => $this->last_generated_for_date?->toDateString(),
            'estimated_cost' => $this->estimated_cost !== null ? (string) $this->estimated_cost : null,
            'assigned_to_employee_id' => $this->assigned_to_employee_id,
            'assigned_to_employee' => $this->assignedToEmployee !== null ? [
                'id' => $this->assignedToEmployee->id,
                'employee_id' => $this->assignedToEmployee->employee_id,
                'name' => $this->assignedToEmployee->name,
            ] : null,
            'notes' => $this->notes,
            'is_active' => $this->is_active,
            'created_by_user_id' => $this->created_by_user_id,
            'created_by' => $this->createdBy !== null ? [
                'id' => $this->createdBy->id,
                'name' => $this->createdBy->name,
            ] : null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
