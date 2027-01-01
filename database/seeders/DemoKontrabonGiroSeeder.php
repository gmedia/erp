<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\FiscalYear;
use App\Models\Kontrabon;
use App\Models\KontrabonItem;
use App\Models\PostDatedCheck;
use App\Models\PostDatedCheckAllocation;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\User;
use App\Services\Finance\Kontrabon\KontrabonService;
use App\Services\Finance\PostDatedCheck\PostDatedCheckService;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo Kontrabon (tukar faktur) dan Giro Mundur (post-dated check) T7B1-PR5 (#1591).
 *
 * Seluruh dokumen sumber dan jurnal GL dibentuk lewat action/service domain, sehingga
 * subledger AR/AP, GL 11200/21100, akun giro non-kas 11150/21170, dan arus kas tetap
 * konsisten. Idempoten: dokumen dicari lewat nomor deterministik atau relasi alokasi,
 * sehingga seed ulang tidak menggandakan baris maupun jurnal.
 */
class DemoKontrabonGiroSeeder extends Seeder
{
    public function run(): void
    {
        $adminId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->value('id');
        $branch = Branch::query()->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)->first()
            ?? Branch::query()->first();
        $fiscalYear = DemoCalendar::currentFiscalYear();
        $coaVersionId = DemoCalendar::currentCoaVersionId();

        if ($adminId === null || $branch === null || $fiscalYear === null || $coaVersionId === null) {
            return;
        }

        $customers = $this->selectDemoCustomers();
        $suppliers = Supplier::query()
            ->where('status', 'active')
            ->orderBy('id')
            ->take(2)
            ->get();

        if ($customers->isEmpty() || $suppliers->isEmpty()) {
            return;
        }

        $customerA = $customers->first();
        $customerB = $customers->get(1) ?? $customerA;
        $supplierA = $suppliers->first();
        $supplierB = $suppliers->get(1) ?? $supplierA;
        $revenueAccount = $this->accountByType($coaVersionId, 'revenue');
        $expenseAccount = $this->accountByType($coaVersionId, 'expense');

        if ($revenueAccount === null || $expenseAccount === null) {
            return;
        }

        $bankAccount = app(ResolveControlAccountAction::class)->execute(
            '11110',
            Carbon::today()->toDateString(),
        );
        $companyId = (int) $branch->company_id;
        $year = Carbon::today()->year;

        DB::transaction(function () use (
            $adminId,
            $branch,
            $fiscalYear,
            $customerA,
            $customerB,
            $supplierA,
            $supplierB,
            $revenueAccount,
            $expenseAccount,
            $bankAccount,
            $companyId,
            $year,
        ): void {
            $invoiceDraft = $this->ensureInvoice(
                "INV-{$year}-1001",
                $customerA,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '12500000.00',
                -25,
                10,
                'Penjualan distribusi kebutuhan konsumen wilayah Jabodetabek',
            );
            $invoiceAcknowledged = $this->ensureInvoice(
                "INV-{$year}-1002",
                $customerB,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '8750000.00',
                -20,
                10,
                'Penjualan distribusi kebutuhan konsumen wilayah Bandung',
            );
            $invoiceCompleted = $this->ensureInvoice(
                "INV-{$year}-1003",
                $customerA,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '14000000.00',
                -30,
                10,
                'Penjualan distribusi kebutuhan konsumen wilayah Surabaya',
            );
            $invoiceCancelled = $this->ensureInvoice(
                "INV-{$year}-1004",
                $customerB,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '7500000.00',
                -28,
                8,
                'Penjualan distribusi kebutuhan konsumen wilayah Semarang',
            );
            $invoiceReceived = $this->ensureInvoice(
                "INV-{$year}-2001",
                $customerB,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '18500000.00',
                -18,
                12,
                'Penjualan distribusi kebutuhan konsumen wilayah Jakarta',
            );
            $invoiceDeposited = $this->ensureInvoice(
                "INV-{$year}-2002",
                $customerA,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '22000000.00',
                -22,
                8,
                'Penjualan distribusi kebutuhan konsumen wilayah Tangerang',
            );
            $invoiceBounced = $this->ensureInvoice(
                "INV-{$year}-2004",
                $customerA,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '2250000.00',
                -45,
                -10,
                'Penjualan distribusi kebutuhan konsumen wilayah Bogor',
            );
            $billSubmitted = $this->ensureBill(
                "BILL-{$year}-1001",
                $supplierA,
                $branch,
                $fiscalYear,
                $adminId,
                $expenseAccount,
                '12000000.00',
                -45,
                12,
                'Pembelian persediaan barang konsumen dari pemasok',
            );
            $billReceived = $this->ensureBill(
                "BILL-{$year}-2001",
                $supplierA,
                $branch,
                $fiscalYear,
                $adminId,
                $expenseAccount,
                '15000000.00',
                -42,
                12,
                'Pembelian persediaan distribusi dari pemasok utama',
            );
            $billCleared = $this->ensureBill(
                "BILL-{$year}-2002",
                $supplierB,
                $branch,
                $fiscalYear,
                $adminId,
                $expenseAccount,
                '11000000.00',
                -25,
                10,
                'Pembelian persediaan distribusi dari pemasok pendukung',
            );

            $today = Carbon::today();
            $date = static fn (int $offset): string => $today->copy()->addDays($offset)->toDateString();

            $kontrabonService = app(KontrabonService::class);
            $this->seedKontrabons(
                $kontrabonService,
                $adminId,
                $branch,
                $companyId,
                $year,
                $invoiceDraft,
                $invoiceAcknowledged,
                $invoiceCompleted,
                $invoiceCancelled,
                $billSubmitted,
                $bankAccount,
                $fiscalYear,
                $date,
            );

            $giroService = app(PostDatedCheckService::class);
            $this->seedGiros(
                $giroService,
                $adminId,
                $branch,
                $companyId,
                $invoiceReceived,
                $invoiceDeposited,
                $invoiceCancelled,
                $invoiceBounced,
                $billReceived,
                $billCleared,
                $bankAccount,
                $date,
            );
        });
    }

    private function seedKontrabons(
        KontrabonService $service,
        int $adminId,
        Branch $branch,
        int $companyId,
        int $year,
        CustomerInvoice $invoiceDraft,
        CustomerInvoice $invoiceAcknowledged,
        CustomerInvoice $invoiceCompleted,
        CustomerInvoice $invoiceCancelled,
        SupplierBill $billSubmitted,
        Account $bankAccount,
        FiscalYear $fiscalYear,
        callable $date,
    ): void {
        if ($this->findKontrabonByInvoice($invoiceDraft) === null) {
            $kontrabon = $service->create([
                'type' => Kontrabon::TYPE_RECEIVABLE,
                'customer_id' => $invoiceDraft->customer_id,
                'items' => [['customer_invoice_id' => $invoiceDraft->id]],
                'agreed_due_date' => $date(15),
                'notes' => 'Tukar faktur pengiriman distribusi Q4 Jabodetabek',
            ], $companyId, (int) $branch->id, $adminId);
            $this->assignKontrabonNumber($kontrabon, "KB-AR-{$year}-0001");
            $this->stampCreatedAt($kontrabon, $date(-3));
        }

        if ($this->findKontrabonByBill($billSubmitted) === null) {
            $kontrabon = $service->create([
                'type' => Kontrabon::TYPE_PAYABLE,
                'supplier_id' => $billSubmitted->supplier_id,
                'items' => [['supplier_bill_id' => $billSubmitted->id]],
                'agreed_due_date' => $date(14),
                'notes' => 'Tukar faktur pembelian persediaan pemasok periode Desember',
            ], $companyId, (int) $branch->id, $adminId);
            $kontrabon = $service->update($kontrabon, [
                'status' => Kontrabon::STATUS_SUBMITTED,
            ]);
            $this->assignKontrabonNumber($kontrabon, "KB-AP-{$year}-0001");
            $this->stampCreatedAt($kontrabon, $date(-4));
        }

        if ($this->findKontrabonByInvoice($invoiceAcknowledged) === null) {
            $kontrabon = $service->create([
                'type' => Kontrabon::TYPE_RECEIVABLE,
                'customer_id' => $invoiceAcknowledged->customer_id,
                'items' => [['customer_invoice_id' => $invoiceAcknowledged->id]],
                'agreed_due_date' => $date(5),
                'notes' => 'Tukar faktur pengiriman distribusi wilayah Bandung',
            ], $companyId, (int) $branch->id, $adminId);
            $kontrabon = $service->acknowledge($kontrabon, [
                'receipt_date' => $date(-6),
                'agreed_due_date' => $date(5),
                'recipient_name' => 'Budi Santoso',
                'reference_number' => "BAST-KB-{$year}-002",
                'notes' => 'Kesepakatan jatuh tempo bersama pelanggan',
            ], $adminId);
            $this->assignKontrabonNumber($kontrabon, "KB-AR-{$year}-0002");
            $this->stampCreatedAt($kontrabon, $date(-8));
        }

        if ($this->findKontrabonByInvoice($invoiceCompleted) === null) {
            $kontrabon = $service->create([
                'type' => Kontrabon::TYPE_RECEIVABLE,
                'customer_id' => $invoiceCompleted->customer_id,
                'items' => [['customer_invoice_id' => $invoiceCompleted->id]],
                'agreed_due_date' => $date(5),
                'notes' => 'Tukar faktur pengiriman distribusi wilayah Surabaya',
            ], $companyId, (int) $branch->id, $adminId);
            $kontrabon = $service->acknowledge($kontrabon, [
                'receipt_date' => $date(-10),
                'agreed_due_date' => $date(5),
                'recipient_name' => 'Siti Rahmawati',
                'reference_number' => "BAST-KB-{$year}-003",
                'notes' => 'Kesepakatan jatuh tempo bersama pelanggan',
            ], $adminId);
            $this->assignKontrabonNumber($kontrabon, "KB-AR-{$year}-0003");
            $this->stampCreatedAt($kontrabon, $date(-14));
            $this->settleInvoiceWithReceipt(
                $invoiceCompleted,
                $branch,
                $fiscalYear,
                $adminId,
                $bankAccount,
                "RCV-{$year}-1001",
                $date(-2),
            );
        }

        if ($this->findKontrabonByInvoice($invoiceCancelled) === null) {
            $kontrabon = $service->create([
                'type' => Kontrabon::TYPE_RECEIVABLE,
                'customer_id' => $invoiceCancelled->customer_id,
                'items' => [['customer_invoice_id' => $invoiceCancelled->id]],
                'agreed_due_date' => $date(7),
                'notes' => 'Tukar faktur pengiriman distribusi wilayah Semarang',
            ], $companyId, (int) $branch->id, $adminId);
            $kontrabon = $service->acknowledge($kontrabon, [
                'receipt_date' => $date(-9),
                'agreed_due_date' => $date(7),
                'recipient_name' => 'Andi Wijaya',
                'reference_number' => "BAST-KB-{$year}-004",
                'notes' => 'Kesepakatan jatuh tempo bersama pelanggan',
            ], $adminId);
            $kontrabon = $service->cancel($kontrabon, $adminId);
            $this->assignKontrabonNumber($kontrabon, "KB-AR-{$year}-0004");
            $this->stampCreatedAt($kontrabon, $date(-11));
        }
    }

    private function seedGiros(
        PostDatedCheckService $service,
        int $adminId,
        Branch $branch,
        int $companyId,
        CustomerInvoice $invoiceReceived,
        CustomerInvoice $invoiceDeposited,
        CustomerInvoice $invoiceCleared,
        CustomerInvoice $invoiceBounced,
        SupplierBill $billReceived,
        SupplierBill $billCleared,
        Account $bankAccount,
        callable $date,
    ): void {
        if ($this->findPostDatedCheckByInvoice($invoiceReceived) === null) {
            $amount = $this->money($invoiceReceived->amount_due);
            $this->createGiro(
                $service,
                PostDatedCheck::DIRECTION_RECEIVABLE,
                (int) $invoiceReceived->customer_id,
                ['customer_invoice_id' => $invoiceReceived->id],
                'BG-8841205',
                'Bank Mandiri',
                $date(-12),
                $date(5),
                $amount,
                'Pelunasan faktur distribusi wilayah Jakarta dengan giro mundur',
                $companyId,
                (int) $branch->id,
                $adminId,
            );
        }

        if ($this->findPostDatedCheckByInvoice($invoiceDeposited) === null) {
            $amount = $this->money($invoiceDeposited->amount_due);
            $giro = $this->createGiro(
                $service,
                PostDatedCheck::DIRECTION_RECEIVABLE,
                (int) $invoiceDeposited->customer_id,
                ['customer_invoice_id' => $invoiceDeposited->id],
                'BG-8841206',
                'Bank BCA',
                $date(-15),
                $date(20),
                $amount,
                'Pelunasan faktur distribusi wilayah Tangerang dengan giro mundur',
                $companyId,
                (int) $branch->id,
                $adminId,
            );
            $depositDate = $date(-3);
            $service->deposit($giro, [
                'deposited_at' => $depositDate,
                'bank_account_id' => app(ResolveControlAccountAction::class)->execute('11110', $depositDate)->id,
            ]);
        }

        if ($this->findPostDatedCheckByInvoice($invoiceCleared) === null) {
            $amount = $this->money($invoiceCleared->amount_due);
            $giro = $this->createGiro(
                $service,
                PostDatedCheck::DIRECTION_RECEIVABLE,
                (int) $invoiceCleared->customer_id,
                ['customer_invoice_id' => $invoiceCleared->id],
                'BG-8841207',
                'Bank Mandiri',
                $date(-25),
                $date(-4),
                $amount,
                'Pelunasan faktur distribusi wilayah Semarang dengan giro mundur',
                $companyId,
                (int) $branch->id,
                $adminId,
            );
            $depositDate = $date(-3);
            $clearedDate = $date(-2);
            $resolver = app(ResolveControlAccountAction::class);
            $giro = $service->deposit($giro, [
                'deposited_at' => $depositDate,
                'bank_account_id' => $resolver->execute('11110', $depositDate)->id,
            ]);
            $service->clear($giro, [
                'cleared_date' => $clearedDate,
                'bank_account_id' => $resolver->execute('11110', $clearedDate)->id,
            ]);
        }

        if ($this->findPostDatedCheckByInvoice($invoiceBounced) === null) {
            $amount = $this->money($invoiceBounced->amount_due);
            $giro = $this->createGiro(
                $service,
                PostDatedCheck::DIRECTION_RECEIVABLE,
                (int) $invoiceBounced->customer_id,
                ['customer_invoice_id' => $invoiceBounced->id],
                'BG-8841208',
                'Bank BCA',
                $date(-35),
                $date(-8),
                $amount,
                'Pelunasan faktur distribusi wilayah Bogor dengan giro mundur',
                $companyId,
                (int) $branch->id,
                $adminId,
            );
            $service->bounce($giro, [
                'bounced_date' => $date(-6),
                'bounce_reason' => 'Dana tidak cukup',
            ]);
        }

        if ($this->findPostDatedCheckByBill($billReceived) === null) {
            $amount = $this->money($billReceived->amount_due);
            $this->createGiro(
                $service,
                PostDatedCheck::DIRECTION_PAYABLE,
                (int) $billReceived->supplier_id,
                ['supplier_bill_id' => $billReceived->id],
                'BG-8841301',
                'Bank Mandiri',
                $date(-10),
                $date(6),
                $amount,
                'Pembayaran tagihan pemasok utama dengan giro mundur',
                $companyId,
                (int) $branch->id,
                $adminId,
            );
        }

        if ($this->findPostDatedCheckByBill($billCleared) === null) {
            $amount = $this->money($billCleared->amount_due);
            $giro = $this->createGiro(
                $service,
                PostDatedCheck::DIRECTION_PAYABLE,
                (int) $billCleared->supplier_id,
                ['supplier_bill_id' => $billCleared->id],
                'BG-8841302',
                'Bank BCA',
                $date(-20),
                $date(-3),
                $amount,
                'Pembayaran tagihan pemasok pendukung dengan giro mundur',
                $companyId,
                (int) $branch->id,
                $adminId,
            );
            $clearedDate = $date(-1);
            $service->clear($giro, [
                'cleared_date' => $clearedDate,
                'bank_account_id' => app(ResolveControlAccountAction::class)->execute('11110', $clearedDate)->id,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $documentAllocation
     */
    private function createGiro(
        PostDatedCheckService $service,
        string $direction,
        int $partyId,
        array $documentAllocation,
        string $checkNumber,
        string $issuerBankName,
        string $issueDate,
        string $maturityDate,
        string $amount,
        string $notes,
        int $companyId,
        int $branchId,
        int $adminId,
    ): PostDatedCheck {
        $partyKey = $direction === PostDatedCheck::DIRECTION_RECEIVABLE
            ? 'customer_id'
            : 'supplier_id';

        return $service->create([
            'direction' => $direction,
            $partyKey => $partyId,
            'check_number' => $checkNumber,
            'issuer_bank_name' => $issuerBankName,
            'issue_date' => $issueDate,
            'maturity_date' => $maturityDate,
            'currency_code' => 'IDR',
            'exchange_rate' => '1.000000',
            'amount' => $amount,
            'notes' => $notes,
            'allocations' => [[
                ...$documentAllocation,
                'allocated_amount' => $amount,
            ]],
        ], $companyId, $branchId, $adminId);
    }

    private function settleInvoiceWithReceipt(
        CustomerInvoice $invoice,
        Branch $branch,
        FiscalYear $fiscalYear,
        int $adminId,
        Account $bankAccount,
        string $receiptNumber,
        string $receiptDate,
    ): void {
        if (ArReceipt::query()->where('receipt_number', $receiptNumber)->exists()) {
            return;
        }

        $receiptFiscalYear = $this->fiscalYearFor($receiptDate, $fiscalYear);
        $receiptBankAccount = app(ResolveControlAccountAction::class)->execute('11110', $receiptDate);
        $amount = $this->money($invoice->amount_due);
        $receipt = ArReceipt::query()->create([
            'receipt_number' => $receiptNumber,
            'customer_id' => $invoice->customer_id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $receiptFiscalYear->id,
            'receipt_date' => $receiptDate,
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $receiptBankAccount->id,
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'base_amount' => $amount,
            'total_amount' => $amount,
            'total_allocated' => $amount,
            'total_unallocated' => '0.00',
            'reference' => 'TRF-' . $receiptNumber,
            'status' => 'confirmed',
            'notes' => 'Pelunasan faktur distribusi melalui transfer bank',
            'created_by' => $adminId,
            'confirmed_by' => $adminId,
            'confirmed_at' => Carbon::parse($receiptDate)->addHour(14),
        ]);

        ArReceiptAllocation::query()->create([
            'ar_receipt_id' => $receipt->id,
            'customer_invoice_id' => $invoice->id,
            'allocated_amount' => $amount,
            'discount_given' => '0.00',
            'notes' => 'Alokasi pelunasan faktur distribusi',
        ]);

        $invoice->forceFill([
            'amount_received' => $amount,
            'amount_due' => '0.00',
        ])->save();
        $invoice->updatePaymentStatus();

        app(PostArReceiptJournalAction::class)->execute($receipt->refresh());
    }

    /**
     * Pilih pelanggan demo untuk skenario Kontrabon/Giro. Pelanggan dengan piutang
     * terbuka terbanyak didahulukan (mengikuti preferensi laporan customer statement),
     * sehingga faktur Kontrabon/Giro baru tidak memindahkan pelanggan default ke pihak
     * yang tidak memiliki status partially_paid/overdue di halaman pertama laporan.
     *
     * @return Collection<int, Customer>
     */
    private function selectDemoCustomers(): Collection
    {
        return Customer::query()
            ->where('status', 'active')
            ->select('customers.*')
            ->selectSub(
                CustomerInvoice::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('customer_invoices.customer_id', 'customers.id')
                    ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
                    ->where('amount_due', '>', 0),
                'open_invoice_count',
            )
            ->orderByDesc('open_invoice_count')
            ->orderBy('customers.id')
            ->take(2)
            ->get();
    }

    private function ensureInvoice(
        string $number,
        Customer $customer,
        Branch $branch,
        FiscalYear $fiscalYear,
        int $adminId,
        Account $revenueAccount,
        string $amount,
        int $invoiceDateOffset,
        int $dueDateOffset,
        string $notes,
    ): CustomerInvoice {
        $existing = CustomerInvoice::query()->where('invoice_number', $number)->first();

        if ($existing !== null) {
            if ($existing->journal_entry_id === null) {
                app(PostCustomerInvoiceJournalAction::class)->execute($existing->refresh());
            }

            return $existing->refresh();
        }

        $today = Carbon::today();
        $invoiceDate = $today->copy()->addDays($invoiceDateOffset);
        $dueDate = $today->copy()->addDays($dueDateOffset);

        if ($dueDate->lt($invoiceDate)) {
            $dueDate = $invoiceDate->copy()->addDays(30);
        }

        $invoiceDateString = $invoiceDate->toDateString();
        $invoiceFiscalYear = $this->fiscalYearFor($invoiceDateString, $fiscalYear);
        $invoiceRevenueAccount = $this->accountByTypeForDate($invoiceDateString, 'revenue') ?? $revenueAccount;
        $money = $this->money($amount);

        $invoice = CustomerInvoice::query()->create([
            'invoice_number' => $number,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $invoiceFiscalYear->id,
            'invoice_date' => $invoiceDateString,
            'due_date' => $dueDate->toDateString(),
            'payment_terms' => 'Net 30',
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'subtotal' => $money,
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => $money,
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'amount_due' => $money,
            'status' => 'sent',
            'notes' => $notes,
            'created_by' => $adminId,
            'sent_by' => $adminId,
            'sent_at' => $invoiceDate->copy()->addHour(9),
        ]);

        CustomerInvoiceItem::query()->create([
            'customer_invoice_id' => $invoice->id,
            'product_id' => null,
            'account_id' => $invoiceRevenueAccount->id,
            'description' => 'Penjualan distribusi barang konsumen',
            'quantity' => 1,
            'unit_id' => null,
            'unit_price' => $money,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => $money,
            'notes' => 'Item faktur penjualan distribusi',
        ]);

        app(PostCustomerInvoiceJournalAction::class)->execute($invoice->refresh());

        return $invoice->refresh();
    }

    private function ensureBill(
        string $number,
        Supplier $supplier,
        Branch $branch,
        FiscalYear $fiscalYear,
        int $adminId,
        Account $expenseAccount,
        string $amount,
        int $billDateOffset,
        int $dueDateOffset,
        string $notes,
    ): SupplierBill {
        $existing = SupplierBill::query()->where('bill_number', $number)->first();

        if ($existing !== null) {
            if ($existing->journal_entry_id === null) {
                app(PostSupplierBillJournalAction::class)->execute($existing->refresh());
            }

            return $existing->refresh();
        }

        $today = Carbon::today();
        $billDate = $today->copy()->addDays($billDateOffset);
        $dueDate = $today->copy()->addDays($dueDateOffset);

        if ($dueDate->lt($billDate)) {
            $dueDate = $billDate->copy()->addDays(30);
        }

        $billDateString = $billDate->toDateString();
        $billFiscalYear = $this->fiscalYearFor($billDateString, $fiscalYear);
        $billExpenseAccount = $this->accountByTypeForDate($billDateString, 'expense') ?? $expenseAccount;
        $money = $this->money($amount);

        $bill = SupplierBill::query()->create([
            'bill_number' => $number,
            'supplier_id' => $supplier->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $billFiscalYear->id,
            'supplier_invoice_number' => 'SINV-' . $number,
            'supplier_invoice_date' => $billDateString,
            'bill_date' => $billDateString,
            'due_date' => $dueDate->toDateString(),
            'payment_terms' => 'Net 30',
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'subtotal' => $money,
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => $money,
            'amount_paid' => '0.00',
            'amount_due' => $money,
            'status' => 'confirmed',
            'notes' => $notes,
            'created_by' => $adminId,
            'confirmed_by' => $adminId,
            'confirmed_at' => $billDate->copy()->addHours(2),
        ]);

        SupplierBillItem::query()->create([
            'supplier_bill_id' => $bill->id,
            'product_id' => null,
            'account_id' => $billExpenseAccount->id,
            'description' => 'Pembelian persediaan barang konsumen',
            'quantity' => 1,
            'unit_price' => $money,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => $money,
            'notes' => 'Item tagihan pembelian persediaan',
        ]);

        app(PostSupplierBillJournalAction::class)->execute($bill->refresh());

        return $bill->refresh();
    }

    private function findKontrabonByInvoice(CustomerInvoice $invoice): ?Kontrabon
    {
        $id = KontrabonItem::query()
            ->where('customer_invoice_id', $invoice->id)
            ->value('kontrabon_id');

        return $id === null ? null : Kontrabon::query()->find($id);
    }

    private function findKontrabonByBill(SupplierBill $bill): ?Kontrabon
    {
        $id = KontrabonItem::query()
            ->where('supplier_bill_id', $bill->id)
            ->value('kontrabon_id');

        return $id === null ? null : Kontrabon::query()->find($id);
    }

    private function findPostDatedCheckByInvoice(CustomerInvoice $invoice): ?PostDatedCheck
    {
        $id = PostDatedCheckAllocation::query()
            ->where('customer_invoice_id', $invoice->id)
            ->value('post_dated_check_id');

        return $id === null ? null : PostDatedCheck::query()->find($id);
    }

    private function findPostDatedCheckByBill(SupplierBill $bill): ?PostDatedCheck
    {
        $id = PostDatedCheckAllocation::query()
            ->where('supplier_bill_id', $bill->id)
            ->value('post_dated_check_id');

        return $id === null ? null : PostDatedCheck::query()->find($id);
    }

    private function assignKontrabonNumber(Kontrabon $kontrabon, string $number): void
    {
        $taken = Kontrabon::query()
            ->where('kontrabon_number', $number)
            ->whereKeyNot($kontrabon->id)
            ->exists();

        if (! $taken) {
            $kontrabon->forceFill(['kontrabon_number' => $number])->save();
        }
    }

    private function stampCreatedAt(Model $model, string $date): void
    {
        $moment = Carbon::parse($date)->setTime(9, 0);
        $model->timestamps = false;
        $model->forceFill([
            'created_at' => $moment,
            'updated_at' => $moment,
        ])->saveQuietly();
        $model->timestamps = true;
    }

    private function fiscalYearFor(string $date, FiscalYear $fallback): FiscalYear
    {
        return FiscalYear::query()
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->first() ?? $fallback;
    }

    private function accountByTypeForDate(string $date, string $type): ?Account
    {
        $coaVersionId = app(ResolveControlAccountAction::class)->resolveVersion($date)->id;

        return $this->accountByType($coaVersionId, $type);
    }

    private function accountByType(int $coaVersionId, string $type): ?Account
    {
        return Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('type', $type)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->orderBy('code')
            ->first();
    }

    private function money(mixed $value): string
    {
        return bcadd((string) $value, '0', 2);
    }
}
