<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithCustomerPortal;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Riwayat pembayaran (penerimaan piutang) pelanggan portal (T5B-PR2, #1293).
 *
 * Hanya penerimaan berstatus final (`confirmed`/`reconciled`) yang tampil; draf dan dokumen batal
 * adalah dokumen internal. Semua kueri dikunci ke `(company_id, customer_id)` akun portal.
 */
class CustomerPortalReceiptController extends Controller
{
    use InteractsWithCustomerPortal;

    public function index(Request $request): JsonResponse
    {
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);
        $status = $request->query('status');
        $search = $request->query('search');

        $receipts = ArReceipt::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('status', self::VISIBLE_RECEIPT_STATUSES)
            ->when(
                is_string($status) && in_array($status, self::VISIBLE_RECEIPT_STATUSES, true),
                fn (Builder $query) => $query->where('status', $status),
            )
            ->when(
                is_string($search) && trim($search) !== '',
                fn (Builder $query) => $query->where('receipt_number', 'like', '%' . trim($search) . '%'),
            )
            ->orderByDesc('receipt_date')
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        return response()->json([
            ...$receipts->toArray(),
            'data' => $receipts->getCollection()
                ->map(fn (ArReceipt $receipt): array => $this->serializeReceipt($receipt))
                ->values()
                ->all(),
        ]);
    }

    public function show(Request $request, string $receiptUlid): JsonResponse
    {
        $receipt = $this->resolvePortalReceipt($request, $receiptUlid);
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);

        // Alokasi hanya boleh memperlihatkan faktur milik pelanggan/perusahaan portal yang sama.
        $receipt->load([
            'allocations.customerInvoice' => fn (BelongsTo $query) => $query
                ->where('company_id', $companyId)
                ->where('customer_id', $customerId)
                ->select(['id', 'ulid', 'invoice_number', 'company_id', 'customer_id']),
        ]);

        return response()->json([
            'data' => [
                ...$this->serializeReceipt($receipt),
                'notes' => $receipt->notes,
                'allocations' => $receipt->allocations
                    ->map(fn (ArReceiptAllocation $allocation): array => $this->serializeAllocation($allocation))
                    ->values()
                    ->all(),
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeReceipt(ArReceipt $receipt): array
    {
        return [
            'id' => $receipt->id,
            'ulid' => $receipt->ulid,
            'receipt_number' => $receipt->receipt_number,
            'receipt_date' => $receipt->receipt_date->toDateString(),
            'payment_method' => $receipt->payment_method,
            'currency' => $receipt->currency,
            'exchange_rate' => $this->money($receipt->exchange_rate),
            'total_amount' => $this->money($receipt->total_amount),
            'total_allocated' => $this->money($receipt->total_allocated),
            'total_unallocated' => $this->money($receipt->total_unallocated),
            'reference' => $receipt->reference,
            'status' => $receipt->status,
            'confirmed_at' => $receipt->confirmed_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAllocation(ArReceiptAllocation $allocation): array
    {
        return [
            'id' => $allocation->id,
            'customer_invoice_id' => $allocation->customer_invoice_id,
            'customer_invoice_ulid' => $allocation->customerInvoice?->ulid,
            'customer_invoice_number' => $allocation->customerInvoice?->invoice_number,
            'allocated_amount' => $this->money($allocation->allocated_amount),
            'discount_given' => $this->money($allocation->discount_given),
            'withholding_amount' => $this->money($allocation->withholding_amount),
            'notes' => $allocation->notes,
        ];
    }
}
