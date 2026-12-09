<?php

namespace App\Http\Requests\Tax;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use App\Models\TaxInvoice;
use Illuminate\Validation\Rule;

/**
 * Buat Faktur Pajak normal dari CustomerInvoice (keluaran) atau SupplierBill (masukan).
 */
class StoreTaxInvoiceRequest extends TaxInvoiceRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge($this->commonRules(), [
            'source_type' => ['required', 'string', Rule::in([CustomerInvoice::class, SupplierBill::class])],
            'source_id' => ['required', 'integer', 'min:1'],
            'tax_period_month' => ['required_with:tax_period_year', 'nullable', 'integer', 'between:1,12'],
            'tax_period_year' => ['required_with:tax_period_month', 'nullable', 'integer', 'between:2000,2100'],
        ]);
    }

    /**
     * Arah & cabang diturunkan dari sumber (CustomerInvoice = output, SupplierBill = input).
     * Sumber yang tidak ada atau tidak valid dilewati di sini; controller sudah 404 untuk kasus itu.
     *
     * @return array{branch_id: int, direction: string, replacement_sequence: int, ignore_id: int|null}|null
     */
    protected function scopeForNumberUniqueness(): ?array
    {
        $sourceType = $this->input('source_type');
        $sourceId = $this->input('source_id');

        if (! is_string($sourceType) || ! is_numeric($sourceId)) {
            return null;
        }

        $branchId = match ($sourceType) {
            CustomerInvoice::class => CustomerInvoice::query()->whereKey((int) $sourceId)->value('branch_id'),
            SupplierBill::class => SupplierBill::query()->whereKey((int) $sourceId)->value('branch_id'),
            default => null,
        };

        // Cabang sumber di luar cabang caller diperlakukan sama dengan source tidak ada (404 dari controller),
        // sehingga pengecekan uniqueness tidak menjadi oracle lintas cabang.
        $allowedBranchId = $this->resolveBranchScope(null);

        if ($branchId === null || ($allowedBranchId !== null && (int) $branchId !== $allowedBranchId)) {
            return null;
        }

        // Cabang sumber milik perusahaan lain (user view_all_branches tanpa view_all_companies) juga diperlakukan
        // sebagai source tidak ada: uniqueness nomor tidak boleh memeriksa tax_invoices tenant lain.
        $companyId = $this->branchScopeCompanyId($this->user());

        if ($companyId !== null) {
            $branchCompanyId = Branch::query()->whereKey((int) $branchId)->value('company_id')
                ?? app(CompanyScopeResolver::class)->defaultCompanyId();

            if ($branchCompanyId !== null && (int) $branchCompanyId !== $companyId) {
                return null;
            }
        }

        return [
            'branch_id' => (int) $branchId,
            'direction' => $sourceType === CustomerInvoice::class ? TaxInvoice::DIRECTION_OUTPUT : TaxInvoice::DIRECTION_INPUT,
            'replacement_sequence' => 0,
            'ignore_id' => null,
        ];
    }
}
