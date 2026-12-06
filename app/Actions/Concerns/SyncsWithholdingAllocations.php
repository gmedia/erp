<?php

namespace App\Actions\Concerns;

use App\Models\WithholdingTaxSlip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Aturan kredit potong PPh pada alokasi pelunasan ArReceipt/ApPayment (T1A-PR5).
 *
 * Dipakai bersama SyncArReceiptAllocationsAction dan SyncApPaymentAllocationsAction agar
 * validasi slip, kapasitas slip, dan sinkron status tidak terduplikasi. Kuota kas/diskon tetap
 * ditangani masing-masing action.
 */
trait SyncsWithholdingAllocations
{
    /**
     * Normalisasi nilai kredit potong: default 0, string 2 desimal (tanpa float).
     *
     * @param  array<string, mixed>  $allocation
     */
    protected function normalizeWithholdingAmount(array $allocation): string
    {
        $raw = $allocation['withholding_amount'] ?? '0';

        return number_format((float) $raw, 2, '.', '');
    }

    /**
     * Slip nullable int; string kosong dianggap null.
     *
     * @param  array<string, mixed>  $allocation
     */
    protected function normalizeWithholdingSlipId(array $allocation): ?int
    {
        $slipId = $allocation['withholding_tax_slip_id'] ?? null;

        return $slipId === null || $slipId === '' ? null : (int) $slipId;
    }

    /**
     * Validasi setiap baris yang membawa kredit potong terhadap slip.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     */
    protected function assertWithholdingRows(
        array $allocations,
        int $parentBranchId,
        string $direction,
        string $targetKey,
        string $targetColumn,
    ): void {
        foreach ($allocations as $row) {
            $amount = (float) ($row['withholding_amount'] ?? 0);
            $slipId = $this->normalizeWithholdingSlipId($row);

            if ($slipId === null) {
                if ($amount > 0) {
                    $this->rejectWithholding(__('withholding_tax.slip_required'));
                }

                continue;
            }

            if ($amount <= 0) {
                $this->rejectWithholding(__('withholding_tax.amount_required'));
            }

            $slip = WithholdingTaxSlip::query()->whereKey($slipId)->first();

            // Slip cabang lain dan slip yang tidak ada memakai pesan sama (zero oracle lintas cabang).
            if ($slip === null || (int) $slip->branch_id !== $parentBranchId) {
                $this->rejectWithholding(__('withholding_tax.slip_invalid'));
            }

            if ($slip->direction !== $direction) {
                $this->rejectWithholding(__('withholding_tax.slip_direction_mismatch'));
            }

            if (! in_array($slip->status, [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED], true)) {
                $this->rejectWithholding(__('withholding_tax.slip_not_issued'));
            }

            $linkedTargetId = $slip->{$targetColumn};
            if ($linkedTargetId !== null && (int) $linkedTargetId !== (int) ($row[$targetKey] ?? 0)) {
                $this->rejectWithholding(__('withholding_tax.slip_target_mismatch'));
            }
        }
    }

    /**
     * Total kredit potong per slip (baris ini + posted lain) tidak boleh melebihi nilai slip.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $postedOtherAllocations  Alokasi posted lain (tanpa parent ini).
     */
    protected function assertSlipCapacity(array $rows, Builder $postedOtherAllocations): void
    {
        $requested = [];

        foreach ($rows as $row) {
            $slipId = $this->normalizeWithholdingSlipId($row);

            if ($slipId === null) {
                continue;
            }

            $requested[$slipId] = bcadd($requested[$slipId] ?? '0', $this->normalizeWithholdingAmount($row), 2);
        }

        foreach ($requested as $slipId => $amount) {
            $slip = WithholdingTaxSlip::query()->whereKey($slipId)->first();

            if ($slip === null) {
                continue;
            }

            $used = (string) (clone $postedOtherAllocations)
                ->where('withholding_tax_slip_id', $slipId)
                ->sum('withholding_amount');

            $max = bcsub((string) $slip->withholding_amount, $used, 2);

            if (bccomp($amount, $max, 2) > 0) {
                $this->rejectWithholding(__('withholding_tax.slip_exceeds_amount', ['max' => $max]));
            }
        }
    }

    /**
     * Sinkron status slip terhadap alokasi posted: allocated bila masih terpakai, issued bila tidak.
     *
     * @param  array<int, int>  $slipIds
     */
    protected function syncSlipStatuses(array $slipIds, ?int $parentId, string $parentColumn, Builder $postedAllocations): void
    {
        foreach (array_unique(array_filter($slipIds)) as $slipId) {
            $slip = WithholdingTaxSlip::query()->whereKey((int) $slipId)->lockForUpdate()->first();

            if ($slip === null || ! in_array($slip->status, [WithholdingTaxSlip::STATUS_ISSUED, WithholdingTaxSlip::STATUS_ALLOCATED], true)) {
                continue;
            }

            $stillUsed = (clone $postedAllocations)->where('withholding_tax_slip_id', (int) $slipId)->exists();

            $slip->forceFill([
                $parentColumn => $stillUsed ? $parentId : null,
                'status' => $stillUsed ? WithholdingTaxSlip::STATUS_ALLOCATED : WithholdingTaxSlip::STATUS_ISSUED,
            ])->save();
        }
    }

    private function rejectWithholding(string $message): never
    {
        throw ValidationException::withMessages([
            'allocations' => [$message],
        ]);
    }
}
