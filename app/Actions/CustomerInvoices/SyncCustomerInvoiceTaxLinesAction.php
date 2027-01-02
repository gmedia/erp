<?php

namespace App\Actions\CustomerInvoices;

use App\Actions\Concerns\SnapshotsDocumentFx;
use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\ExchangeRate;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Currency\DocumentFxCalculator;
use App\Services\Currency\DocumentFxSnapshotService;
use App\Services\Tax\LineTaxSnapshotCalculator;
use App\Services\Tax\TaxRuleLookupService;
use App\Support\Accounting\BcMath;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Validation\ValidationException;

/**
 * Menghitung `tax_document_lines` faktur setelah barisnya dibuat (#2021) atau dibuat ulang (#1993).
 *
 * Baris pajak menunjuk id baris faktur. Bila id itu sudah tidak ada, jurnal memakai `line_total` (termasuk PPN)
 * sebagai pendapatan lalu menambahkan PPN sekali lagi.
 *
 * Faktur tidak menyimpan grup pajaknya. Urutannya: grup yang dipilih pemanggil, grup pada baris pajak yang ada, lalu grup
 * perusahaan yang tarifnya cocok. Tanpa ketiganya faktur tidak disentuh (mode legacy).
 *
 * Tidak membuka transaksi: pemanggil wajib membungkusnya bersama pembuatan ulang baris.
 */
class SyncCustomerInvoiceTaxLinesAction
{
    use SnapshotsDocumentFx;

    public function __construct(
        private readonly SyncDocumentTaxLinesAction $syncDocumentTaxLines,
        private readonly ResolveExchangeRateAction $exchangeRates,
        private readonly TaxRuleLookupService $taxRules,
        private readonly LineTaxSnapshotCalculator $lineTax,
    ) {}

    /**
     * @throws ValidationException 422 bila baris kena pajak tidak lagi punya aturan PPN yang berlaku
     */
    public function execute(CustomerInvoice $invoice, ?int $taxGroupId = null): void
    {
        $taxGroupId ??= $this->explicitTaxGroupId($invoice)
            ?? $this->storedTaxGroupId($invoice)
            ?? $this->matchingTaxGroupId($invoice);

        if ($taxGroupId === null) {
            return;
        }

        $taxLines = $this->syncDocumentTaxLines->execute(
            $invoice,
            $taxGroupId,
            $invoice->invoice_date->toDateString(),
            $this->taxExchangeRate($invoice),
        );

        $this->reconcileLineTotals($invoice, $taxLines);
        $this->reconcileHeader($invoice);
    }

    /**
     * Draf yang disunting sebelum #1993 masih membawa baris pajak yatim; perbaiki sebelum dijurnal.
     */
    public function repairOrphans(CustomerInvoice $invoice): void
    {
        $hasOrphans = $invoice->taxDocumentLines()
            ->where('taxable_item_type', (new CustomerInvoiceItem)->getMorphClass())
            ->whereNotIn('taxable_item_id', $invoice->items()->select('id'))
            ->exists();

        if ($hasOrphans) {
            $this->execute($invoice);
        }
    }

