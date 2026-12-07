<?php

namespace App\Actions\Tax;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\Currency;
use App\Models\CustomerInvoice;
use App\Models\SupplierBill;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Siklus hidup Bukti Potong PPh (T1A-PR5): buat, ubah, terbitkan, batalkan, hapus.
 *
 * Setiap mutasi memakai baris terkunci dan penguncian periode (PeriodClosing + FiscalYear).
 * Jumlah PPh = dpp * tarif / 100 dengan bcmath; IDR = jumlah * Kurs Pajak KMK.
 */
class WithholdingTaxSlipAction
{
    use InteractsWithTaxInvoicePeriod;

    public function __construct(
        private readonly ResolveExchangeRateAction $resolveExchangeRate,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Sudah tervalidasi FormRequest.
     */
    public function create(array $payload, int $branchId, ?int $createdBy): WithholdingTaxSlip
    {
        return DB::transaction(function () use ($payload, $branchId, $createdBy): WithholdingTaxSlip {
            $slipDate = Carbon::parse($payload['slip_date']);
            $this->assertTaxDateOpen($slipDate, $branchId);
            $this->assertPeriodOpenFor($payload, $slipDate, $branchId);

            $rule = $this->withholdingRuleFor((int) $payload['tax_rule_id']);
            $payload['tax_exchange_rate'] = $this->resolveSlipExchangeRate($payload, $slipDate, $branchId);
            $attributes = $this->amountsFor($payload, $rule);
            $this->assertLinkForDirection($payload, $branchId);

            return WithholdingTaxSlip::query()->create([
                'branch_id' => $branchId,
                'company_id' => $this->companyIdForBranch($branchId),
                ...$this->linkAttributes($payload),
                'direction' => (string) $payload['direction'],
                'slip_number' => (string) $payload['slip_number'],
                'slip_date' => $slipDate->toDateString(),
                ...$this->taxPeriodFor($slipDate, $payload),
                'tax_rule_id' => $rule->getKey(),
                ...$attributes,
                'counterparty_name' => (string) $payload['counterparty_name'],
                'counterparty_npwp_16' => $payload['counterparty_npwp_16'] ?? null,
                'counterparty_nik' => $payload['counterparty_nik'] ?? null,
                'counterparty_nitku_22' => $payload['counterparty_nitku_22'] ?? null,
                'status' => WithholdingTaxSlip::STATUS_DRAFT,
                'created_by' => $createdBy,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function update(WithholdingTaxSlip $slip, array $payload): WithholdingTaxSlip
    {
        return DB::transaction(function () use ($slip, $payload): WithholdingTaxSlip {
            $locked = WithholdingTaxSlip::query()->whereKey($slip->getKey())->lockForUpdate()->firstOrFail();

            $this->assertDraft($locked);
            // Periode lama (tersimpan) harus terbuka; PUT tidak boleh memindahkan slip dari periode tertutup.
            $this->assertSlipPeriodOpen($locked);

            $slipDate = isset($payload['slip_date']) ? Carbon::parse($payload['slip_date']) : Carbon::parse($locked->slip_date);
            $this->assertTaxDateOpen($slipDate, $locked->branch_id, $locked->company_id);

            $snapshot = $this->snapshotPayload($locked);
            // Tarif & akun lama hanya dibawa bila rule tidak berubah; rule baru dihitung ulang dari master
            // (kecuali payload mengirim rate/akun eksplisit, yang tetap divalidasi terhadap rule baru).
            if (isset($payload['tax_rule_id']) && (int) $payload['tax_rule_id'] !== (int) $locked->tax_rule_id) {
                unset($snapshot['rate_percent_snapshot'], $snapshot['account_id']);
            }
            // Mata uang berubah tanpa kurs baru: kurs lama (mis. IDR 1.000000) tidak boleh terbawa ke USD.
            if (isset($payload['currency'])) {
                $newCurrency = $this->normalizeCurrency($payload['currency']);

                if ($newCurrency !== strtoupper((string) $locked->currency)) {
                    unset($snapshot['tax_exchange_rate']);
                }
            }

            $merged = [...$snapshot, ...$payload];
            // Periode baru (tanggal + masa pajak eksplisit) juga harus terbuka.
            $this->assertPeriodOpenFor($merged, $slipDate, $locked->branch_id, $locked->company_id);

            $rule = $this->withholdingRuleFor((int) $merged['tax_rule_id']);
            // Kurs eksplisit/lama dipertahankan; hanya kosong yang diisi ulang dari kurs KMK.
            if (array_key_exists('tax_exchange_rate', $payload) && trim((string) $payload['tax_exchange_rate']) === '') {
                $merged['tax_exchange_rate'] = null;
            }
            $storedRate = $merged['tax_exchange_rate'] ?? null;
            if ($storedRate === null || trim((string) $storedRate) === '') {
                $merged['tax_exchange_rate'] = $this->resolveSlipExchangeRate($merged, $slipDate, (int) $locked->branch_id);
            } elseif (array_key_exists('tax_exchange_rate', $payload)) {
                $merged['tax_exchange_rate'] = DocumentFxCalculator::validatedRateOrFail(
                    (string) $payload['tax_exchange_rate'],
                    $this->normalizeCurrency($merged['currency'] ?? null),
                    $slipDate->toDateString(),
                );
            }
            $attributes = $this->amountsFor($merged, $rule);
            $this->assertLinkForDirection($merged, (int) $locked->branch_id);

            $locked->update([
                ...$this->linkAttributes($merged),
                'direction' => (string) $merged['direction'],
                'slip_number' => (string) $merged['slip_number'],
                'slip_date' => $slipDate->toDateString(),
                ...$this->taxPeriodFor($slipDate, $merged),
                'tax_rule_id' => $rule->getKey(),
                ...$attributes,
                'counterparty_name' => (string) $merged['counterparty_name'],
                'counterparty_npwp_16' => $merged['counterparty_npwp_16'] ?? null,
                'counterparty_nik' => $merged['counterparty_nik'] ?? null,
                'counterparty_nitku_22' => $merged['counterparty_nitku_22'] ?? null,
            ]);

            return $locked->refresh();
        });
    }

    public function issue(WithholdingTaxSlip $slip): WithholdingTaxSlip
    {
        return DB::transaction(function () use ($slip): WithholdingTaxSlip {
            $locked = WithholdingTaxSlip::query()->whereKey($slip->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== WithholdingTaxSlip::STATUS_DRAFT) {
                throw ValidationException::withMessages([
                    'status' => __('withholding_tax.slip_not_issuable'),
                ]);
            }

            $this->assertSlipPeriodOpen($locked);
            $locked->update(['status' => WithholdingTaxSlip::STATUS_ISSUED]);

            return $locked->refresh();
        });
    }

    public function void(WithholdingTaxSlip $slip): WithholdingTaxSlip
    {
        return DB::transaction(function () use ($slip): WithholdingTaxSlip {
            $locked = WithholdingTaxSlip::query()->whereKey($slip->getKey())->lockForUpdate()->firstOrFail();

            // Hanya draft/issued yang boleh dibatalkan; allocated/exported/void ditolak.
            if (! in_array($locked->status, [WithholdingTaxSlip::STATUS_DRAFT, WithholdingTaxSlip::STATUS_ISSUED], true)) {
                throw ValidationException::withMessages([
                    'status' => __('withholding_tax.slip_not_voidable'),
                ]);
            }

            $this->assertSlipPeriodOpen($locked);
            $locked->update(['status' => WithholdingTaxSlip::STATUS_VOID]);

            return $locked->refresh();
        });
    }

    public function delete(WithholdingTaxSlip $slip): void
    {
        DB::transaction(function () use ($slip): void {
            $locked = WithholdingTaxSlip::query()->whereKey($slip->getKey())->lockForUpdate()->firstOrFail();

            $this->assertDraft($locked);
            $this->assertSlipPeriodOpen($locked);

            $locked->delete();
        });
    }

    /**
     * Kurs Pajak KMK untuk slip bila payload tidak mengirim kurs: IDR = 1, mata uang asing dari
     * kurs `tax_kmk` pada tanggal slip (tanpa fallback ke PSAK 10).
     *
     * @param  array<string, mixed>  $payload
     */
    private function resolveSlipExchangeRate(array $payload, Carbon $slipDate, int $branchId): string
    {
        return $this->resolveKmkExchangeRate(
            $this->resolveExchangeRate,
            $payload['tax_exchange_rate'] ?? null,
            $this->normalizeCurrency($payload['currency'] ?? null),
            $slipDate,
            $branchId,
        );
    }

    /**
     * Mata uang ternormalisasi (trim + uppercase); kosong/spasi dianggap IDR.
     */
    private function normalizeCurrency(mixed $currency): string
    {
        $raw = trim((string) ($currency ?? ''));

        return $raw !== '' ? strtoupper($raw) : Currency::BASE_IDR;
    }

    private function assertDraft(WithholdingTaxSlip $slip): void
    {
        if ($slip->status !== WithholdingTaxSlip::STATUS_DRAFT) {
            throw ValidationException::withMessages([
                'status' => __('withholding_tax.slip_not_draft'),
            ]);
        }
    }

    /**
     * Penguncian periode untuk dokumen yang sudah ada: slip_date dan masa pajak eksplisit harus terbuka.
     */
    private function assertSlipPeriodOpen(WithholdingTaxSlip $slip): void
    {
        $slipDate = Carbon::parse($slip->slip_date);
        $this->assertTaxDateOpen($slipDate, $slip->branch_id, $slip->company_id);

        if ((int) $slip->tax_period_year !== (int) $slipDate->year || (int) $slip->tax_period_month !== (int) $slipDate->month) {
            $this->assertTaxDateOpen(Carbon::create((int) $slip->tax_period_year, (int) $slip->tax_period_month, 1), $slip->branch_id, $slip->company_id);
        }
    }

    /**
     * Aturan pajak harus berstatus pemotongan PPh (is_withholding = true).
     */
    private function withholdingRuleFor(int $taxRuleId): TaxRule
    {
        $rule = TaxRule::query()->find($taxRuleId);

        if ($rule === null || ! $rule->is_withholding) {
            throw ValidationException::withMessages([
                'tax_rule_id' => __('withholding_tax.slip_rule_not_withholding'),
            ]);
        }

        return $rule;
    }

    /**
     * Tarif & akun default dari aturan pajak bila tidak dikirim; bila dikirim harus konsisten.
     * Jumlah PPh & IDR dihitung dengan bcmath (skala 8 internal, pembulatan half-up 2 desimal).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string|int>
     */
    private function amountsFor(array $payload, TaxRule $rule): array
    {
        $ratePercent = isset($payload['rate_percent_snapshot'])
            ? $this->plainDecimal((string) $payload['rate_percent_snapshot'])
            : $this->plainDecimal((string) $rule->rate_percent);

        if (isset($payload['rate_percent_snapshot']) && bccomp($ratePercent, $this->plainDecimal((string) $rule->rate_percent), 4) !== 0) {
            throw ValidationException::withMessages([
                'rate_percent_snapshot' => __('withholding_tax.rate_or_account_mismatch'),
            ]);
        }

        if (isset($payload['account_id']) && (int) $payload['account_id'] !== (int) $rule->account_id) {
            throw ValidationException::withMessages([
                'account_id' => __('withholding_tax.rate_or_account_mismatch'),
            ]);
        }

        $exchangeRate = $this->plainDecimal($payload['tax_exchange_rate'] ?? '1.000000');
        if (bccomp($exchangeRate, '0', 6) <= 0) {
            throw ValidationException::withMessages([
                'tax_exchange_rate' => __('withholding_tax.exchange_rate_invalid'),
            ]);
        }

        $dpp = $this->plainDecimal($payload['dpp_amount']);
        $withholding = $this->roundHalfUpDecimal(bcdiv(bcmul($dpp, $ratePercent, 8), '100', 8));

        return [
            'account_id' => (int) $rule->account_id,
            'currency' => $this->normalizeCurrency($payload['currency'] ?? null),
            'dpp_amount' => $this->roundHalfUpDecimal($dpp),
            'rate_percent_snapshot' => $ratePercent,
            'withholding_amount' => $withholding,
            'tax_exchange_rate' => $exchangeRate,
            'withholding_amount_idr' => $this->toIdr($withholding, $exchangeRate),
        ];
    }

    /**
     * Tautan wajib konsisten dengan arah: customer invoice untuk receivable_credit, supplier bill untuk payable_withheld.
     * Dokumen cabang lain atau tidak ada memakai pesan sama (zero oracle).
     *
     * @param  array<string, mixed>  $payload
     */
    private function assertLinkForDirection(array $payload, int $branchId): void
    {
        $direction = (string) ($payload['direction'] ?? '');
        $isReceivable = $direction === WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT;
        $oppositeField = $isReceivable ? 'supplier_bill_id' : 'customer_invoice_id';

        // FK arah berlawanan tidak boleh diisi (422, bukan diam-diam).
        if (($payload[$oppositeField] ?? null) !== null && ($payload[$oppositeField] ?? '') !== '') {
            throw ValidationException::withMessages([
                $oppositeField => __('withholding_tax.slip_target_invalid'),
            ]);
        }

        // Target aktif boleh null (Bukti Potong belum terikat dokumen); bila terisi harus milik cabang ini.
        $targetId = $payload[$isReceivable ? 'customer_invoice_id' : 'supplier_bill_id'] ?? null;

        if ($targetId === null || $targetId === '') {
            return;
        }

        $modelClass = $isReceivable ? CustomerInvoice::class : SupplierBill::class;
        $field = $isReceivable ? 'customer_invoice_id' : 'supplier_bill_id';
        $this->assertBranchOwned($modelClass, $field, $targetId, $branchId);
    }

    private function assertBranchOwned(string $modelClass, string $field, mixed $id, int $branchId): void
    {
        $ownerBranch = $modelClass::query()->whereKey((int) $id)->value('branch_id');

        // Tidak ada atau cabang lain: pesan sama (zero oracle lintas cabang).
        if ($ownerBranch === null || (int) $ownerBranch !== $branchId) {
            throw ValidationException::withMessages([
                $field => __('withholding_tax.slip_target_invalid'),
            ]);
        }
    }

    /**
     * FK target sesuai arah; FK arah berlawanan selalu null (dibersihkan bila direction berubah).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, int|null>
     */
    private function linkAttributes(array $payload): array
    {
        $isReceivable = ($payload['direction'] ?? null) === WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT;

        return [
            'customer_invoice_id' => $isReceivable && isset($payload['customer_invoice_id'])
                ? (int) $payload['customer_invoice_id']
                : null,
            'supplier_bill_id' => ! $isReceivable && isset($payload['supplier_bill_id'])
                ? (int) $payload['supplier_bill_id']
                : null,
        ];
    }

    /**
     * Nilai yang tersimpan dipakai sebagai dasar saat update sebagian.
     *
     * @return array<string, mixed>
     */
    private function snapshotPayload(WithholdingTaxSlip $slip): array
    {
        return [
            'direction' => $slip->direction,
            'slip_number' => $slip->slip_number,
            'slip_date' => $slip->slip_date->toDateString(),
            'tax_period_month' => (int) $slip->tax_period_month,
            'tax_period_year' => (int) $slip->tax_period_year,
            'tax_rule_id' => $slip->tax_rule_id,
            'customer_invoice_id' => $slip->customer_invoice_id,
            'supplier_bill_id' => $slip->supplier_bill_id,
            'dpp_amount' => $slip->dpp_amount,
            'rate_percent_snapshot' => $slip->rate_percent_snapshot,
            'account_id' => $slip->account_id,
            'tax_exchange_rate' => $slip->tax_exchange_rate,
            'currency' => $slip->currency,
            'counterparty_name' => $slip->counterparty_name,
            'counterparty_npwp_16' => $slip->counterparty_npwp_16,
            'counterparty_nik' => $slip->counterparty_nik,
            'counterparty_nitku_22' => $slip->counterparty_nitku_22,
        ];
    }
}
