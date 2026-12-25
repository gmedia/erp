<?php

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\CustomerDownPayments\CustomerDownPaymentAllocationWorkflowAction;
use App\Actions\CustomerDownPayments\CustomerDownPaymentWorkflowAction;
use App\Actions\CustomerDownPayments\SaveCustomerDownPaymentAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\FiscalYear;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use Database\Seeders\DemoMasterData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo uang muka pelanggan (#2098): draf, dikonfirmasi, dipakai sebagian, dipakai penuh,
 * void, dan satu pemakaian yang dibalik lalu dipakai ulang.
 *
 * Seluruh dokumen dan jurnal dibentuk lewat action domain, dengan pelanggan dan faktur sendiri
 * agar tidak mengubah data demo yang dipakai seeder atau skenario lain. Idempoten dan tidak berjalan
 * di production.
 */
return new class extends Seeder
{
    private const CUSTOMER_NAME = 'PT Boga Prima Sentosa';

    private const CUSTOMER_EMAIL = 'keuangan@bogaprima.example';

    private const LEGACY_CUSTOMER_NAME = 'PT Nusantara Karya Logistik';

    private const TAX_GROUP_CODE = 'PPN-STD';

    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first();

        if ($company === null) {
            return;
        }

        $branch = Branch::query()
            ->where('company_id', $company->id)
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->first()
            ?? Branch::query()->where('company_id', $company->id)->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $today = Carbon::today();
        $documentDate = $today->copy()->startOfMonth();

        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $documentDate->toDateString())
            ->where('end_date', '>=', $documentDate->toDateString())
            ->orderByDesc('id')
            ->first();

        if ($fiscalYear === null) {
            return;
        }

        $coaVersionId = CoaVersion::query()
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->value('id');

        if ($coaVersionId === null) {
            return;
        }

        $adminId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        if ($adminId === null) {
            return;
        }

        $adminId = (int) $adminId;
        $categoryId = CustomerCategory::query()->orderBy('id')->value('id');
        $revenueAccount = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('type', 'revenue')
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->orderBy('code')
            ->first();
        $bankAccount = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', '11110')
            ->where('is_active', true)
            ->where('type', 'asset')
            ->where('is_cash_flow', true)
            ->whereDoesntHave('children')
            ->first();

        if ($categoryId === null || $revenueAccount === null || $bankAccount === null) {
            return;
        }

        $taxGroupId = $this->resolveTaxGroupId($documentDate);

        DB::transaction(function () use (
            $company,
            $branch,
            $fiscalYear,
            $adminId,
            $categoryId,
            $revenueAccount,
            $bankAccount,
            $taxGroupId,
            $documentDate,
            $today,
        ): void {
            $customer = $this->ensureCustomer($company, $branch, (int) $categoryId);
            $year = $documentDate->format('Y');
            $applicationDate = $today->toDateString();

            $invoicePartial = $this->ensureInvoice(
                "INV-{$year}-5001",
                $customer,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '750000.00',
                $documentDate,
                'Penjualan jasa pengiriman wilayah Jabodetabek',
            );
            $invoiceFull = $this->ensureInvoice(
                "INV-{$year}-5002",
                $customer,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '1250000.00',
                $documentDate,
                'Penjualan jasa distribusi wilayah Bandung',
            );
            $invoiceReversed = $this->ensureInvoice(
                "INV-{$year}-5003",
                $customer,
                $branch,
                $fiscalYear,
                $adminId,
                $revenueAccount,
                '900000.00',
                $documentDate,
                'Penjualan jasa distribusi wilayah Surabaya',
            );

            $this->ensureDownPayment(
                "TRF-BANK-{$year}-8101",
                $customer,
                $branch,
                $adminId,
                $bankAccount,
                $documentDate,
                '2500000.00',
                null,
                'Uang muka pesanan pengiriman rutin bulanan',
            );

            $confirmed = $this->ensureDownPayment(
                "TRF-BANK-{$year}-8102",
                $customer,
                $branch,
                $adminId,
                $bankAccount,
                $documentDate,
                '6000000.00',
                $taxGroupId,
                'Uang muka proyek distribusi barang konsumen',
            );
            $this->ensureConfirmed($confirmed, $adminId);

            $partiallyApplied = $this->ensureDownPayment(
                "TRF-BANK-{$year}-8103",
                $customer,
                $branch,
                $adminId,
                $bankAccount,
                $documentDate,
                '2500000.00',
                null,
                'Uang muka termin pertama pengiriman wilayah Jabodetabek',
            );
            $partiallyApplied = $this->ensureConfirmed($partiallyApplied, $adminId);
            $this->ensureApplied(
                $partiallyApplied,
                $invoicePartial,
                '750000.00',
                $applicationDate,
                'Pemakaian sebagian untuk faktur pengiriman pertama',
                $adminId,
            );

            $fullyApplied = $this->ensureDownPayment(
                "TRF-BANK-{$year}-8104",
                $customer,
                $branch,
                $adminId,
                $bankAccount,
                $documentDate,
                '1250000.00',
                null,
                'Uang muka pelunasan pengiriman wilayah Bandung',
            );
            $fullyApplied = $this->ensureConfirmed($fullyApplied, $adminId);
            $this->ensureApplied(
                $fullyApplied,
                $invoiceFull,
                $fullyApplied->remainingAmount(),
                $applicationDate,
                'Pemakaian penuh untuk faktur pengiriman Bandung',
                $adminId,
            );

            $voided = $this->ensureDownPayment(
                "TRF-BANK-{$year}-8105",
                $customer,
                $branch,
                $adminId,
                $bankAccount,
                $documentDate,
                '1000000.00',
                $taxGroupId,
                'Uang muka pesanan yang dibatalkan pelanggan',
            );
            $this->ensureVoided($voided, $adminId, 'Pesanan dibatalkan pelanggan sebelum pengiriman');

            $reversed = $this->ensureDownPayment(
                "TRF-BANK-{$year}-8106",
                $customer,
                $branch,
                $adminId,
                $bankAccount,
                $documentDate,
                '900000.00',
                null,
                'Uang muka pengiriman wilayah Surabaya',
            );
            $reversed = $this->ensureConfirmed($reversed, $adminId);
            $this->ensureReversedApplication(
                $reversed,
                $invoiceReversed,
                $applicationDate,
                $adminId,
            );
        });
    }

    private function resolveTaxGroupId(Carbon $date): ?int
    {
        $group = TaxGroup::query()->where('code', self::TAX_GROUP_CODE)->first();

        if ($group === null) {
            return null;
        }

        $hasActiveOutputRule = TaxRule::query()
            ->where('tax_group_id', $group->id)
            ->where('tax_type', 'ppn_output')
            ->where('is_withholding', false)
            ->active()
            ->effectiveOn($date->toDateString())
            ->exists();

        return $hasActiveOutputRule ? (int) $group->id : null;
    }

    private function ensureCustomer(
        Company $company,
        Branch $branch,
        int $categoryId,
    ): Customer {
        $existing = Customer::query()->where('name', self::CUSTOMER_NAME)->first();

        if ($existing !== null) {
            return $existing;
        }

        $legacy = Customer::query()->where('name', self::LEGACY_CUSTOMER_NAME)->first();

        if ($legacy !== null) {
            $legacy->update([
                'name' => self::CUSTOMER_NAME,
                'email' => self::CUSTOMER_EMAIL,
            ]);

            return $legacy->refresh();
        }

        return Customer::query()->firstOrCreate(
            ['name' => self::CUSTOMER_NAME],
            [
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'category_id' => $categoryId,
                'email' => self::CUSTOMER_EMAIL,
                'phone' => '021-55501234',
                'address' => 'Jl. Gatot Subroto No. 88, Jakarta Selatan',
                'status' => 'active',
                'notes' => 'Pelanggan jasa distribusi dan pengiriman barang',
            ],
        );
    }

    private function ensureInvoice(
        string $number,
        Customer $customer,
        Branch $branch,
        FiscalYear $fiscalYear,
        int $adminId,
        Account $revenueAccount,
        string $amount,
        Carbon $invoiceDate,
        string $notes,
    ): CustomerInvoice {
        $existing = CustomerInvoice::query()->where('invoice_number', $number)->first();

        if ($existing !== null) {
            if ($existing->journal_entry_id === null) {
                app(PostCustomerInvoiceJournalAction::class)->execute($existing->refresh());
            }

            return $existing->refresh();
        }

        $dueDate = $invoiceDate->copy()->addDays(30);

        $invoice = CustomerInvoice::query()->create([
            'invoice_number' => $number,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'fiscal_year_id' => $fiscalYear->id,
            'invoice_date' => $invoiceDate->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'payment_terms' => 'Net 30',
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'subtotal' => $amount,
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'grand_total' => $amount,
            'amount_received' => '0.00',
            'credit_note_amount' => '0.00',
            'withholding_tax_amount' => '0.00',
            'down_payment_applied' => '0.00',
            'amount_due' => $amount,
            'status' => 'sent',
            'notes' => $notes,
            'created_by' => $adminId,
            'sent_by' => $adminId,
            'sent_at' => $invoiceDate->copy()->addHour(9),
        ]);

        CustomerInvoiceItem::query()->create([
            'customer_invoice_id' => $invoice->id,
            'product_id' => null,
            'account_id' => $revenueAccount->id,
            'description' => 'Jasa pengiriman dan distribusi barang',
            'quantity' => 1,
            'unit_id' => null,
            'unit_price' => $amount,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => $amount,
            'notes' => 'Item faktur penjualan jasa distribusi',
        ]);

        app(PostCustomerInvoiceJournalAction::class)->execute($invoice->refresh());

        return $invoice->refresh();
    }

    private function ensureDownPayment(
        string $reference,
        Customer $customer,
        Branch $branch,
        int $adminId,
        Account $bankAccount,
        Carbon $dpDate,
        string $amount,
        ?int $taxGroupId,
        string $notes,
    ): CustomerDownPayment {
        $existing = CustomerDownPayment::query()
            ->where('reference', $reference)
            ->where('customer_id', $customer->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return app(SaveCustomerDownPaymentAction::class)->create([
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'dp_date' => $dpDate->toDateString(),
            'payment_method' => 'bank_transfer',
            'bank_account_id' => $bankAccount->id,
            'currency' => 'IDR',
            'amount' => $amount,
            'tax_group_id' => $taxGroupId,
            'reference' => $reference,
            'notes' => $notes,
            'created_by' => $adminId,
        ])->refresh();
    }

    private function ensureConfirmed(CustomerDownPayment $downPayment, int $adminId): CustomerDownPayment
    {
        $fresh = $downPayment->refresh();

        if ($fresh->status === CustomerDownPayment::STATUS_DRAFT) {
            $fresh = app(CustomerDownPaymentWorkflowAction::class)->confirm($fresh, $adminId);
        }

        return $fresh->refresh();
    }

    private function ensureVoided(
        CustomerDownPayment $downPayment,
        int $adminId,
        string $reason,
    ): CustomerDownPayment {
        $fresh = $downPayment->refresh();

        if ($fresh->status === CustomerDownPayment::STATUS_DRAFT) {
            $fresh = app(CustomerDownPaymentWorkflowAction::class)->confirm($fresh, $adminId);
            $fresh->refresh();
        }

        if ($fresh->status === CustomerDownPayment::STATUS_CONFIRMED) {
            $fresh = app(CustomerDownPaymentWorkflowAction::class)->void($fresh, $reason, $adminId);
        }

        return $fresh->refresh();
    }

    private function ensureApplied(
        CustomerDownPayment $downPayment,
        CustomerInvoice $invoice,
        string $amount,
        string $applicationDate,
        string $notes,
        int $adminId,
    ): void {
        $fresh = $downPayment->refresh();
        $hasActiveAllocation = $fresh->allocations()
            ->where('customer_invoice_id', $invoice->id)
            ->where('status', CustomerDownPaymentAllocation::STATUS_ACTIVE)
            ->exists();

        if ($hasActiveAllocation) {
            return;
        }

        if (! in_array($fresh->status, [
            CustomerDownPayment::STATUS_CONFIRMED,
            CustomerDownPayment::STATUS_PARTIALLY_APPLIED,
        ], true)) {
            return;
        }

        app(CustomerDownPaymentAllocationWorkflowAction::class)->apply(
            $fresh,
            $invoice->id,
            $amount,
            $applicationDate,
            $notes,
            $adminId,
        );
    }

    private function ensureReversedApplication(
        CustomerDownPayment $downPayment,
        CustomerInvoice $invoice,
        string $applicationDate,
        int $adminId,
    ): void {
        $workflow = app(CustomerDownPaymentAllocationWorkflowAction::class);
        $fresh = $downPayment->refresh();
        $allocations = $fresh->allocations()
            ->where('customer_invoice_id', $invoice->id)
            ->orderBy('id')
            ->get();
        $reversed = $allocations->firstWhere('status', CustomerDownPaymentAllocation::STATUS_REVERSED);
        $active = $allocations->firstWhere('status', CustomerDownPaymentAllocation::STATUS_ACTIVE);

        if ($reversed !== null && $active !== null) {
            return;
        }

        if ($active !== null) {
            $workflow->reverse($fresh, $active, 'Salah memilih faktur tujuan', $adminId);
            $fresh = $downPayment->refresh();
        } elseif ($reversed === null) {
            $allocation = $workflow->apply(
                $fresh,
                $invoice->id,
                $fresh->remainingAmount(),
                $applicationDate,
                'Pemakaian pertama untuk faktur pelanggan',
                $adminId,
            );
            $workflow->reverse($fresh, $allocation, 'Salah memilih faktur tujuan', $adminId);
            $fresh = $downPayment->refresh();
        }

        $fresh = $downPayment->refresh();

        if (bccomp($fresh->remainingAmount(), '0', 2) > 0) {
            $workflow->apply(
                $fresh,
                $invoice->id,
                $fresh->remainingAmount(),
                $applicationDate,
                'Pemakaian ulang setelah pembalikan',
                $adminId,
            );
        }
    }
};
