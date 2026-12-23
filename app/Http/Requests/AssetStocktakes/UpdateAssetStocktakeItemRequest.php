<?php

namespace App\Http\Requests\AssetStocktakes;

use App\Http\Requests\AbstractItemsUpdateRequest;

class UpdateAssetStocktakeItemRequest extends AbstractItemsUpdateRequest
{
    protected function itemRules(): array
    {
        return [
            // Tanpa `integer`, "05" lolos dari pemeriksaan perusahaan padahal MariaDB membacanya sebagai 5.
            'items.*.asset_id' => ['required', 'integer', 'exists:assets,id'],
            'items.*.expected_branch_id' => ['required', 'integer', 'exists:branches,id'],
            'items.*.expected_location_id' => ['nullable', 'integer', 'exists:asset_locations,id'],
            'items.*.found_branch_id' => ['nullable', 'required_if:items.*.result,moved', 'integer', 'exists:branches,id'],
            'items.*.found_location_id' => [
                'nullable',
                'required_if:items.*.result,moved',
                'integer',
                'exists:asset_locations,id',
            ],
            'items.*.result' => ['required', 'in:found,missing,damaged,moved'],
            'items.*.notes' => ['nullable', 'string'],
        ];
    }
}