    /**
     * Grup pajak dari baris yang memilih `tax_rule_id` eksplisit. Aturan wajib arah penjualan
     * (`ppn_output`), sudah disetujui U6, dan masih aktif/berlaku pada tanggal faktur.
     */
    private function explicitTaxGroupId(CustomerInvoice $invoice): ?int
    {
        /** @var EloquentCollection<int, CustomerInvoiceItem> $items */
        $items = $invoice->items()->whereNotNull('tax_rule_id')->get(['id', 'tax_rule_id']);

        if ($items->isEmpty()) {
            return null;
        }

        $ruleIds = $items->pluck('tax_rule_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();
        $rules = TaxRule::query()->whereKey($ruleIds->all())->get()->keyBy('id');
        $groupId = null;

        foreach ($items as $item) {
            $rule = $rules->get((int) $item->tax_rule_id);

            if (! $rule instanceof TaxRule) {
                $this->throwTaxRuleNotEffective($invoice);
            }

            if (! $this->lineTax->supportsDirection($rule, LineTaxSnapshotCalculator::OUTPUT_VAT_TYPE)) {
                throw ValidationException::withMessages([
                    'items' => [__('customer_invoices.tax_rule_direction_invalid')],
                ]);
            }

            if (! $rule->isConsultantApproved()) {
                throw ValidationException::withMessages([
                    'items' => [__('customer_invoices.tax_rule_u6_required')],
                ]);
            }

            $ruleGroupId = (int) $rule->tax_group_id;
            $groupId ??= $ruleGroupId;

            if ($ruleGroupId !== $groupId) {
                $this->throwTaxRuleNotEffective($invoice);
            }
        }

        $activeRuleIds = $this->taxRules->activeRulesFor((int) $groupId, $invoice->invoice_date->toDateString())
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        foreach ($ruleIds as $ruleId) {
            if (! in_array((int) $ruleId, $activeRuleIds, true)) {
                $this->throwTaxRuleNotEffective($invoice);
            }
        }

        return (int) $groupId;
    }

    private function throwTaxRuleNotEffective(CustomerInvoice $invoice): never
    {
        throw ValidationException::withMessages([
            'items' => [__('customer_invoices.tax_rule_not_effective', [
                'date' => $invoice->invoice_date->toDateString(),
            ])],
        ]);
    }

    private function storedTaxGroupId(CustomerInvoice $invoice): ?int
    {
        $taxRuleId = $invoice->taxDocumentLines()->orderBy('id')->value('tax_rule_id');

        return $taxRuleId === null
            ? null
            : (int) TaxRule::query()->whereKey($taxRuleId)->value('tax_group_id');
    }

    /**
     * Form faktur manual hanya mengirim persen pajak per baris (#2021). Grup yang dipakai adalah grup aktif milik
     * perusahaan faktur yang satu-satunya pajak penjualannya PPN keluaran eksklusif dengan tarif itu. Tarif efektif
     * (tarif x pengali DPP) didahulukan karena total faktur tetap sama dengan yang diketik.
     *
     * Null bila semua baris bebas pajak, tarifnya lebih dari satu, atau tidak ada grup yang cocok: pajak tidak ditebak.
     */
    private function matchingTaxGroupId(CustomerInvoice $invoice): ?int
    {
        $percents = $invoice->items()->where('tax_percent', '>', 0)->distinct()->pluck('tax_percent');

        if ($invoice->company_id === null || $percents->count() !== 1) {
            return null;
        }

        $percent = (string) $percents->first();
        $groups = TaxGroup::query()->active()->orderBy('id');
        CompanyQueryScope::apply($groups, $invoice->company_id);

        $rules = $groups->pluck('id')
            ->map(fn (mixed $groupId): ?TaxRule => $this->soleOutputVatRule((int) $groupId, $invoice->invoice_date->toDateString()))
            ->filter();

        $match = $rules->first(fn (TaxRule $rule): bool => bccomp(
            BcMath::round(bcmul($rule->rate_percent, $rule->dpp_multiplier, 12), 2),
            $percent,
            2,
        ) === 0) ?? $rules->first(fn (TaxRule $rule): bool => bccomp($rule->rate_percent, $percent, 4) === 0);

        return $match?->tax_group_id;
    }

    private function soleOutputVatRule(int $taxGroupId, string $date): ?TaxRule
    {
        $rules = $this->taxRules->activeRulesFor($taxGroupId, $date)
            ->reject(fn (TaxRule $rule): bool => $rule->tax_type === 'ppn_input');
        $rule = $rules->first();

        return $rules->count() === 1 && $rule?->tax_type === 'ppn_output' && ! $rule->is_inclusive && ! $rule->is_withholding
            ? $rule
            : null;
    }

    /**
     * `line_total` = nilai bersih + PPN dari baris pajaknya. Tarif nominal baris bisa berbeda dari pajak sebenarnya
     * (DPP nilai lain, harga termasuk PPN).
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $taxLines
     */
    private function reconcileLineTotals(CustomerInvoice $invoice, EloquentCollection $taxLines): void
    {
        $vatLines = $taxLines->where('is_withholding', false)->groupBy('taxable_item_id');

        foreach ($invoice->items()->where('tax_percent', '>', 0)->get() as $item) {
            /** @var CustomerInvoiceItem $item */
            $itemVatLines = $vatLines->get($item->getKey());

            if ($itemVatLines === null) {
                throw ValidationException::withMessages([
                    'items' => [__('customer_invoices.tax_rule_not_effective', [
                        'date' => $invoice->invoice_date->toDateString(),
                    ])],
                ]);
            }

            $itemUpdates = [
                'line_total' => $itemVatLines->reduce(
                    fn (string $total, TaxDocumentLine $line): string => bcadd($total, (string) $line->tax_amount, 2),
                    (string) $itemVatLines->first()->base_amount,
                ),
            ];

            if ($item->tax_rule_id !== null) {
                $first = $itemVatLines->first();

                if ($first instanceof TaxDocumentLine) {
                    $itemUpdates['dpp_multiplier_snapshot'] = (string) $first->dpp_multiplier_snapshot;
                    $itemUpdates['dpp_amount'] = (string) $first->dpp_amount;
                    $itemUpdates['tax_amount'] = $itemVatLines->reduce(
                        fn (string $total, TaxDocumentLine $line): string => bcadd($total, (string) $line->tax_amount, 2),
                        '0.00',
                    );
                }
            }

            $item->update($itemUpdates);
        }
    }

    /**
     * Header seimbang (subtotal - diskon + pajak = grand total), lalu nilai dasar mengikuti total akhir.
     */
    private function reconcileHeader(CustomerInvoice $invoice): void
    {
        $taxAmount = (string) $invoice->tax_amount;
        $grandTotal = (string) $invoice->grand_total;
        $subtotal = bcsub(bcadd($grandTotal, (string) $invoice->discount_amount, 2), $taxAmount, 2);

        $invoice->update([
            'subtotal' => $subtotal,
            ...$this->fxSnapshot($invoice, $subtotal, $taxAmount, $grandTotal),
        ]);
    }

    /**
     * Kurs baris pajak: IDR = 1; valas memakai Kurs Pajak KMK pada tanggal faktur, selain itu kurs komersial faktur.
     * Urutan yang sama dengan GenerateSubscriptionInvoiceAction, satu-satunya penerbit faktur valas kena pajak.
     */
    private function taxExchangeRate(CustomerInvoice $invoice): string
    {
        if (DocumentFxSnapshotService::isBase($invoice->currency)) {
            return '1.000000';
        }

        $taxRate = $this->exchangeRates->resolveRecord(
            $invoice->currency,
            Currency::BASE_IDR,
            ExchangeRate::TYPE_TAX_KMK,
            $invoice->invoice_date,
            $invoice->branch_id,
            $invoice->company_id,
        );

        return $taxRate === null
            ? (string) $invoice->exchange_rate
            : DocumentFxCalculator::validatedRateOrFail((string) $taxRate->rate, $invoice->currency, $invoice->invoice_date);
    }
}
