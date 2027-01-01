<?php

namespace App\Http\Requests\AssetMaintenanceSchedules;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Models\AssetMaintenanceSchedule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class AbstractAssetMaintenanceScheduleMutationRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;

    public function rules(): array
    {
        return [
            'asset_id' => $this->withSometimes([
                'required',
                'integer',
                Rule::exists('assets', 'id')->whereNull('deleted_at'),
            ]),
            'title' => $this->withSometimes(['required', 'string', 'max:255']),
            'maintenance_type' => $this->withSometimes([
                'required',
                'string',
                Rule::in(AssetMaintenanceSchedule::MAINTENANCE_TYPES),
            ]),
            'frequency' => $this->withSometimes([
                'required',
                'string',
                Rule::in(AssetMaintenanceSchedule::FREQUENCIES),
            ]),
            'interval_days' => $this->withSometimes(['nullable', 'integer', 'min:1', 'max:3650']),
            'next_due_date' => $this->withSometimes(['required', 'date_format:Y-m-d']),
            'estimated_cost' => $this->withSometimes(['nullable', 'numeric', 'min:0', 'max:9999999999999999.99']),
            'assigned_to_employee_id' => $this->withSometimes(['nullable', 'integer', 'exists:employees,id']),
            'notes' => $this->withSometimes(['nullable', 'string', 'max:5000']),
            'is_active' => $this->withSometimes(['boolean']),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $routeSchedule = $this->route('schedule');
            $existing = $routeSchedule instanceof AssetMaintenanceSchedule ? $routeSchedule : null;

            $frequency = $this->has('frequency')
                ? $this->input('frequency')
                : $existing?->frequency;

            if ($frequency !== AssetMaintenanceSchedule::FREQUENCY_CUSTOM_DAYS) {
                return;
            }

            $intervalDays = $this->has('interval_days')
                ? $this->input('interval_days')
                : $existing?->interval_days;

            if ($intervalDays === null || $intervalDays === '' || (is_numeric($intervalDays) && (int) $intervalDays < 1)) {
                $validator->errors()->add(
                    'interval_days',
                    __('asset_maintenance_schedule.validation.interval_days_required'),
                );
            }
        });
    }

    abstract protected function usesSometimes(): bool;
}
