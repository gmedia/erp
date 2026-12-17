<?php

namespace App\Actions\SalesOrders;

use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\PostDatedCheck;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Eksposur kredit pelanggan (blueprint §3.3 #1):
 *
 *   eksposur = SUM(customer_invoices.amount_due, status terbuka, amount_due > 0)
 *            + SUM(GREATEST(sales_orders.grand_total - billed_amount, 0), status konfirmasi s.d. tertagih sebagian)
 *            + SUM(post_dated_checks.base_amount, arah receivable, status received/deposited)
 *
 * Giro mundur AR yang belum cair menggantikan piutang terbuka (faktur sudah berkurang saat
 * giro diterima), sehingga tetap membebani batas kredit sampai cair; saat ditolak, giro keluar
 * dari eksposur dan sisa faktur yang dipulihkan dihitung sekali saja.
 * Aritmetika memakai bcmath (skala 2). `credit_limit = 0` berarti tanpa batas kredit.
 * `credit_hold = true` memblokir konfirmasi kecuali override disetujui.
 */
class CheckCustomerCreditLimitAction
{
    private const SCALE = 2;

    /**
     * Status faktur yang masih terbuka. `draft`, `cancelled`, dan `void` tidak membentuk piutang.
     *
     * @var list<string>
     */
    private const OPEN_INVOICE_STATUSES = [
        'sent',
        'partially_paid',
        'overdue',
    ];

    /**
     * @return array{
     *     exposure: string,
     *     projected_exposure: string,
     *     credit_limit: string,
     *     credit_hold: bool,
     *     exceeded: bool,
     *     blocked: bool
     * }
     */
    public function execute(
        Customer $customer,
        float|int|string $orderAmount = '0',
        ?int $excludeOrderId = null,
        bool $lock = false,
    ): array {
        $exposure = $this->totalExposure($customer, $excludeOrderId, $lock);
        // `credit_limit` bisa null bila model belum di-refresh; normalisasi agar bcmath tidak melempar ValueError.
        $creditLimit = bcadd((string) ($customer->credit_limit ?? '0'), '0', self::SCALE);
        $projected = bcadd($exposure, (string) $orderAmount, self::SCALE);
        $hasLimit = bccomp($creditLimit, '0', self::SCALE) > 0;
        $exceeded = $hasLimit && bccomp($projected, $creditLimit, self::SCALE) > 0;

        return [
            'exposure' => $exposure,
            'projected_exposure' => $projected,
            'credit_limit' => $creditLimit,
            'credit_hold' => (bool) $customer->credit_hold,
            'exceeded' => $exceeded,
            'blocked' => (bool) $customer->credit_hold || $exceeded,
        ];
    }

    /**
     * Menolak (422) bila pelanggan ditahan atau total eksposur melampaui batas kredit.
     *
     * @throws ValidationException
     */
    public function assertWithinLimit(
        Customer $customer,
        float|int|string $orderAmount,
        bool $overrideApproved = false,
        ?int $excludeOrderId = null,
        bool $lock = false,
    ): void {
        if ($overrideApproved) {
            return;
        }

        if ((bool) $customer->credit_hold) {
            throw ValidationException::withMessages([
                'customer_id' => [__('sales_orders.customer_on_credit_hold')],
            ]);
        }

        $result = $this->execute($customer, $orderAmount, $excludeOrderId, $lock);

        if ($result['exceeded']) {
            throw ValidationException::withMessages([
                'customer_id' => [__('sales_orders.credit_limit_exceeded')],
            ]);
        }
    }

    private function totalExposure(Customer $customer, ?int $excludeOrderId, bool $lock): string
    {
        return bcadd(
            bcadd(
                $this->openInvoicesExposure($customer, $lock),
                $this->openOrdersExposure($customer, $excludeOrderId, $lock),
                self::SCALE,
            ),
            $this->unclearedGiroExposure($customer, $lock),
            self::SCALE,
        );
    }

    /**
     * SUM(base_amount) giro mundur AR yang belum cair (received/deposited).
     */
    private function unclearedGiroExposure(Customer $customer, bool $lock): string
    {
        $query = PostDatedCheck::query()
            ->where('company_id', $customer->company_id)
            ->where('customer_id', $customer->id)
            ->where('direction', PostDatedCheck::DIRECTION_RECEIVABLE)
            ->whereIn('status', [PostDatedCheck::STATUS_RECEIVED, PostDatedCheck::STATUS_DEPOSITED]);

        if ($lock) {
            $query->sharedLock();
        }

        // SUM pada himpunan kosong bernilai NULL; (string) NULL = '' dan bcadd('', '0') = '0.00'.
        return bcadd((string) $query->sum('base_amount'), '0', self::SCALE);
    }

    /**
     * SUM(amount_due) faktur terbuka. Memakai agregasi DB dengan skala 2 agar tidak ada pembulatan float.
     * `$lock = true` memakai shared lock (current read InnoDB) agar tidak membaca snapshot REPEATABLE READ yang basi.
     */
    private function openInvoicesExposure(Customer $customer, bool $lock): string
    {
        $query = CustomerInvoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', self::OPEN_INVOICE_STATUSES)
            ->where('amount_due', '>', 0);

        if ($lock) {
            $query->sharedLock();
        }

        // SUM pada himpunan kosong bernilai NULL; (string) NULL = '' dan bcadd('', '0') = '0.00'.
        return bcadd((string) $query->sum('amount_due'), '0', self::SCALE);
    }

    /**
     * SUM(GREATEST(grand_total - billed_amount, 0)) untuk SO yang sudah dikonfirmasi dan belum tertagih penuh.
     */
    private function openOrdersExposure(Customer $customer, ?int $excludeOrderId, bool $lock): string
    {
        $query = SalesOrder::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', SalesOrder::OPEN_EXPOSURE_STATUSES);

        if ($excludeOrderId !== null) {
            $query->whereKeyNot($excludeOrderId);
        }

        if ($lock) {
            $query->sharedLock();
        }

        // SUM pada himpunan kosong bernilai NULL; (string) NULL = '' dan bcadd('', '0') = '0.00'.
        return bcadd((string) $query->sum(DB::raw('GREATEST(grand_total - billed_amount, 0)')), '0', self::SCALE);
    }
}
