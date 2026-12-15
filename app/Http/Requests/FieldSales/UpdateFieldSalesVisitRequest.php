<?php

namespace App\Http\Requests\FieldSales;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\FieldSales\Concerns\AssertsFieldSalesVisitScope;
use App\Models\FieldSalesVisit;
use Closure;
use Illuminate\Validation\Validator;

/**
 * Validasi PATCH kunjungan Field Sales (T6C-FS-PR2, #1457):
 * - `action=check_out` / `status=completed` (atau koordinat check-out dikirim) -> check-out;
 * - `action=cancel` / `status=cancelled` -> pembatalan (wajib alasan atau catatan);
 * - hanya `notes` -> pembaruan catatan.
 */
class UpdateFieldSalesVisitRequest extends AuthorizedFormRequest
{
    use AssertsFieldSalesVisitScope;

    public function wantsCheckOut(): bool
    {
        return $this->input('action') === 'check_out'
            || $this->input('status') === FieldSalesVisit::STATUS_COMPLETED
            || (
                ! $this->has('action')
                && ! $this->has('status')
                && ($this->has('check_out_lat') || $this->has('check_out_lng') || $this->has('check_out_at'))
            );
    }

    public function wantsCancel(): bool
    {
        return $this->input('action') === 'cancel'
            || $this->input('status') === FieldSalesVisit::STATUS_CANCELLED;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $base = [
            'action' => ['nullable', 'string', 'in:check_out,cancel'],
            'status' => ['nullable', 'string', 'in:' . FieldSalesVisit::STATUS_COMPLETED . ',' . FieldSalesVisit::STATUS_CANCELLED],
            'notes' => ['nullable', 'string', 'max:5000'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];

        if ($this->wantsCheckOut()) {
            return [
                ...$base,
                'check_out_at' => ['nullable', 'date'],
                'check_out_lat' => ['required', 'numeric', 'between:-90,90'],
                'check_out_lng' => ['required', 'numeric', 'between:-180,180'],
            ];
        }

        return [
            ...$base,
            'check_out_at' => ['nullable', 'date'],
            'check_out_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'check_out_lng' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->wantsCancel() || $validator->errors()->isNotEmpty()) {
                    return;
                }

                $reason = trim((string) $this->input('reason', ''));
                $notes = trim((string) $this->input('notes', ''));

                if ($reason === '' && $notes === '') {
                    $validator->errors()->add('reason', __('field_sales.cancel_reason_required'));
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->assertRouteVisitInScope();
    }
}
