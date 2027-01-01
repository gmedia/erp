<?php

namespace App\Http\Resources\Companies;

use App\Models\Company;
use App\Support\BrandingStorage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Throwable;

/**
 * @mixin Company
 */
class CompanyResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'ulid' => $this->ulid,
            'code' => $this->code,
            'name' => $this->name,
            'legal_name' => $this->legal_name,
            'tax_id' => $this->tax_id,
            'is_pkp' => $this->is_pkp,
            'base_currency_id' => $this->base_currency_id,
            'base_currency' => $this->whenLoaded('baseCurrency', fn () => $this->baseCurrency === null ? null : [
                'id' => $this->baseCurrency->id,
                'code' => $this->baseCurrency->code,
                'name' => $this->baseCurrency->name,
            ]),
            'parent_company_id' => $this->parent_company_id,
            'parent_company' => $this->whenLoaded('parentCompany', fn () => $this->parentCompany === null ? null : [
                'id' => $this->parentCompany->id,
                'ulid' => $this->parentCompany->ulid,
                'code' => $this->parentCompany->code,
                'name' => $this->parentCompany->name,
            ]),
            'ownership_percentage' => $this->ownership_percentage,
            'consolidation_method' => $this->consolidation_method,
            'acquisition_date' => $this->acquisition_date?->format('Y-m-d'),
            'acquisition_exchange_rate' => $this->acquisition_exchange_rate,
            'logo_path' => $this->logo_path,
            'logo_url' => $this->logoUrl(),
            'address' => $this->address,
            'phone' => $this->phone,
            'email' => $this->email,
            'website' => $this->website,
            'pdf_signer_name' => $this->pdf_signer_name,
            'pdf_signer_title' => $this->pdf_signer_title,
            // Disk branding bisa dibaca tanpa login, jadi path dan URL tanda tangan tidak dikirim ke klien.
            'has_pdf_signature' => $this->pdf_signature_path !== null && $this->pdf_signature_path !== '',
            'is_default' => $this->is_default,
            'is_active' => $this->is_active,
            'portal_enabled' => (bool) $this->portal_enabled,
            'budget_control_mode' => $this->budget_control_mode ?? Company::BUDGET_CONTROL_OFF,
            'sales_backorder_enabled' => $this->sales_backorder_enabled === null ? null : (bool) $this->sales_backorder_enabled,
            'branches_count' => $this->whenCounted('branches'),
            'subsidiaries_count' => $this->whenCounted('subsidiaries'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    private function logoUrl(): ?string
    {
        if (! is_string($this->logo_path) || $this->logo_path === '') {
            return null;
        }

        try {
            return BrandingStorage::url($this->logo_path);
        } catch (Throwable) {
            return null;
        }
    }
}
