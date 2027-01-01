<?php

namespace App\Http\Requests\Companies;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Company;
use App\Support\Uploads\SafeSvgRule;
use App\Support\Uploads\UploadTokenRule;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Aturan bersama Store/Update perusahaan (T4D-PR1, #1069).
 *
 * - `bail` sebelum setiap aturan DB (`exists`/`unique`) agar input array/bool tidak pernah 500.
 * - Desimal ditolak bila berupa notasi ilmiah (`1e5`) atau melebihi presisi kolom (regex ketat).
 * - Kolom NOT NULL ber-default memakai `sometimes` + `required` (null eksplisit ditolak).
 * - Logo dan gambar tanda tangan diunggah via token chunk upload (`UploadTokenRule`), dipromosikan di dalam transaksi
 *   controller. `clear_pdf_signature` menghapus gambar tersimpan; token baru menang bila keduanya dikirim.
 */
abstract class AbstractCompanyRequest extends AuthorizedFormRequest
{
    public const LOGO_PURPOSE = 'company_entity_logo';

    public const SIGNATURE_PURPOSE = 'company_signature';

    /** Dicetak sebagai teks di kop PDF, jadi skema `http(s)://` opsional. */
    private const WEBSITE_PATTERN = '/\A(?:https?:\/\/)?[a-z0-9-]+(?:\.[a-z0-9-]+)+(?::\d{1,5})?(?:\/\S*)?\z/i';

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $current = $this->currentCompany();
        // Pada PUT parsial, kolom yang tidak dikirim dibiarkan (fallback ke atribut $current di after()).
        $partial = $current !== null ? ['sometimes'] : [];

        return [
            'code' => [...$partial, 'bail', 'required', 'string', 'max:30', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/',
                Rule::unique('companies', 'code')->ignore($current?->id)],
            'name' => [...$partial, 'bail', 'required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'bail', 'string', 'max:255'],
            'tax_id' => ['nullable', 'bail', 'string', 'regex:/\A\d{16}\z/'],
            'is_pkp' => ['sometimes', 'required', 'boolean'],
            'base_currency_id' => ['nullable', 'bail', $this->plainIdRule(), 'integer', 'exists:currencies,id'],
            'parent_company_id' => ['nullable', 'bail', $this->plainIdRule(), 'integer', 'exists:companies,id'],
            'ownership_percentage' => ['sometimes', 'bail', 'required', 'regex:/\A-?\d{1,3}(\.\d{1,2})?\z/', 'numeric', 'between:0,100'],
            'consolidation_method' => ['sometimes', 'bail', 'required', 'string', Rule::in(Company::CONSOLIDATION_METHODS)],
            'acquisition_date' => ['nullable', 'bail', 'string', 'date_format:Y-m-d'],
            'acquisition_exchange_rate' => ['nullable', 'bail', 'regex:/\A\d{1,12}(\.\d{1,6})?\z/', 'numeric', 'gt:0'],
            'is_default' => ['sometimes', 'required', 'boolean'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'portal_enabled' => ['sometimes', 'required', 'boolean'],
            'budget_control_mode' => ['sometimes', 'bail', 'required', 'string', Rule::in(Company::BUDGET_CONTROL_MODES)],
            'sales_backorder_enabled' => ['sometimes', 'nullable', 'boolean'],
            'logo_upload_id' => ['nullable', 'bail', new UploadTokenRule(self::LOGO_PURPOSE), SafeSvgRule::forUploadToken()],
            'address' => ['nullable', 'bail', 'string', 'max:1000'],
            'phone' => ['nullable', 'bail', 'string', 'max:50'],
            'email' => ['nullable', 'bail', 'string', 'email', 'max:255'],
            'website' => ['nullable', 'bail', 'string', 'max:255', 'regex:' . self::WEBSITE_PATTERN],
            'pdf_signer_name' => ['nullable', 'bail', 'string', 'max:255'],
            'pdf_signer_title' => ['nullable', 'bail', 'string', 'max:255'],
            'pdf_signature_upload_id' => ['nullable', 'bail', new UploadTokenRule(self::SIGNATURE_PURPOSE), SafeSvgRule::forUploadToken()],
            'clear_pdf_signature' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ownership_percentage.regex' => __('company.invalid_decimal'),
            'acquisition_exchange_rate.regex' => __('company.invalid_decimal'),
            'website.regex' => __('company.invalid_website'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $current = $this->currentCompany();

            $this->validateParent($validator, $current);
            $this->validateDefaultFlags($validator, $current);
        });
    }

    /**
     * Company yang sedang diubah (null pada pembuatan).
     */
    protected function currentCompany(): ?Company
    {
        $company = $this->route('company');

        return $company instanceof Company ? $company : null;
    }

    /**
     * Tolak bool/array/notasi non-ID sebelum aturan DB (rule `integer` menerima `true` sebagai 1).
     */
    private function plainIdRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_bool($value) || (! is_int($value) && ! (is_string($value) && preg_match('/\A[1-9]\d*\z/', $value) === 1))) {
                $fail(__('company.invalid_id', ['attribute' => $attribute]));
            }
        };
    }

    private function validateParent(Validator $validator, ?Company $current): void
    {
        if ($current === null || ! $this->filled('parent_company_id')) {
            return;
        }

        $parentId = (int) $this->input('parent_company_id');

        if ($parentId === $current->id) {
            $validator->errors()->add('parent_company_id', __('company.parent_self'));

            return;
        }

        if (Company::parentChainReaches($parentId, $current->id)) {
            $validator->errors()->add('parent_company_id', __('company.parent_cycle'));
        }
    }

    private function validateDefaultFlags(Validator $validator, ?Company $current): void
    {
        $isDefault = $this->has('is_default') ? $this->boolean('is_default') : ($current->is_default ?? false);
        $isActive = $this->has('is_active') ? $this->boolean('is_active') : ($current->is_active ?? true);

        $unmarksDefault = $current?->is_default === true && $this->has('is_default') && ! $this->boolean('is_default');

        if ($unmarksDefault || ($isDefault && ! $isActive)) {
            $validator->errors()->add(
                $unmarksDefault ? 'is_default' : 'is_active',
                __('company.cannot_deactivate_default'),
            );
        }
    }
}
