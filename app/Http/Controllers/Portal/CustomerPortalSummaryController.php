<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\Concerns\InteractsWithCustomerPortal;
use App\Models\ArReceipt;
use App\Models\CustomerInvoice;
use App\Models\PaymentGatewayConfig;
use App\Models\SalesOrder;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ringkasan akun pelanggan portal (T5B-PR2, #1293).
 *
 * Semua agregat dikunci ke `(company_id, customer_id)` akun portal. Nominal dijumlahkan dengan
 * BCMath dari baris faktur (bukan SQL `SUM` yang mengembalikan tipe DB) dan tidak pernah float.
 */
class CustomerPortalSummaryController extends Controller
{
    use InteractsWithCustomerPortal;

    public function __invoke(Request $request): JsonResponse
    {
        $account = $this->portalAccount($request);
        $customer = $account->customer;
        $companyId = $this->portalCompanyId($request);
        $customerId = $this->portalCustomerId($request);
        $today = now()->startOfDay();

        $openInvoices = CustomerInvoice::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('status', self::OPEN_INVOICE_STATUSES)
            ->get([
                'id', 'status', 'grand_total', 'amount_received', 'credit_note_amount', 'withholding_tax_amount',
                'down_payment_applied', 'amount_due', 'due_date',
            ]);

        $totalOutstanding = '0.00';
        $overdueAmount = '0.00';

        foreach ($openInvoices as $invoice) {
            $balance = $this->outstandingBalance($invoice);
            $totalOutstanding = bcadd($totalOutstanding, $balance, 2);

            if ($invoice->due_date->lt($today)) {
                $overdueAmount = bcadd($overdueAmount, $balance, 2);
            }
        }

        $activeOrders = SalesOrder::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('status', SalesOrder::OPEN_EXPOSURE_STATUSES)
            ->count();

        $recentReceipts = ArReceipt::query()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('status', self::VISIBLE_RECEIPT_STATUSES)
            ->where('receipt_date', '>=', $today->copy()->subDays(90)->toDateString())
            ->count();

        return response()->json([
            'data' => [
                'customer' => [
                    'id' => $customerId,
                    'ulid' => $customer?->ulid,
                    'name' => $customer?->name,
                ],
                'open_invoices_count' => $openInvoices->count(),
                'total_outstanding_amount' => $totalOutstanding,
                'overdue_amount' => $overdueAmount,
                'active_sales_orders_count' => $activeOrders,
                'recent_receipts_count' => $recentReceipts,
                'payment_gateway_available' => $this->paymentGatewayAvailable($companyId),
            ],
        ]);
    }

    /**
     * Aktif = ada `PaymentGatewayConfig` aktif perusahaan yang driver-nya terdaftar di manager.
     */
    private function paymentGatewayAvailable(int $companyId): bool
    {
        $manager = app(PaymentGatewayManager::class);

        return PaymentGatewayConfig::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->pluck('driver')
            ->contains(fn (mixed $driver): bool => is_string($driver) && $manager->has($driver));
    }
}
