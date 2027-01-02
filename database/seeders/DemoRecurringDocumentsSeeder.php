<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\RecurringDocument;
use App\Models\Supplier;
use App\Models\TaxRule;
use App\Models\User;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;

/**
 * Data demo dokumen berulang AR/AP (#2353): template aktif, dijeda, selesai, dan dibatalkan
 * untuk kedua jenis dokumen. Tidak membuat faktur/tagihan maupun jurnal agar saldo demo
 * yang sudah ada tidak berubah. Idempoten lewat kode unik per perusahaan.
 */
class DemoRecurringDocumentsSeeder extends Seeder
{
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
            ->orderByRaw('CASE WHEN name = ? THEN 0 ELSE 1 END', [DemoMasterData::BRANCH_HEAD_OFFICE])
            ->orderBy('id')
            ->first();

        if ($branch === null) {
            return;
        }

        $coaVersionId = DemoCalendar::currentCoaVersionId();
        $revenueAccount = $this->accountByCode($coaVersionId, '41000', 'revenue')
            ?? $this->fallbackAccount($coaVersionId, 'revenue');
        $expenseAccount = $this->accountByCode($coaVersionId, '52000', 'expense')
            ?? $this->fallbackAccount($coaVersionId, 'expense');

        if ($revenueAccount === null || $expenseAccount === null) {
            return;
        }

        $customers = Customer::query()
            ->where(function ($query) use ($branch): void {
                $query->where('branch_id', $branch->id)->orWhereNull('branch_id');
            })
            ->whereIn('status', ['active', 'inactive'])
            ->orderBy('id')
            ->limit(2)
            ->get();

        $suppliers = Supplier::query()
            ->where(function ($query) use ($branch): void {
                $query->where('branch_id', $branch->id)->orWhereNull('branch_id');
            })
            ->orderBy('id')
            ->limit(2)
            ->get();

        $product = Product::query()
            ->where(function ($query) use ($company): void {
                $query->where('company_id', $company->id)->orWhereNull('company_id');
            })
            ->orderBy('id')
            ->first();

        $salesTaxRule = TaxRule::query()
            ->where(function ($query) use ($company): void {
                $query->where('company_id', $company->id)->orWhereNull('company_id');
            })
            ->where('tax_type', 'ppn_output')
            ->where('is_withholding', false)
            ->where('is_active', true)
            ->whereNotNull('consultant_approved_at')
            ->orderBy('id')
            ->first();

        $purchaseTaxRule = TaxRule::query()
            ->where(function ($query) use ($company): void {
                $query->where('company_id', $company->id)->orWhereNull('company_id');
            })
            ->where('tax_type', 'ppn_input')
            ->where('is_withholding', false)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        $userId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $currentMonth = DemoCalendar::dateInMonth(DemoCalendar::MONTHS - 1, 1);
        $nextMonth = $currentMonth->copy()->addMonthNoOverflow()->day(1);
        $year = $currentMonth->year;

        $definitions = [];

        if ($customers->isNotEmpty()) {
            $definitions[] = [
                'document_type' => RecurringDocument::TYPE_CUSTOMER_INVOICE,
                'code' => "RCI-{$year}-0001",
                'name' => 'Penagihan Layanan Pemeliharaan Bulanan',
                'customer_id' => $customers[0]->id,
                'supplier_id' => null,
                'frequency' => RecurringDocument::FREQUENCY_MONTHLY,
                'interval_count' => 1,
                'start_date' => $currentMonth->toDateString(),
                'next_run_date' => $nextMonth->toDateString(),
                'generation_mode' => RecurringDocument::MODE_DRAFT,
                'status' => RecurringDocument::STATUS_ACTIVE,
                'max_occurrences' => null,
                'run_count' => 0,
                'last_run_at' => null,
                'account_id' => $revenueAccount->id,
                'tax_rule_id' => $salesTaxRule?->id,
                'description' => 'Jasa pemeliharaan perangkat bulanan',
                'unit_price' => '2500000.00',
                'notes' => 'Ditagihkan setiap awal bulan sesuai kontrak pemeliharaan.',
            ];

            if ($customers->count() > 1) {
                $definitions[] = [
                    'document_type' => RecurringDocument::TYPE_CUSTOMER_INVOICE,
                    'code' => "RCI-{$year}-0002",
                    'name' => 'Penagihan Langganan Perangkat Lunak',
                    'customer_id' => $customers[1]->id,
                    'supplier_id' => null,
                    'frequency' => RecurringDocument::FREQUENCY_QUARTERLY,
                    'interval_count' => 1,
                    'start_date' => $currentMonth->toDateString(),
                    'next_run_date' => $nextMonth->toDateString(),
                    'generation_mode' => RecurringDocument::MODE_AUTO_POST,
                    'status' => RecurringDocument::STATUS_PAUSED,
                    'max_occurrences' => 12,
                    'run_count' => 2,
                    'last_run_at' => $currentMonth->copy()->subMonthNoOverflow()->day(5),
                    'account_id' => $revenueAccount->id,
                    'tax_rule_id' => $salesTaxRule?->id,
                    'description' => 'Langganan perangkat lunak akuntansi triwulanan',
                    'unit_price' => '4500000.00',
                    'notes' => 'Dijeda sementara menunggu pembaruan kontrak.',
                ];
            }

            $definitions[] = [
                'document_type' => RecurringDocument::TYPE_CUSTOMER_INVOICE,
                'code' => "RCI-{$year}-0003",
                'name' => 'Penagihan Jasa Konsultasi Proyek Lama',
                'customer_id' => $customers[0]->id,
                'supplier_id' => null,
                'frequency' => RecurringDocument::FREQUENCY_MONTHLY,
                'interval_count' => 1,
                'start_date' => $currentMonth->copy()->subMonthsNoOverflow(6)->toDateString(),
                'next_run_date' => $currentMonth->toDateString(),
                'generation_mode' => RecurringDocument::MODE_DRAFT,
                'status' => RecurringDocument::STATUS_CANCELLED,
                'max_occurrences' => null,
                'run_count' => 3,
                'last_run_at' => $currentMonth->copy()->subMonthsNoOverflow(3)->day(5),
                'account_id' => $revenueAccount->id,
                'tax_rule_id' => $salesTaxRule?->id,
                'description' => 'Jasa konsultasi implementasi sistem',
                'unit_price' => '3500000.00',
                'notes' => 'Dibatalkan karena proyek telah selesai lebih awal.',
            ];
        }

