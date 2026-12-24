<?php

namespace App\Actions\CustomerInvoices;

use App\Actions\Projects\ReleaseProjectMilestonesFromInvoiceAction;
use App\Actions\SalesOrders\SyncSalesOrderBillingFromInvoiceAction;
use App\Models\CustomerInvoice;
use Illuminate\Validation\ValidationException;

/**
 * Menghapus faktur draf dan mengembalikan kuantitas atau terminnya ke pesanan penjualan (#2010) atau proyek (#2032).
 *
 * Status dibaca ulang setelah faktur terkunci, supaya faktur yang baru saja dikirim tidak ikut terhapus.
 */
class DeleteDraftCustomerInvoiceAction
{
    public function __construct(
        private readonly SyncSalesOrderBillingFromInvoiceAction $syncBilling,
        private readonly ReleaseProjectMilestonesFromInvoiceAction $releaseMilestones,
    ) {}

    /**
     * @throws ValidationException 422 bila faktur bukan draf lagi
     */
    public function execute(CustomerInvoice $customerInvoice): void
    {
        $this->releaseMilestones->execute($customerInvoice, fn () => $this->syncBilling->execute($customerInvoice, function () use ($customerInvoice): void {
            $locked = CustomerInvoice::query()->whereKey($customerInvoice->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages([
                    'status' => [__('Only draft documents can be deleted. Cancel the document instead.')],
                ]);
            }

            // Relasi morph tanpa foreign key: baris pajak tidak ikut terhapus sendiri.
            $locked->taxDocumentLines()->delete();
            $locked->delete();
        }));
    }
}
