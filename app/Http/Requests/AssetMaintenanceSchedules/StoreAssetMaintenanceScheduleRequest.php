<?php

namespace App\Http\Requests\AssetMaintenanceSchedules;

class StoreAssetMaintenanceScheduleRequest extends AbstractAssetMaintenanceScheduleMutationRequest
{
    protected function usesSometimes(): bool
    {
        return false;
    }
}
