<?php

namespace App\Http\Requests\Dashboard;

use App\Http\Requests\AuthorizedFormRequest;
use App\Services\Dashboard\DashboardWidgetCatalog;
use Illuminate\Validation\Rule;

/**
 * Validasi ketat layout widget dasbor pengguna (#2308).
 */
class UpdateDashboardLayoutRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'widgets' => ['required', 'array', 'min:1', 'max:' . count(DashboardWidgetCatalog::keys())],
            'widgets.*.widget_key' => [
                'required',
                'string',
                'distinct',
                Rule::in(DashboardWidgetCatalog::keys()),
            ],
            'widgets.*.visible' => ['required', 'boolean'],
            'widgets.*.size' => ['required', 'string', Rule::in(DashboardWidgetCatalog::sizes())],
            'widgets.*.position' => ['required', 'integer', 'min:0'],
        ];
    }
}
