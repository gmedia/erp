<?php

namespace App\Actions\AccountingPosting;

use App\Actions\AccountingPosting\Concerns\ConvertsJournalLinesToBaseCurrency;
use App\Actions\AccountingPosting\Concerns\PostsRealizedFxSettlement;
use App\Actions\AccountingPosting\Concerns\PostsWithholdingSlipLines;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Exceptions\ApiErrorException;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Currency;
use App\Models\JournalEntry;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PostArReceiptJournalAction
{
    use ConvertsJournalLinesToBaseCurrency;
    use PostsRealizedFxSettlement;
    use PostsWithholdingSlipLines;

    public const AR_CONTROL_ACCOUNT_CODE = '11200';

    public const AR_DISCOUNT_ACCOUNT_CODE = '41900';

    public function __construct(
        private CreateJournalEntryAction $createJournalEntry,
        private ResolveControlAccountAction $resolveControlAccount,
    ) {}

    public function execute(ArReceipt $arReceipt): ?JournalEntry
    {
        if ($arReceipt->journal_entry_id !== null) {
            /** @var JournalEntry|null $existing */
            $existing = $arReceipt->journalEntry()->first();

            return $existing;
        }

        if ($arReceipt->status !== 'confirmed') {
            return null;
        }

        return DB::transaction(function () use ($arReceipt): JournalEntry {
            $amount = round((float) $arReceipt->total_amount, 2);

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'total_amount' => 'Cannot post a receipt with non-positive total amount.',
                ]);
            }

            $entryDate = $arReceipt->receipt_date->format('Y-m-d');

            if ($this->isForeignCurrency($arReceipt->currency)) {
                return $this->postForeign($arReceipt, $entryDate);
            }

            // B4: receipt IDR tidak boleh membawa alokasi valas (422 fx.allocation_currency_mismatch).
            $this->assertIdrAllocationsOnly($arReceipt);

            $arAccount = $this->resolveControlAccount->execute(self::AR_CONTROL_ACCOUNT_CODE, $entryDate);

            // Issue #437: diskon alokasi dijurnal ke akun diskon; AR dikredit sebesar kas + diskon.
            $discount = round((float) $arReceipt->allocations()->sum('discount_given'), 2);
            $withholding = $this->receiptWithholdingLines($arReceipt, $entryDate);
            $withholdingTotal = $this->sumWithholding($withholding);
            $lines = [
                [
                    'account_id' => (int) $arReceipt->bank_account_id,
                    'debit' => $amount,
                    'credit' => 0,
                    'memo' => "Receipt {$arReceipt->receipt_number}",
                ],
                [
                    'account_id' => $arAccount->id,
                    'debit' => 0,
                    'credit' => round($amount + $discount + $withholdingTotal, 2),
                    'memo' => "Receipt {$arReceipt->receipt_number}",
                ],
            ];

            if ($discount > 0) {
                $discountAccount = $this->resolveControlAccount->execute(self::AR_DISCOUNT_ACCOUNT_CODE, $entryDate);
                $lines[] = [
                    'account_id' => $discountAccount->id,
                    'debit' => $discount,
                    'credit' => 0,
                    'memo' => "Discount {$arReceipt->receipt_number}",
                ];
            }

            // T1A-PR5: hanya bila ada alokasi berslip (withholding > 0). Mode legacy tidak berubah.
            foreach ($withholding as $line) {
                $lines[] = [
                    'account_id' => $line['account_id'],
                    'debit' => $line['amount'],
                    'credit' => 0,
                    'memo' => "Withholding {$arReceipt->receipt_number}",
                ];
            }

            return $this->persist($arReceipt, $entryDate, $lines);
        });
    }

    /**
     * Penerimaan valas (T2A-PR4, #1020). Kas, diskon, dan PPh dikonversi ke base IDR pada kurs
     * penerimaan; AR dikredit pada kurs historis tiap invoice; selisih kurs terealisasi ke akun GL FX.
     *
     * Kas adalah angka penyeimbang: Dr kas + Dr rugi = Cr AR + Cr diskon + Cr PPh + Cr laba.
     */
    private function postForeign(ArReceipt $arReceipt, string $entryDate): JournalEntry
    {
        $payRate = DocumentFxCalculator::validatedRateOrFail(
            (string) $arReceipt->exchange_rate,
            strtoupper((string) $arReceipt->currency),
            $entryDate,
        );
        $allocations = ArReceiptAllocation::query()
            ->where('ar_receipt_id', $arReceipt->id)
            ->with('customerInvoice')
            ->get();
        $this->assertSameCurrencyAllocations($arReceipt, $allocations);

        $arCredit = '0.00';
        $realized = '0.00';
        $discountBase = '0.00';
        $allocatedCash = '0.00';

        foreach ($allocations as $allocation) {
            $invoice = $allocation->customerInvoice;
            $docRate = DocumentFxCalculator::validatedRateOrFail(
                (string) $invoice->exchange_rate,
                strtoupper((string) $invoice->currency),
                $entryDate,
            );
            $allocatedCash = bcadd($allocatedCash, (string) $allocation->allocated_amount, 2);
            // Settlement valas per alokasi = kas + diskon + PPh berslip (PPh tanpa slip bukan kas, tidak dijurnal).
            $settlement = bcadd(
                bcadd((string) $allocation->allocated_amount, (string) $allocation->discount_given, 2),
                $allocation->withholding_tax_slip_id !== null ? (string) $allocation->withholding_amount : '0.00',
                2,
            );
            $parts = $this->realizedFxForAllocation($settlement, $docRate, $payRate, isAr: true);

            $arCredit = bcadd($arCredit, $parts['doc_base'], 2);
            $realized = bcadd($realized, $parts['realized'], 2);
            $discountBase = bcadd($discountBase, $this->baseOf((string) $allocation->discount_given, $payRate), 2);

            $allocation->forceFill([
                'settled_base_amount' => $parts['settled_base'],
                'realized_fx_gain_loss' => $parts['realized'],
            ])->save();
        }

        // Kas tak teralokasi (unapplied) dikreditkan ke AR pada kurs penerimaan, sehingga kas tetap masuk GL.
        $unallocated = bcsub((string) $arReceipt->total_amount, $allocatedCash, 2);
        if (bccomp($unallocated, '0', 2) < 0) {
            throw ValidationException::withMessages([
                'allocations' => 'Allocated amount exceeds the receipt total amount.',
            ]);
        }
        if (bccomp($unallocated, '0', 2) > 0) {
            $arCredit = bcadd($arCredit, $this->baseOf($unallocated, $payRate), 2);
        }

        $withholding = $this->receiptWithholdingLines($arReceipt, $entryDate);
        $withholdingBase = '0.00';
        foreach ($withholding as $line) {
            $withholdingBase = bcadd($withholdingBase, $this->baseOf($line['amount'], $payRate), 2);
        }

        // Diskon & PPh adalah Dr (beban/aset pajak), laba kurs Cr, rugi kurs Dr:
        // Dr kas + Dr diskon + Dr PPh + Dr rugi = Cr AR + Cr laba  =>  kas = AR + laba - rugi - diskon - PPh.
        $gain = bccomp($realized, '0', 2) > 0 ? $realized : '0.00';
        $loss = bccomp($realized, '0', 2) < 0 ? bcmul($realized, '-1', 2) : '0.00';
        $cashBase = bcsub(bcsub(bcsub(bcadd($arCredit, $gain, 2), $loss, 2), $discountBase, 2), $withholdingBase, 2);

        $arAccount = $this->resolveControlAccount->execute(self::AR_CONTROL_ACCOUNT_CODE, $entryDate);
        $memo = "Receipt {$arReceipt->receipt_number}";
        $lines = [
            ['account_id' => (int) $arReceipt->bank_account_id, 'debit' => (float) $cashBase, 'credit' => 0, 'memo' => $memo],
            ['account_id' => $arAccount->id, 'debit' => 0, 'credit' => (float) $arCredit, 'memo' => $memo],
        ];

        if (bccomp($discountBase, '0', 2) > 0) {
            $discountAccount = $this->resolveControlAccount->execute(self::AR_DISCOUNT_ACCOUNT_CODE, $entryDate);
            $lines[] = [
                'account_id' => $discountAccount->id,
                'debit' => (float) $discountBase,
                'credit' => 0,
                'memo' => "Discount {$arReceipt->receipt_number}",
            ];
        }

        foreach ($withholding as $line) {
            $lines[] = [
                'account_id' => $line['account_id'],
                'debit' => (float) $this->baseOf($line['amount'], $payRate),
                'credit' => 0,
                'memo' => "Withholding {$arReceipt->receipt_number}",
            ];
        }

        $fxLine = $this->realizedFxLine($realized, $this->resolveControlAccount, $entryDate, "FX {$arReceipt->receipt_number}");
        if ($fxLine !== null) {
            $lines[] = $fxLine;
        }

        return $this->persist($arReceipt, $entryDate, $lines);
    }

    /**
     * @return list<array{account_id: int, amount: float}>
     */
    private function receiptWithholdingLines(ArReceipt $arReceipt, string $entryDate): array
    {
        return $this->withholdingLinesFor(
            $this->withholdingRowsFromAllocations(
                ArReceiptAllocation::query()
                    ->where('ar_receipt_id', $arReceipt->id)
                    ->whereNotNull('withholding_tax_slip_id')
                    ->where('withholding_amount', '>', 0)
                    ->with('withholdingTaxSlip')
                    ->get(),
            ),
            $this->resolveControlAccount,
            $entryDate,
            'tax_pph_prepaid_default_account_id',
        );
    }

    /**
     * Penerimaan IDR hanya boleh mengalokasikan invoice IDR (422 fx.allocation_currency_mismatch).
     */
    private function assertIdrAllocationsOnly(ArReceipt $arReceipt): void
    {
        $foreign = ArReceiptAllocation::query()
            ->where('ar_receipt_id', $arReceipt->id)
            ->whereHas('customerInvoice', fn ($q) => $q->where('currency', '!=', Currency::BASE_IDR))
            ->exists();

        if ($foreign) {
            throw ApiErrorException::translated(
                422,
                'fx.allocation_currency_mismatch',
                'fx.allocation_currency_mismatch',
            );
        }
    }

    /**
     * Setiap invoice wajib berdenominasi sama dengan penerimaan (422 fx.allocation_currency_mismatch).
     *
     * @param  Collection<int, ArReceiptAllocation>  $allocations
     */
    private function assertSameCurrencyAllocations(ArReceipt $arReceipt, Collection $allocations): void
    {
        $expected = strtoupper((string) $arReceipt->currency);

        foreach ($allocations as $allocation) {
            if (strtoupper((string) $allocation->customerInvoice->currency) !== $expected) {
                throw ApiErrorException::translated(
                    422,
                    'fx.allocation_currency_mismatch',
                    'fx.allocation_currency_mismatch',
                );
            }
        }
    }

    private function baseOf(string|int|float $amount, string $rate): string
    {
        return app(DocumentFxCalculator::class)->toBaseAmount($amount, $rate);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function persist(ArReceipt $arReceipt, string $entryDate, array $lines): JournalEntry
    {
        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $entryDate,
            'reference' => $arReceipt->receipt_number,
            'description' => "AR Receipt {$arReceipt->receipt_number}",
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => ArReceipt::class,
            'source_id' => $arReceipt->id,
            'branch_id' => $arReceipt->branch_id,
            'lines' => $lines,
        ]);

        $arReceipt->forceFill([
            'journal_entry_id' => $journalEntry->id,
        ])->save();

        return $journalEntry;
    }
}
