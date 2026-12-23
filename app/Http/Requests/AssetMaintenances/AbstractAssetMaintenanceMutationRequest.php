<?php

namespace App\Http\Requests\AssetMaintenances;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use Illuminate\Validation\Rule;

abstract class AbstractAssetMaintenanceMutationRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;

    public function rules(): array
    {
        return [
            // Tanpa `integer`, "05" lolos dari pemeriksaan perusahaan padahal MariaDB membacanya sebagai 5.
            'asset_id' => $this->withSometimes(['required', 'integer', 'exists:assets,id']),
            'maintenance_type' => $this->withSometimes([
                'required',
                'string',
                Rule::in(['preventive', 'corrective', 'calibration', 'other']),
            ]),
            'status' => $this->withSometimes([
                'required',
                'string',
                Rule::in(['scheduled', 'in_progress', 'completed', 'cancelled']),
            ]),
            'scheduled_at' => $this->withSometimes(['nullable', 'date']),
            'performed_at' => $this->withSometimes(['nullable', 'date']),
            'supplier_id' => $this->withSometimes(['nullable', 'integer', 'exists:suppliers,id']),
            'cost' => $this->withSometimes(['nullable', 'numeric', 'min:0']),
            'notes' => $this->withSometimes(['nullable', 'string']),
        ];
    }

    abstract protected function usesSometimes(): bool;
}
