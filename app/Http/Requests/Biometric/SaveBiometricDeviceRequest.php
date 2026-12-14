<?php

namespace App\Http\Requests\Biometric;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\BiometricDevice;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * Validasi perangkat biometrik (T6D-PR7, #1397). `company_id`, `token_hash`, dan `last_seen_at` tidak boleh
 * dikirim klien: company_id diisi perusahaan aktif dan token dibuat server. Cabang dicek scope-nya oleh controller.
 */
class SaveBiometricDeviceRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('put') || $this->isMethod('patch') ? 'sometimes' : 'required';

        return [
            'name' => [$required, 'string', 'max:150'],
            'serial_number' => [$required, 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'exists:branches,id'],
            'is_active' => ['sometimes', 'boolean'],
            'company_id' => ['prohibited'],
            'token_hash' => ['prohibited'],
            'last_seen_at' => ['prohibited'],
        ];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $serial = $this->input('serial_number');

            if (! is_string($serial) || $serial === '') {
                return;
            }

            $current = $this->route('biometric_device');
            $companyId = app(CompanyScopeResolver::class)->resolve($this);

            // Nomor seri unik per perusahaan aktif.
            $taken = BiometricDevice::query()
                ->where('company_id', $companyId)
                ->where('serial_number', $serial)
                ->when($current instanceof Model, fn ($query) => $query->whereKeyNot($current->getKey()))
                ->exists();

            if ($taken) {
                $validator->errors()->add('serial_number', __('biometric.serial_number_taken'));
            }
        }];
    }
}
