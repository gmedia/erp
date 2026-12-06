<?php

namespace App\Services\Tax;

use App\Exceptions\ApiErrorException;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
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
    /**
     * Record eligible untuk batch. Produksi hanya status siap; simulasi juga menerima status
     * yang sudah diekspor agar konsultan dapat mengulang pengujian.
     *
     * @return Collection<int, Model>
     */
    public function resolve(CoretaxExportBatch $batch): Collection
    {
        $records = $this->isWithholdingType($batch)
            ? $this->slips($batch, (bool) $batch->is_simulation)->get()
            : $this->invoicesFor($batch)->get();

        return $records->map(fn (Model $record): Model => $record)->values()->toBase();
    }

    /**
     * Tegakkan gerbang U6. Melempar ApiErrorException (422) bila gagal.
     * Mode simulasi selalu lolos (blueprint §2 #4).
     *
     * @param  Collection<int, Model>  $records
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
            throw ApiErrorException::translated(422, 'coretax_export.no_eligible_records', 'coretax_export.no_eligible_records');
        }

        if ($this->hasUnapprovedRule($batch, $records)) {
            throw ApiErrorException::translated(422, 'coretax_export.tax_rule_u6_required', 'coretax_export.tax_rule_u6_required');
        }
    }

    /**
     * Faktur (VAT output/input/nota retur) sesuai jenis batch.
     *
     * @return Builder<TaxInvoice>
     */
    private function invoicesFor(CoretaxExportBatch $batch): Builder
    {
        $simulation = (bool) $batch->is_simulation;
        $vatKinds = [TaxInvoice::KIND_FAKTUR_PAJAK, TaxInvoice::KIND_FAKTUR_PENGGANTI];

        return match ($batch->export_type) {
            CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML => $this->invoices($batch, TaxInvoice::DIRECTION_OUTPUT, $vatKinds, $simulation),
            CoretaxExportTemplate::TYPE_VAT_INPUT_CSV => $this->invoices($batch, TaxInvoice::DIRECTION_INPUT, $vatKinds, $simulation),
            CoretaxExportTemplate::TYPE_NOTA_RETUR_XML => $this->invoices($batch, null, [TaxInvoice::KIND_NOTA_RETUR], $simulation),
            default => throw new InvalidArgumentException('Jenis ekspor Coretax tidak dikenal.'),
        };
    }

    /**
     * @param  list<string>  $kinds
     * @return Builder<TaxInvoice>
     */
    private function invoices(CoretaxExportBatch $batch, ?string $direction, array $kinds, bool $simulation): Builder
    {
        $statuses = $simulation
            ? [TaxInvoice::STATUS_READY_TO_EXPORT, TaxInvoice::STATUS_EXPORTED]
            : [TaxInvoice::STATUS_READY_TO_EXPORT];

        return TaxInvoice::query()
            ->where('branch_id', $batch->branch_id)
            ->where('tax_period_year', $batch->tax_period_year)
            ->where('tax_period_month', $batch->tax_period_month)
            ->whereIn('document_kind', $kinds)
            ->whereIn('status', $statuses)
            ->when($direction !== null, fn (Builder $query): Builder => $query->where('direction', $direction))
            ->orderBy('tax_date')
            ->orderBy('id');
    }

    /**
     * @return Builder<WithholdingTaxSlip>
     */
    private function slips(CoretaxExportBatch $batch, bool $simulation): Builder
    {
        $statuses = $simulation
            ? [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED, WithholdingTaxSlip::STATUS_EXPORTED]
            : [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED];

        return WithholdingTaxSlip::query()
            ->where('branch_id', $batch->branch_id)
            ->where('tax_period_year', $batch->tax_period_year)
            ->where('tax_period_month', $batch->tax_period_month)
            ->whereIn('status', $statuses)
            ->orderBy('slip_date')
            ->orderBy('id');
    }

    /**
     * True bila ada TaxRule yang belum disetujui U6 pada salah satu record batch.
     *
     * Bukti Potong memakai `tax_rule_id` langsung. Faktur memakai aturan non-withholding dari
     * rincian pajak miliknya (pasangan taxable_type + taxable_id yang tepat, per dokumen).
     *
     * @param  Collection<int, Model>  $records
     */
    private function hasUnapprovedRule(CoretaxExportBatch $batch, Collection $records): bool
    {
        $ruleIds = $this->isWithholdingType($batch)
            ? $records->map(fn (Model $record): int => (int) $record->getAttribute('tax_rule_id'))
            : $this->invoiceRuleIds($records);

        $uniqueIds = $ruleIds->unique()->values();

        if ($uniqueIds->isEmpty()) {
            return false;
        }

        return TaxRule::query()
            ->whereIn('id', $uniqueIds)
            ->whereNull('consultant_approved_at')
            ->exists();
    }

    /**
     * @param  Collection<int, Model>  $invoices
     * @return Collection<int, int>
     */
    private function invoiceRuleIds(Collection $invoices): Collection
    {
        $ruleIds = collect();

        foreach ($invoices as $invoice) {
            $ids = TaxDocumentLine::query()
                ->where('taxable_type', (string) $invoice->getAttribute('source_type'))
                ->where('taxable_id', (int) $invoice->getAttribute('source_id'))
                ->where('is_withholding', false)
                ->pluck('tax_rule_id');

            $ruleIds = $ruleIds->merge($ids->map(fn ($id): int => (int) $id));
        }

        return $ruleIds;
    }

    private function isWithholdingType(CoretaxExportBatch $batch): bool
    {
        return in_array($batch->export_type, [
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
            CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV,
        ], true);
    }
}
