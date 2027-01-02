<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Menentukan record yang memenuhi syarat satu batch ekspor dan menegakkan gerbang U6
 * (blueprint T1A §2 #4). Dipakai saat request (422 sebelum antre) dan ulang di job
 * (defense-in-depth bila persetujuan dicabut ketika batch masih antre).
 */
class CoretaxBatchDatasetResolver
{
    public function __construct(
        private readonly CoretaxBupot21Dataset $payroll,
        private readonly CoretaxDigunggungDataset $digunggung,
        private readonly CoretaxRetailInvoiceDataset $retailInvoice,
        private readonly CoretaxVatOutputDataset $vatOutput,
        private readonly CoretaxReturPmDataset $returPm,
        private readonly CoretaxBppuDataset $bppu,
        private readonly CoretaxBpmpDataset $bpmp,
        private readonly CoretaxBpa1Dataset $bpa1,
    ) {}

    /**
     * Record eligible untuk batch. Produksi hanya status siap; simulasi juga menerima status
     * yang sudah diekspor agar konsultan dapat mengulang pengujian.
     *
     * @return Collection<int, covariant Model|array<string, mixed>> baris array untuk Bukti Potong PPh 21 karyawan
     */
    public function resolve(CoretaxExportBatch $batch): Collection
    {
        if ($this->digunggung->isDigunggung($batch)) {
            return $this->digunggung->rows($batch);
        }

        if ($this->payroll->isBupot21($batch)) {
            return $this->payroll->rows($batch);
        }

        $records = $this->isWithholdingType($batch)
            ? $this->slips($batch, (bool) $batch->is_simulation)->get()
            : $this->invoicesFor($batch)->get();

        return $records->values()->toBase();
    }

    /**
     * Baris siap tulis untuk templat. Klaim dan penandaan exported tetap memakai record dari
     * {@see resolve()}; hanya templat resmi bertingkat yang memerlukan pemetaan tambahan.
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     * @return Collection<int, covariant Model|array<string, mixed>>
     */
    public function exportRows(CoretaxExportBatch $batch, CoretaxExportTemplate $template, Collection $records): Collection
    {
        if (! isset($template->mapping_config['document'])) {
            return $records;
        }

        return match ($template->export_type) {
            CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML => $this->vatOutput->rows($template, $records),
            CoretaxExportTemplate::TYPE_NOTA_RETUR_XML => $this->returPm->rows($template, $records),
            CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML => $this->retailInvoice->rows($batch, $template, $records),
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML => $this->bppu->rows($records),
            CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML => $this->bpmp->rows($records),
            CoretaxExportTemplate::TYPE_BUPOT21_A1_XML => $this->bpa1->rows($records),
            default => $records,
        };
    }

    /**
     * Tegakkan gerbang U6. Melempar ApiErrorException (422) bila gagal.
     * Mode simulasi selalu lolos (blueprint §2 #4).
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     */
    public function assertGate(CoretaxExportBatch $batch, CoretaxExportTemplate $template, Collection $records): void
    {
        if ($batch->is_simulation) {
            return;
        }

        if (! $template->is_active) {
            throw ApiErrorException::translated(422, 'coretax_export.template_inactive', 'coretax_export.template_inactive');
        }

        if (! $template->isConsultantApproved()) {
            throw ApiErrorException::translated(422, 'coretax_export.template_u6_required', 'coretax_export.template_u6_required');
        }

        if ($records->isEmpty()) {
            // Nota retur penjualan bisa saja berstatus siap ekspor, jadi pesan umum akan menyesatkan.
            throw ApiErrorException::translated(
                422,
                'coretax_export.no_eligible_records',
                $batch->export_type === CoretaxExportTemplate::TYPE_NOTA_RETUR_XML
                    ? 'coretax_export.retur_pm_no_purchase_returns'
                    : 'coretax_export.no_eligible_records',
            );
        }

        // Bukti Potong PPh 21 karyawan dihitung dari payroll (bukan TaxRule); gerbangnya izin + U6 template.
        if (! $this->payroll->isBupot21($batch) && $this->hasUnapprovedRule($batch, $records)) {
            throw ApiErrorException::translated(422, 'coretax_export.tax_rule_u6_required', 'coretax_export.tax_rule_u6_required');
        }
    }

    /**
     * Faktur (VAT output/input/nota retur) sesuai jenis batch.
     *
     * Faktur Pengganti keluaran tidak ikut: impor XML DJP hanya membuat faktur `Normal`, sehingga
     * pengganti akan tercatat sebagai faktur baru dan PPN-nya terlapor dua kali. Penggantian
     * dilakukan di portal Coretax dari faktur asalnya.
     *
     * Nota retur keluaran juga tidak ikut: berkas DJP `InputTaxInvoiceReturn` diisi oleh pembeli. Retur
     * penjualan dibuat pelanggan di Coretax, dan perusahaan sebagai penjual hanya menyetujuinya di sana.
     *
     * @return Builder<TaxInvoice>
     */
    private function invoicesFor(CoretaxExportBatch $batch): Builder
    {
        $simulation = (bool) $batch->is_simulation;
        $vatKinds = [TaxInvoice::KIND_FAKTUR_PAJAK, TaxInvoice::KIND_FAKTUR_PENGGANTI];

        return match ($batch->export_type) {
            CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML => $this->invoices($batch, TaxInvoice::DIRECTION_OUTPUT, [TaxInvoice::KIND_FAKTUR_PAJAK], $simulation),
            CoretaxExportTemplate::TYPE_VAT_INPUT_CSV => $this->invoices($batch, TaxInvoice::DIRECTION_INPUT, $vatKinds, $simulation),
            CoretaxExportTemplate::TYPE_NOTA_RETUR_XML => $this->invoices($batch, TaxInvoice::DIRECTION_INPUT, [TaxInvoice::KIND_NOTA_RETUR], $simulation),
            default => throw new InvalidArgumentException('Jenis ekspor Coretax tidak dikenal.'),
        };
    }

    /**
     * @param  list<string>  $kinds
     * @return Builder<TaxInvoice>
     */
    private function invoices(CoretaxExportBatch $batch, string $direction, array $kinds, bool $simulation): Builder
    {
        $statuses = $simulation
            ? [TaxInvoice::STATUS_READY_TO_EXPORT, TaxInvoice::STATUS_EXPORTED]
            : [TaxInvoice::STATUS_READY_TO_EXPORT];

        return TaxInvoice::query()
            ->with('replacedTaxInvoice')
            ->where('branch_id', $batch->branch_id)
            ->where('direction', $direction)
            ->where('tax_period_year', $batch->tax_period_year)
            ->where('tax_period_month', $batch->tax_period_month)
            ->whereIn('document_kind', $kinds)
            ->whereIn('status', $statuses)
            ->when(! $simulation, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'))
            ->orderBy('tax_date')
            ->orderBy('id');
    }

    /**
     * Berkas BPPU hanya memuat PPh yang dipotong perusahaan. Kredit pajak (`receivable_credit`) adalah
     * bukti potong terbitan pelanggan dan dilaporkan oleh pelanggan itu; rekap CSV tetap memuat keduanya.
     *
     * @return Builder<WithholdingTaxSlip>
     */
    private function slips(CoretaxExportBatch $batch, bool $simulation): Builder
    {
        $statuses = $simulation
            ? [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED, WithholdingTaxSlip::STATUS_EXPORTED]
            : [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED];

        return WithholdingTaxSlip::query()
            ->with('taxRule')
            ->where('branch_id', $batch->branch_id)
            ->where('tax_period_year', $batch->tax_period_year)
            ->where('tax_period_month', $batch->tax_period_month)
            ->whereIn('status', $statuses)
            ->when(
                $batch->export_type === CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
                fn (Builder $query): Builder => $query->where('direction', WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD),
            )
            ->when(! $simulation, fn (Builder $query): Builder => $query->whereNull('coretax_export_batch_id'))
            ->orderBy('slip_date')
            ->orderBy('id');
    }

    /**
     * Fail-closed per record: True bila ada record yang tidak meresolusi aturan pajak, atau bila
     * salah satu aturan yang dirujuk belum disetujui U6 (cek jumlah exact).
     *
     * - Bukti Potong wajib `tax_rule_id > 0`.
     * - Faktur wajib >= 1 `TaxDocumentLine.tax_rule_id` non-withholding milik cabang yang sama,
     *   atau snapshot `supplier_bill_items.tax_rule_id` untuk tagihan pemasok.
     * - Nota retur memakai rincian miliknya sendiri, lalu fallback ke faktur asal
     *   (`replacedTaxInvoice`) bila tidak punya rincian; tanpa keduanya dianggap tidak ter-rule.
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     */
    private function hasUnapprovedRule(CoretaxExportBatch $batch, Collection $records): bool
    {
        $ruleIds = collect();
        $withholding = $this->isWithholdingType($batch);
        $invoiceRuleIds = $withholding ? [] : $this->batchInvoiceRuleIds($records);

        foreach ($records as $record) {
            // Baris agregasi Digunggung adalah array DTO: U6 diverifikasi dari `tax_rule_id`
            // eksplisit, bukan dengan menganggap semua baris array sebagai fail-closed.
            if (is_array($record)) {
                $ruleId = (int) ($record['tax_rule_id'] ?? 0);

                if ($ruleId <= 0) {
                    return true;
                }

                $ruleIds->push($ruleId);

                continue;
            }

            // Baris array lain (payroll) tidak ber-TaxRule sehingga sudah fail-closed di atas.
            $recordRuleIds = $withholding
                ? $this->slipRuleIds($record)
                : $this->resolvedInvoiceRuleIds($record, $invoiceRuleIds);

            // Bukti Potong tanpa tax_rule_id valid (0) atau faktur tanpa rincian = fail-closed.
            if ($recordRuleIds->isEmpty() || $recordRuleIds->contains(fn (int $id): bool => $id <= 0)) {
                return true;
            }

            $ruleIds = $ruleIds->merge($recordRuleIds);
        }

        $uniqueIds = $ruleIds->unique()->values();

        return TaxRule::query()
            ->whereIn('id', $uniqueIds)
            ->whereNotNull('consultant_approved_at')
            ->count() !== $uniqueIds->count();
    }

    /**
     * @return Collection<int, int>
     */
    private function slipRuleIds(Model $slip): Collection
    {
        return collect([(int) $slip->getAttribute('tax_rule_id')]);
    }

    /**
     * Aturan non-withholding seluruh faktur/nota retur sekaligus, termasuk fallback snapshot
     * `supplier_bill_items.tax_rule_id` untuk tagihan pemasok tanpa rincian pajak.
     *
     * @param  Collection<int, covariant Model|array<string, mixed>>  $records
     * @return array<int, list<int>> id faktur => id aturan pajak
     */
    private function batchInvoiceRuleIds(Collection $records): array
    {
        $invoices = [];

        foreach ($records as $record) {
            if (is_array($record)) {
                continue;
            }

            $invoices[(int) $record->getKey()] = $record;

            if ($record->getAttribute('document_kind') === TaxInvoice::KIND_NOTA_RETUR) {
                $replaced = $record->getAttribute('replacedTaxInvoice');

                if ($replaced instanceof TaxInvoice) {
                    $invoices[(int) $replaced->getKey()] = $replaced;
                }
            }
        }

        if ($invoices === []) {
            return [];
        }

        $sourceIds = [];
        $sourceTypes = [];

        foreach ($invoices as $invoice) {
            $sourceId = (int) $invoice->getAttribute('source_id');
            $sourceType = (string) $invoice->getAttribute('source_type');
            $sourceIds[$sourceId] = $sourceId;
            $sourceTypes[$sourceType] = $sourceType;
        }

        $linesBySource = [];

        $lines = TaxDocumentLine::query()
            ->where('is_withholding', false)
            ->whereIn('taxable_type', array_values($sourceTypes))
            ->whereIn('taxable_id', array_values($sourceIds))
            ->get(['branch_id', 'taxable_type', 'taxable_id', 'tax_rule_id']);

        foreach ($lines as $line) {
            $key = $this->invoiceSourceKey($line->branch_id, (string) $line->taxable_type, (int) $line->taxable_id);
            $linesBySource[$key][] = (int) $line->tax_rule_id;
        }

        $ownRuleIds = [];

        foreach ($invoices as $id => $invoice) {
            $key = $this->invoiceSourceKey(
                $invoice->getAttribute('branch_id'),
                (string) $invoice->getAttribute('source_type'),
                (int) $invoice->getAttribute('source_id'),
            );
            $ownRuleIds[$id] = array_values(array_unique($linesBySource[$key] ?? []));
        }

        $billIds = [];

        foreach ($invoices as $id => $invoice) {
            if ($ownRuleIds[$id] === [] && $invoice->getAttribute('source_type') === SupplierBill::class) {
                $billIds[(int) $invoice->getAttribute('source_id')] = (int) $invoice->getAttribute('source_id');
            }
        }

        if ($billIds !== []) {
            $fallbackByBill = [];

            $items = SupplierBillItem::query()
                ->whereIn('supplier_bill_id', array_values($billIds))
                ->whereNotNull('tax_rule_id')
                ->get(['supplier_bill_id', 'tax_rule_id']);

            foreach ($items as $item) {
                $fallbackByBill[(int) $item->supplier_bill_id][] = (int) $item->tax_rule_id;
            }

            foreach ($invoices as $id => $invoice) {
                if ($ownRuleIds[$id] === [] && $invoice->getAttribute('source_type') === SupplierBill::class) {
                    $ownRuleIds[$id] = array_values(array_unique($fallbackByBill[(int) $invoice->getAttribute('source_id')] ?? []));
                }
            }
        }

        return $ownRuleIds;
    }

    /**
     * Aturan non-withholding milik satu faktur/nota retur (cabang sama). Nota retur tanpa rincian
     * sendiri mewarisi rincian dari faktur asal.
     *
     * @param  array<int, list<int>>  $ownRuleIds
     * @return Collection<int, int>
     */
    private function resolvedInvoiceRuleIds(Model $invoice, array $ownRuleIds): Collection
    {
        $ownIds = collect($ownRuleIds[(int) $invoice->getKey()] ?? []);

        if ($ownIds->isNotEmpty() || $invoice->getAttribute('document_kind') !== TaxInvoice::KIND_NOTA_RETUR) {
            return $ownIds;
        }

        $replaced = $invoice->getAttribute('replacedTaxInvoice');

        return $replaced instanceof TaxInvoice
            ? collect($ownRuleIds[(int) $replaced->getKey()] ?? [])
            : collect();
    }

    private function invoiceSourceKey(mixed $branchId, string $type, int $sourceId): string
    {
        return ($branchId === null ? 'null' : (string) (int) $branchId) . '|' . $type . '|' . $sourceId;
    }

    private function isWithholdingType(CoretaxExportBatch $batch): bool
    {
        return in_array($batch->export_type, [
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV,
        ], true);
    }
}
