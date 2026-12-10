<?php

namespace App\Actions\Tax;

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Actions\Tax\Concerns\InteractsWithTaxInvoicePeriod;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Membuat Faktur Pajak normal (document_kind = faktur_pajak, replacement_sequence = 0) atau
 * Nota Retur POS atas `PosRefund` (T6C-POS-PR10, #1262).
 *
 * - Keluaran (output) bersumber dari CustomerInvoice, PosOrder B2B, atau PosRefund (nota retur);
 *   masukan (input) dari SupplierBill.
 * - DPP & PPN default dijumlahkan dari baris pajak non-withholding dalam mata uang transaksi,
 *   lalu dikonversi dengan Kurs Pajak KMK (bukan kurs komersial PSAK 10).
 */
class CreateTaxInvoiceAction
{
    use InteractsWithTaxInvoicePeriod;

    public function __construct(
        private readonly ResolveExchangeRateAction $resolveExchangeRate,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  Sudah tervalidasi oleh FormRequest.
     */
    public function execute(array $payload): TaxInvoice
    {
        $source = $this->resolveSource($payload);
        $direction = $this->directionFor($source);
        $taxDate = Carbon::parse($payload['tax_date']);
        $branchId = (int) $source->branch_id;
        $currency = strtoupper(trim($this->sourceCurrency($source)));
        $taxExchangeRate = $this->resolveKmkExchangeRate(
            $this->resolveExchangeRate,
            $payload['tax_exchange_rate'] ?? null,
            $currency,
            $taxDate,
            $branchId,
        );
        $snapshot = $this->sourceSnapshot($source);
        $defaults = $this->defaultAmounts($source, $direction, $branchId);
        $documentKind = $this->documentKindFor($source, $payload);

        return DB::transaction(function () use ($payload, $source, $direction, $taxDate, $currency, $taxExchangeRate, $branchId, $snapshot, $defaults, $documentKind): TaxInvoice {
            $this->assertTaxDateOpen($taxDate, $branchId);
            $this->assertPeriodOpenFor($payload, $taxDate, $branchId);
            $this->assertPosRefundWithinOriginal($source, $defaults, $payload);

            return TaxInvoice::query()->create([
                'branch_id' => $branchId,
                'company_id' => $this->sourceCompanyId($source, $branchId),
                'direction' => $direction,
                'document_kind' => $documentKind,
                'source_type' => $source->getMorphClass(),
                'source_id' => $source->getKey(),
                'replaced_tax_invoice_id' => $payload['replaced_tax_invoice_id'] ?? null,
                'tax_invoice_number' => (string) $payload['tax_invoice_number'],
                'transaction_code' => $payload['transaction_code'] ?? null,
                'replacement_sequence' => 0,
                'tax_date' => $taxDate->toDateString(),
                ...$this->taxPeriodFor($taxDate, $payload),
                ...$snapshot,
                'counterparty_npwp_16' => $payload['counterparty_npwp_16'] ?? $snapshot['counterparty_npwp_16'],
                'counterparty_nik' => $payload['counterparty_nik'] ?? $snapshot['counterparty_nik'],
                'counterparty_nitku_22' => $payload['counterparty_nitku_22'] ?? $snapshot['counterparty_nitku_22'],
                'counterparty_address' => $payload['counterparty_address'] ?? $snapshot['counterparty_address'],
                'currency' => $currency,
                'tax_exchange_rate' => $taxExchangeRate,
                'dpp_idr' => $payload['dpp_idr'] ?? $this->toIdr($defaults['dpp'], $taxExchangeRate),
                'ppn_idr' => $payload['ppn_idr'] ?? $this->toIdr($defaults['ppn'], $taxExchangeRate),
                'ppnbm_idr' => $payload['ppnbm_idr'] ?? $this->toIdr($defaults['ppnbm'], $taxExchangeRate),
                'status' => TaxInvoice::STATUS_DRAFT,
                'created_by' => $payload['created_by'] ?? null,
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resolveSource(array $payload): CustomerInvoice|SupplierBill|PosOrder|PosRefund
    {
        $sourceType = (string) $payload['source_type'];
        $sourceId = (int) $payload['source_id'];

        return match ($sourceType) {
            CustomerInvoice::class => CustomerInvoice::query()->with('customer')->findOrFail($sourceId),
            SupplierBill::class => SupplierBill::query()->with('supplier')->findOrFail($sourceId),
            PosOrder::class => PosOrder::query()->with('customer')->findOrFail($sourceId),
            PosRefund::class => PosRefund::query()->with(['order.customer', 'items.orderItem'])->findOrFail($sourceId),
            default => throw new InvalidArgumentException('Unsupported tax invoice source: ' . $sourceType),
        };
    }

    private function directionFor(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source): string
    {
        return $source instanceof SupplierBill
            ? TaxInvoice::DIRECTION_INPUT
            : TaxInvoice::DIRECTION_OUTPUT;
    }

    /**
     * Nota retur POS wajib bertipe `nota_retur`; sumber lain default `faktur_pajak`.
     *
     * @param  array<string, mixed>  $payload
     */
    private function documentKindFor(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source, array $payload): string
    {
        if ($source instanceof PosRefund) {
            return TaxInvoice::KIND_NOTA_RETUR;
        }

        $documentKind = (string) ($payload['document_kind'] ?? TaxInvoice::KIND_FAKTUR_PAJAK);

        if ($documentKind !== TaxInvoice::KIND_FAKTUR_PAJAK) {
            throw new InvalidArgumentException('Unsupported tax invoice document kind for this source: ' . $documentKind);
        }

        return $documentKind;
    }

    private function sourceCurrency(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source): string
    {
        if ($source instanceof PosRefund) {
            $order = $source->order()->first();

            return (string) ($order instanceof PosOrder ? $order->currency : Currency::BASE_IDR);
        }

        return (string) ($source->currency ?: Currency::BASE_IDR);
    }

    private function sourceCompanyId(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source, int $branchId): ?int
    {
        $companyId = $source->getAttribute('company_id');

        return $companyId !== null ? (int) $companyId : $this->companyIdForBranch($branchId);
    }

    /**
     * Snapshot identitas lawan transaksi: Customer/Supplier, snapshot POS, atau pesanan asal refund.
     *
     * @return array{counterparty_name: string, counterparty_npwp_16: ?string, counterparty_nik: ?string, counterparty_nitku_22: ?string, counterparty_address: ?string}
     */
    private function sourceSnapshot(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source): array
    {
        if ($source instanceof CustomerInvoice) {
            return $this->counterpartySnapshot($source->customer);
        }

        if ($source instanceof SupplierBill) {
            return $this->counterpartySnapshot($source->supplier);
        }

        $order = $source instanceof PosRefund ? $source->order()->first() : $source;

        if (! $order instanceof PosOrder) {
            throw new InvalidArgumentException('POS tax invoice source has no order snapshot.');
        }

        $customerName = $order->customer_id !== null
            ? Customer::query()->whereKey($order->customer_id)->value('name')
            : null;

        return [
            'counterparty_name' => (string) ($order->counterparty_name ?? $customerName ?? ''),
            'counterparty_npwp_16' => $order->counterparty_npwp_16,
            'counterparty_nik' => $order->counterparty_nik,
            'counterparty_nitku_22' => $order->counterparty_nitku_22,
            'counterparty_address' => $order->counterparty_address ?? $order->customer()->value('address'),
        ];
    }

    /**
     * DPP & PPN default dari baris VAT non-withholding (ppn_output / ppn_input sesuai arah),
     * PPnBM dari baris tax_type = ppnbm. Baris PPh withholding tidak pernah ikut dihitung.
     * DPP dihitung sekali dari baris VAT (tidak digandakan dengan baris PPnBM).
     *
     * @return array{dpp: string, ppn: string, ppnbm: string}
     */
    private function defaultAmounts(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source, string $direction, int $branchId): array
    {
        if ($source instanceof PosOrder) {
            return $this->posOrderAmounts($source, $direction);
        }

        if ($source instanceof PosRefund) {
            return [
                'dpp' => $this->plainDecimal((string) $source->dpp_amount),
                'ppn' => $this->plainDecimal((string) $source->tax_amount),
                'ppnbm' => '0',
            ];
        }

        $vatTaxType = $direction === TaxInvoice::DIRECTION_OUTPUT ? 'ppn_output' : 'ppn_input';

        $vatLines = $this->nonWithholdingLines($source, $branchId, $vatTaxType);
        $ppnbmLines = $this->nonWithholdingLines($source, $branchId, 'ppnbm');

        return [
            'dpp' => $this->sumDecimal($vatLines, 'dpp_amount'),
            'ppn' => $this->sumDecimal($vatLines, 'tax_amount'),
            'ppnbm' => $this->sumDecimal($ppnbmLines, 'tax_amount'),
        ];
    }

    /**
     * Total DPP/PPN baris pesanan POS B2B per jenis pajak aturan (non-withholding).
     *
     * @return array{dpp: string, ppn: string, ppnbm: string}
     */
    private function posOrderAmounts(PosOrder $order, string $direction): array
    {
        $vatTaxType = $direction === TaxInvoice::DIRECTION_OUTPUT ? 'ppn_output' : 'ppn_input';

        $rows = PosOrderItem::query()
            ->join('tax_rules', 'tax_rules.id', '=', 'pos_order_items.tax_rule_id')
            ->where('pos_order_items.pos_order_id', $order->getKey())
            ->where('tax_rules.is_withholding', false)
            ->groupBy('tax_rules.tax_type')
            ->selectRaw('tax_rules.tax_type AS tax_type, COALESCE(SUM(pos_order_items.dpp_amount), 0) AS total_dpp, COALESCE(SUM(pos_order_items.tax_amount), 0) AS total_tax')
            ->get();

        $vat = $rows->firstWhere('tax_type', $vatTaxType);
        $ppnbm = $rows->firstWhere('tax_type', 'ppnbm');

        return [
            'dpp' => $this->plainDecimal((string) ($vat->total_dpp ?? '0')),
            'ppn' => $this->plainDecimal((string) ($vat->total_tax ?? '0')),
            'ppnbm' => $this->plainDecimal((string) ($ppnbm->total_tax ?? '0')),
        ];
    }

    /**
     * Nota retur POS tidak boleh melebihi faktur pajak asal yang ditautkan pesanan B2B.
     *
     * @param  array{dpp: string, ppn: string, ppnbm: string}  $defaults
     * @param  array<string, mixed>  $payload
     */
    private function assertPosRefundWithinOriginal(CustomerInvoice|SupplierBill|PosOrder|PosRefund $source, array $defaults, array $payload): void
    {
        if (! $source instanceof PosRefund) {
            return;
        }

        $original = TaxInvoice::query()->find($payload['replaced_tax_invoice_id'] ?? null);

        if (! $original instanceof TaxInvoice || $original->direction !== TaxInvoice::DIRECTION_OUTPUT) {
            throw ValidationException::withMessages([
                'replaced_tax_invoice_id' => __('tax_invoices.original_not_replaceable', ['status' => 'missing']),
            ]);
        }

        $this->assertOriginalReplaceable($original);
        $this->assertNotaReturWithinOriginalCaps($original, $defaults['dpp'], $defaults['ppn'], $defaults['ppnbm']);
    }

    /**
     * @return EloquentCollection<int, TaxDocumentLine>
     */
    private function nonWithholdingLines(CustomerInvoice|SupplierBill $source, int $branchId, string $taxType): EloquentCollection
    {
        /** @var MorphMany<TaxDocumentLine, CustomerInvoice|SupplierBill> $relation */
        $relation = $source->taxDocumentLines();

        return $relation
            ->where('is_withholding', false)
            ->where('branch_id', $branchId)
            ->where('tax_type', $taxType)
            ->get();
    }

    /**
     * Penjumlahan string bcmath agar tidak ada pembulatan float pada nilai pajak.
     *
     * @param  EloquentCollection<int, TaxDocumentLine>  $lines
     */
    private function sumDecimal(EloquentCollection $lines, string $column): string
    {
        return $lines->reduce(
            fn (string $carry, TaxDocumentLine $line): string => bcadd($carry, $this->plainDecimal((string) $line->{$column}), 8),
            '0',
        );
    }
}
