<?php

namespace App\Actions\Manufacturing;

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Exceptions\ApiErrorException;
use App\Models\ApprovalRequest;
use App\Models\FiscalYear;
use App\Models\ProductionOrder;
use Illuminate\Validation\ValidationException;

/**
 * Pemeriksaan status bersama untuk aksi perintah produksi (T4B-PR3a, #1084).
 */
class ProductionOrderGuard
{
    public function __construct(private readonly AssertPeriodOpenForPostingAction $assertPeriodOpen) {}

    /**
     * Order boleh diubah/dihapus hanya saat `draft` dan belum diajukan.
     */
    public function assertEditable(ProductionOrder $order): void
    {
        $this->assertDraft($order);

        if ($order->submitted_at !== null) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_submitted_locked', 'manufacturing.production_order_submitted_locked');
        }
    }

    public function assertDraft(ProductionOrder $order): void
    {
        if ($order->status !== ProductionOrder::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_not_draft', 'manufacturing.production_order_not_draft');
        }
    }

    public function hasActiveApproval(ProductionOrder $order): bool
    {
        return ApprovalRequest::query()
            ->where('approvable_type', $order->getMorphClass())
            ->where('approvable_id', $order->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->exists();
    }

    public function assertHasItems(ProductionOrder $order): void
    {
        if (! $order->items()->exists()) {
            throw ApiErrorException::translated(422, 'manufacturing.production_order_no_items', 'manufacturing.production_order_no_items');
        }
    }

    public function assertStatus(ProductionOrder $order, string $status, string $errorKey): void
    {
        if ($order->status !== $status) {
            throw ApiErrorException::translated(422, $errorKey, $errorKey);
        }
    }

    /**
     * Tanggal posting (stok + jurnal) harus berada di tahun fiskal terbuka dan periode yang tidak terkunci.
     * Dicek di awal agar penolakan terjadi sebelum movement/jurnal apa pun ditulis (fail-closed).
     */
    public function assertPostingDateOpen(string $date, ?int $companyId = null, ?int $branchId = null): void
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->first();

        if ($fiscalYear === null) {
            throw ValidationException::withMessages(['entry_date' => __('journal_entry.fiscal_year_missing')]);
        }

        if (! $fiscalYear->isOpen()) {
            throw ValidationException::withMessages(['entry_date' => __('journal_entry.fiscal_year_closed')]);
        }

        $this->assertPeriodOpen->execute($fiscalYear->id, $date, $companyId, $branchId);
    }

    /**
     * Tanggal aksi tidak boleh sebelum $notBefore (mulai/selesai aktual order).
     */
    public function assertNotBefore(string $date, ?string $notBefore, string $errorKey): void
    {
        if ($notBefore !== null && $date < $notBefore) {
            throw ApiErrorException::translated(422, $errorKey, $errorKey);
        }
    }
}