        if ($suppliers->isNotEmpty()) {
            $definitions[] = [
                'document_type' => RecurringDocument::TYPE_SUPPLIER_BILL,
                'code' => "RCB-{$year}-0001",
                'name' => 'Tagihan Sewa Kantor Bulanan',
                'customer_id' => null,
                'supplier_id' => $suppliers[0]->id,
                'frequency' => RecurringDocument::FREQUENCY_MONTHLY,
                'interval_count' => 1,
                'start_date' => $currentMonth->toDateString(),
                'next_run_date' => $nextMonth->toDateString(),
                'generation_mode' => RecurringDocument::MODE_AUTO_POST,
                'status' => RecurringDocument::STATUS_ACTIVE,
                'max_occurrences' => null,
                'run_count' => 0,
                'last_run_at' => null,
                'account_id' => $expenseAccount->id,
                'tax_rule_id' => $purchaseTaxRule?->id,
                'description' => 'Sewa ruang kantor bulanan',
                'unit_price' => '5000000.00',
                'notes' => 'Diterima setiap bulan dari pengelola gedung.',
            ];

            $definitions[] = [
                'document_type' => RecurringDocument::TYPE_SUPPLIER_BILL,
                'code' => "RCB-{$year}-0002",
                'name' => 'Tagihan Jasa Kebersihan Triwulanan',
                'customer_id' => null,
                'supplier_id' => $suppliers[0]->id,
                'frequency' => RecurringDocument::FREQUENCY_QUARTERLY,
                'interval_count' => 1,
                'start_date' => $currentMonth->copy()->subMonthsNoOverflow(9)->toDateString(),
                'next_run_date' => $currentMonth->toDateString(),
                'generation_mode' => RecurringDocument::MODE_DRAFT,
                'status' => RecurringDocument::STATUS_COMPLETED,
                'max_occurrences' => 4,
                'run_count' => 4,
                'last_run_at' => $currentMonth->copy()->subMonthsNoOverflow(1)->day(5),
                'account_id' => $expenseAccount->id,
                'tax_rule_id' => $purchaseTaxRule?->id,
                'description' => 'Jasa kebersihan area kantor',
                'unit_price' => '1800000.00',
                'notes' => 'Kontrak selesai setelah empat kali penagihan.',
            ];
        }

        foreach ($definitions as $definition) {
            $document = RecurringDocument::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'code' => $definition['code'],
                ],
                [
                    'branch_id' => $branch->id,
                    'document_type' => $definition['document_type'],
                    'name' => $definition['name'],
                    'customer_id' => $definition['customer_id'],
                    'supplier_id' => $definition['supplier_id'],
                    'currency' => 'IDR',
                    'exchange_rate' => null,
                    'payment_term_days' => 30,
                    'frequency' => $definition['frequency'],
                    'interval_count' => $definition['interval_count'],
                    'start_date' => $definition['start_date'],
                    'end_date' => null,
                    'next_run_date' => $definition['next_run_date'],
                    'last_run_at' => $definition['last_run_at'],
                    'max_occurrences' => $definition['max_occurrences'],
                    'run_count' => $definition['run_count'],
                    'generation_mode' => $definition['generation_mode'],
                    'status' => $definition['status'],
                    'notes' => $definition['notes'],
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ],
            );

            $document->lines()->where('line_order', '>', 1)->delete();
            $document->lines()->updateOrCreate(
                ['line_order' => 1],
                [
                    'product_id' => $product?->id,
                    'account_id' => $definition['account_id'],
                    'unit_id' => $product?->unit_id,
                    'description' => $definition['description'],
                    'quantity' => '1.00',
                    'unit_price' => $definition['unit_price'],
                    'discount_percent' => '0.00',
                    'tax_rule_id' => $definition['tax_rule_id'],
                    'tax_percent' => '0.00',
                    'notes' => null,
                ],
            );
        }
    }

    private function accountByCode(?int $coaVersionId, string $code, string $type): ?Account
    {
        if ($coaVersionId === null) {
            return null;
        }

        return Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $code)
            ->where('type', $type)
            ->where('is_active', true)
            ->whereDoesntHave('children')
            ->first();
    }

    private function fallbackAccount(?int $coaVersionId, string $type): ?Account
    {
        $query = Account::query()
            ->where('type', $type)
            ->where('is_active', true)
            ->whereDoesntHave('children');

        if ($coaVersionId !== null) {
            $query->where('coa_version_id', $coaVersionId);
        }

        return $query->orderBy('code')->first();
    }
}
