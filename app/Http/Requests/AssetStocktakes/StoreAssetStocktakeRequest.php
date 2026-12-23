<?php

namespace App\Http\Requests\AssetStocktakes;

class StoreAssetStocktakeRequest extends AbstractAssetStocktakeRequest
{
    protected function branchRules(): array
    {
        return [
            // Tanpa `integer`, "05" lolos dari pemeriksaan perusahaan padahal MariaDB membacanya sebagai 5.
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
        ];
    }

    protected function referenceStringRules(): array
    {
        return [
            'required',
            'string',
            'max:255',
        ];
    }

    protected function plannedAtRules(): array
    {
        return ['required', 'date'];
    }

    protected function statusRules(): array
    {
        return ['required', 'in:draft,in_progress,completed,cancelled'];
    }
}
