<?php

namespace App\Http\Requests\AssetMaintenanceSchedules;

class UpdateAssetMaintenanceScheduleRequest extends AbstractAssetMaintenanceScheduleMutationRequest
{
    protected function usesSometimes(): bool
    {
        return true;
    }
}
