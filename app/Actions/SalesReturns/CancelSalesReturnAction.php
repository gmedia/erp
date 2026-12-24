<?php

namespace App\Actions\SalesReturns;

use App\Actions\AccountingPosting\PostSalesReturnCogsJournalAction;
use App\Actions\SalesOrders\RefreshSalesOrderBilledStatusAction;
use App\Exceptions\ApiErrorException;
use App\Models\CreditNote;
use App\Models\SalesReturn;
use App\Models\TaxInvoice;
use App\Services\StockPostingService;
use Illuminate\Support\Carbon;

/**
 * Batal retur penjualan (T1B-PR8). Status-gated: hanya `draft` atau `confirmed`.
 *
 *   - draft    : cukup ubah status menjadi `cancelled`.
 *   - confirmed: balikkan stok (`sales_return_reversal`), balikkan jurnal HPP, batalkan CreditNote, dan hitung ulang
 *     status tagih SO karena barangnya bisa ditagih lagi (#2058).
 *
 * Ditolak 422 bila CreditNote sudah diaplikasikan (`applied`) atau Faktur Pajak / Nota Retur terkait
 * sudah diekspor atau dilaporkan. Pembatalan tidak menghapus baris retur.
 */
class CancelSalesReturnAction
{
    /** Status faktur pajak yang sudah keluar ke pihak eksternal dan tidak boleh dibatalkan dari sini. */
    private const LOCKED_TAX_STATUSES = [
        TaxInvoice::STATUS_EXPORTED,
        TaxInvoice::STATUS_REPORTED,
    ];

    public function __construct(
        private readonly StockPostingService $stockPosting,
        private readonly PostSalesReturnCogsJournalAction $cogsJournal,
        private readonly RefreshSalesOrderBilledStatusAction $refreshBilledStatus,
    ) {}

    /**
     * Izin status-gated (pemisahan tugas, sama dengan DeliveryOrder): batal `draft` butuh `canEdit`,
     * batal `confirmed` WAJIB `canConfirm`. Status lain -> 422 `sales_return.not_cancellable`.
     */
    public function execute(SalesReturn $salesReturn, ?int $cancelledBy, bool $canEdit = true, bool $canConfirm = true): SalesReturn
    {
        return $this->refreshBilledStatus->execute($salesReturn->sales_order_id, function () use ($salesReturn, $cancelledBy, $canEdit, $canConfirm): SalesReturn {
            /** @var SalesReturn $locked */
            $locked = SalesReturn::query()->whereKey($salesReturn->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [SalesReturn::STATUS_DRAFT, SalesReturn::STATUS_CONFIRMED], true)) {
                throw ApiErrorException::translated(422, 'sales_return.not_cancellable', 'sales_returns.not_cancellable');
            }

            $permitted = $locked->status === SalesReturn::STATUS_CONFIRMED ? $canConfirm : $canEdit;

            if (! $permitted) {
                throw ApiErrorException::translated(403, 'sales_return.cancel_forbidden', 'sales_returns.cancel_forbidden');
            }

            if ($locked->status === SalesReturn::STATUS_CONFIRMED) {
                $this->assertNoLockedDownstream($locked);
                $this->reverseConfirmed($locked);
            }

            $locked->forceFill([
                'status' => SalesReturn::STATUS_CANCELLED,
                'cancelled_by' => $cancelledBy,
                'cancelled_at' => Carbon::now(),
            ])->save();

            return $locked->refresh();
        });
    }

    /**
     * Tolak bila CreditNote sudah diaplikasikan atau faktur pajak terkait sudah diekspor/dilaporkan.
     */
    private function assertNoLockedDownstream(SalesReturn $salesReturn): void
    {
        if ($salesReturn->credit_note_id !== null) {
            $creditNote = CreditNote::query()->whereKey($salesReturn->credit_note_id)->lockForUpdate()->first();

            if ($creditNote !== null && $creditNote->status === 'applied') {
                throw ApiErrorException::translated(422, 'sales_return.credit_note_applied', 'sales_returns.credit_note_applied');
            }
        }

        if ($salesReturn->tax_invoice_id !== null) {
            $taxInvoice = TaxInvoice::query()->whereKey($salesReturn->tax_invoice_id)->lockForUpdate()->first();

            if ($taxInvoice !== null && in_array($taxInvoice->status, self::LOCKED_TAX_STATUSES, true)) {
                throw ApiErrorException::translated(422, 'sales_return.tax_invoice_locked', 'sales_returns.tax_invoice_locked');
            }
        }
    }

    private function reverseConfirmed(SalesReturn $salesReturn): void
    {
        $this->stockPosting->reverseSalesReturn($salesReturn);

        $this->cogsJournal->reverse($salesReturn);

        if ($salesReturn->credit_note_id !== null) {
            CreditNote::query()
                ->whereKey($salesReturn->credit_note_id)
                ->update(['status' => 'void']);
        }

        // Nota Retur yang belum diekspor ke Coretax ikut dibatalkan agar tidak ada NR yatim yang masih bisa diekspor.
        if ($salesReturn->tax_invoice_id !== null) {
            TaxInvoice::query()
                ->whereKey($salesReturn->tax_invoice_id)
                ->whereIn('status', [TaxInvoice::STATUS_DRAFT, TaxInvoice::STATUS_READY_TO_EXPORT])
                ->update(['status' => TaxInvoice::STATUS_CANCELLED]);
        }
    }
}
