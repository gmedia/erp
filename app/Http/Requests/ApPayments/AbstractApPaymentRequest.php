<?php

namespace App\Http\Requests\ApPayments;

use App\Actions\ApPayments\SyncApPaymentAllocationsAction;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasBankPaymentRules;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Http\Requests\Concerns\ValidatesAllocationCurrencyMatch;
use App\Http\Requests\Concerns\ValidatesDocumentExchangeRate;
use App\Models\ApPaymentAllocation;
use App\Models\SupplierBill;
use Illuminate\Contracts\Validation\Validator;

abstract class AbstractApPaymentRequest extends AuthorizedFormRequest
{
    use HasBankPaymentRules;
    use HasSometimesArrayRules;
    use ValidatesAllocationCurrencyMatch;
    use ValidatesDocumentExchangeRate;

    public function rules(): array
    {
        return [
            ...$this->documentExchangeRateRules(),
            'payment_number' => $this->withSometimes([
                'nullable',
                'string',
                'max:255',
                $this->paymentNumberUniqueRule(),
            ]),
            'supplier_id' => $this->withSometimes(['required', 'integer', 'exists:suppliers,id']),
            ...$this->bankPaymentSharedRules(
                'payment_date',
                ['bank_transfer', 'cash', 'check', 'giro', 'other'],
            ),
            'total_amount' => $this->withSometimes(['required', 'numeric', 'gt:0']),
            'status' => $this->withSometimes([
                'required',
                'string',
                // POST tidak boleh membuat pembayaran langsung berstatus hasil rekonsiliasi.
                // PUT boleh mengirim ulang status tersimpan atau mentransisikan confirmed -> reconciled.
                $this->usesSometimes()
                    ? 'in:draft,pending_approval,confirmed,reconciled,cancelled,void'
                    : 'in:draft,pending_approval,confirmed,cancelled,void',
            ]),

            'allocations' => $this->itemsRules(),
            'allocations.*.supplier_bill_id' => [$this->itemRequiredRule(), 'integer', 'exists:supplier_bills,id'],
            'allocations.*.allocated_amount' => [$this->itemRequiredRule(), 'numeric', 'gt:0'],
            'allocations.*.discount_taken' => ['nullable', 'numeric', 'min:0'],
            'allocations.*.withholding_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999999.99'],
            'allocations.*.withholding_tax_slip_id' => ['nullable', 'integer', 'min:1'],
            'allocations.*.notes' => ['nullable', 'string'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function ($validator): void {
            // B5: payload alokasi/currency bukan tipe yang diharapkan diabaikan (422, bukan 500).
            $allocations = $this->input('allocations', []);
            $allocations = is_array($allocations) ? $allocations : [];
            $paymentId = $this->route('apPayment')?->id;
            $supplierId = (int) ($this->input('supplier_id') ?? $this->route('apPayment')?->supplier_id);
            $rawCurrency = $this->input('currency');
            $headerCurrency = is_string($rawCurrency) ? $rawCurrency : $this->storedCurrency('apPayment');

            $this->validateDocumentExchangeRate($validator, $headerCurrency);
            $this->validateAllocationCurrencies(
                $validator,
                $headerCurrency,
                collect($allocations)
                    ->map(fn ($row) => is_array($row) ? ($row['supplier_bill_id'] ?? null) : null)
                    ->filter(fn ($id) => is_numeric($id)),
                fn (int $billId): ?string => $this->scopedDocumentCurrency(SupplierBill::class, $billId),
                'allocations',
            );

            foreach ($allocations as $index => $allocation) {
                if (! is_array($allocation) || empty($allocation['supplier_bill_id']) || empty($allocation['allocated_amount'])) {
                    continue;
                }

                // Bill di luar cabang user diperlakukan tidak ada (ZERO cross-branch oracle).
                $bill = $this->scopedDocumentQuery(SupplierBill::class, (int) $allocation['supplier_bill_id'])->first();
                if (! $bill instanceof SupplierBill) {
                    continue;
                }

                if ($supplierId !== 0 && (int) $bill->supplier_id !== $supplierId) {
                    $validator->errors()->add(
                        "allocations.{$index}.supplier_bill_id",
                        __('ap_payment.bill_supplier_mismatch'),
                    );

                    continue;
                }

                // Only posted payments bind the quota; drafts are re-checked on confirm.
                // Issue #437: kas + diskon sama-sama memakan sisa bill.
                $existingAllocated = ApPaymentAllocation::where('supplier_bill_id', $bill->id)
                    ->when(
                        $paymentId,
                        fn ($q) => $q->where('ap_payment_id', '!=', $paymentId),
                    )
                    ->whereHas(
                        'payment',
                        fn ($q) => $q->whereIn('status', SyncApPaymentAllocationsAction::POSTED_STATUSES),
                    )
                    ->selectRaw('COALESCE(SUM(allocated_amount + discount_taken + withholding_amount), 0) as settled')
                    ->value('settled');

                $newTotal = $existingAllocated + (float) $allocation['allocated_amount']
                    + (float) ($allocation['discount_taken'] ?? 0)
                    + (float) ($allocation['withholding_amount'] ?? 0);

                if ($newTotal > (float) $bill->grand_total) {
                    $validator->errors()->add(
                        "allocations.{$index}.allocated_amount",
                        __('ap_payment.allocation_exceeds_bill', [
                            'max' => (float) $bill->grand_total - $existingAllocated,
                        ])
                    );
                }
            }
        });
    }

    abstract protected function paymentNumberUniqueRule(): string|object;

    abstract protected function usesSometimes(): bool;
}
