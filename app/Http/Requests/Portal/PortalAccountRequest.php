<?php

namespace App\Http\Requests\Portal;

use App\Domain\Company\CompanyScopeResolver;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\PortalAccount;
use Illuminate\Validation\Rule;

/**
 * Validasi provisioning/ubah akun portal (T5B-PR1, #1292).
 *
 * - Store: `portal_type` menentukan pihak; `customer_id`/`supplier_id` wajib XOR dan harus milik
 *   perusahaan aktif (`Rule::exists(...)->where('company_id', ...)`) -> lintas perusahaan 422.
 * - Update: identitas (`portal_type`, `customer_id`, `supplier_id`) immutable; hanya nama,
 *   email, password, dan status aktif yang dapat diubah.
 */
class PortalAccountRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $current = $this->route('portalAccount');
        $companyId = $this->activeCompanyId();

        if ($current instanceof PortalAccount) {
            return $this->updateRules($current, $companyId);
        }

        return $this->storeRules($companyId);
    }

    /**
     * @return array<string, mixed>
     */
    private function storeRules(?int $companyId): array
    {
        $scopeCompanyId = $companyId ?? 0;

        return [
            'portal_type' => ['bail', 'required', 'string', Rule::in(PortalAccount::TYPES)],
            'customer_id' => [
                'bail', 'nullable', 'integer', 'min:1',
                'required_if:portal_type,' . PortalAccount::TYPE_CUSTOMER,
                'prohibited_if:portal_type,' . PortalAccount::TYPE_SUPPLIER,
                Rule::exists('customers', 'id')->where('company_id', $scopeCompanyId),
            ],
            'supplier_id' => [
                'bail', 'nullable', 'integer', 'min:1',
                'required_if:portal_type,' . PortalAccount::TYPE_SUPPLIER,
                'prohibited_if:portal_type,' . PortalAccount::TYPE_CUSTOMER,
                Rule::exists('suppliers', 'id')->where('company_id', $scopeCompanyId),
            ],
            'name' => ['bail', 'required', 'string', 'max:150'],
            'email' => [
                'bail', 'required', 'string', 'email', 'max:191',
                Rule::unique('portal_accounts', 'email')->where('company_id', $scopeCompanyId),
            ],
            'password' => ['bail', 'required', 'string', 'min:8', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateRules(PortalAccount $current, ?int $companyId): array
    {
        $scopeCompanyId = $companyId ?? 0;

        return [
            'portal_type' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'supplier_id' => ['prohibited'],
            'name' => ['bail', 'sometimes', 'required', 'string', 'max:150'],
            'email' => [
                'bail', 'sometimes', 'required', 'string', 'email', 'max:191',
                Rule::unique('portal_accounts', 'email')
                    ->where('company_id', $scopeCompanyId)
                    ->ignore($current->id),
            ],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function activeCompanyId(): ?int
    {
        $resolved = $this->attributes->get(CompanyScopeResolver::ATTRIBUTE);

        if (is_int($resolved)) {
            return $resolved;
        }

        return app(CompanyScopeResolver::class)->resolve($this);
    }
}
