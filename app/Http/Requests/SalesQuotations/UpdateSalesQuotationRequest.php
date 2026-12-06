<?php

namespace App\Http\Requests\SalesQuotations;

use App\Models\SalesQuotation;
use App\Support\Access\BranchScopeResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class UpdateSalesQuotationRequest extends AbstractSalesQuotationRequest
{
    /**
     * Pembaruan parsial: kolom header wajib hanya diperiksa bila dikirim.
     * Items tetap wajib bila dikirim ulang (sinkron penuh), tidak boleh null.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        $rules['customer_id'] = ['sometimes', 'integer', 'exists:customers,id'];
        $rules['branch_id'] = ['sometimes', 'integer', 'exists:branches,id'];
        $rules['quotation_date'] = ['sometimes', 'date'];
        $rules['items'] = ['sometimes', 'array', 'min:1'];

        return $rules;
    }

    /**
     * Cek cabang dilakukan sebelum validasi payload (rules), agar user cabang lain
     * mendapat 404 - bukan 422 yang membocorkan keberadaan dan kondisi record cabang lain.
     */
    protected function prepareForValidation(): void
    {
        $quotation = $this->route('sales_quotation');

        if (! $quotation instanceof SalesQuotation) {
            return;
        }

        $allowedBranchId = app(BranchScopeResolver::class)->resolve($this->user(), null);

        if ($allowedBranchId !== null && $quotation->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }
}
