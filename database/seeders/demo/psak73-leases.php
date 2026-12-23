<?php

use App\Actions\Leases\PostLeaseCommencementAction;
use App\Actions\Leases\PostLeasePeriodicAccrualAction;
use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Models\User;
use App\Services\Leases\LeasePresentValueCalculator;
use Database\Seeders\DemoMasterData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo akuntansi sewa PSAK 116 / IFRS 16 (T9A-PR9, #1696).
 *
 * Menyiapkan akun GL sewa non-kas, buku TAX ekstensi aktif, tiga kontrak
 * representatif (aktif dengan jadwal terposting, draft, dan sewa nilai rendah
 * yang dikecualikan), serta jurnal commencement dan akrual multi-buku.
 * Idempoten dan tidak melakukan apa pun pada lingkungan production.
 */
return new class extends Seeder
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
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->first()
            ?? Branch::query()->where('company_id', $company->id)->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $fiscalYear = $this->resolveFiscalYear();

        if ($fiscalYear === null) {
            return;
        }

        $coaVersion = CoaVersion::query()
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();

        if ($coaVersion === null) {
            return;
        }

        $adminId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $adminId = $adminId === null ? null : (int) $adminId;

        DB::transaction(function () use ($company, $branch, $fiscalYear, $coaVersion, $adminId): void {
            $this->ensureBooks((int) $company->id, $adminId);

            $accounts = $this->ensureLeaseAccounts((int) $coaVersion->id);

            if ($accounts === null) {
                return;
            }

            $this->seedActiveWarehouseLease($company, $branch, $fiscalYear, $accounts, $adminId);
            $this->seedDraftFleetLease($company, $branch, $fiscalYear, $accounts, $adminId);
            $this->seedExemptPrinterLease($company, $branch, $fiscalYear, $accounts, $adminId);
        });
    }

    private function resolveFiscalYear(): ?FiscalYear
    {
        $today = Carbon::today()->toDateString();

        $covering = FiscalYear::query()
            ->where('status', 'open')
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderByDesc('start_date')
            ->first();

        if ($covering !== null) {
            return $covering;
        }

        return FiscalYear::query()
            ->where('name', '2026')
            ->where('status', 'open')
            ->first()
            ?? FiscalYear::query()->where('status', 'open')->orderByDesc('start_date')->first();
    }

    private function ensureBooks(int $companyId, ?int $adminId): void
    {
        AccountingBook::ensureStatutory($companyId);

        $taxBook = AccountingBook::query()->firstOrNew([
            'company_id' => $companyId,
            'code' => AccountingBook::CODE_TAX,
        ]);

        $taxBook->fill([
            'name' => 'Tax Ledger (Fiscal)',
            'standard' => 'TAX_ID',
            'ledger_mode' => AccountingBook::MODE_EXTENSION,
            'base_book_code' => AccountingBook::CODE_STATUTORY,
            'is_active' => true,
            'description' => 'Buku pajak fiskal untuk perbandingan sewa PSAK 116.',
        ]);

        if ($taxBook->created_by === null && $adminId !== null) {
            $taxBook->created_by = $adminId;
        }

        $taxBook->save();
    }

    /**
     * @return array<string, int>|null
     */
    private function ensureLeaseAccounts(int $coaVersionId): ?array
    {
        $nonCurrentAssets = $this->accountByCode($coaVersionId, '12000');
        $currentLiabilities = $this->accountByCode($coaVersionId, '21000');
        $expenses = $this->accountByCode($coaVersionId, '50000');
        $liabilities = $this->accountByCode($coaVersionId, '20000');

        if ($nonCurrentAssets === null || $currentLiabilities === null || $expenses === null) {
            return null;
        }

        $nonCurrentLiabilities = $liabilities === null
            ? null
            : Account::query()->firstOrCreate(
                ['coa_version_id' => $coaVersionId, 'code' => '22000'],
                [
                    'parent_id' => $liabilities->id,
                    'name' => 'Non-Current Liabilities',
                    'type' => 'liability',
                    'sub_type' => 'non_current_liability',
                    'normal_balance' => 'credit',
                    'level' => 2,
                    'is_active' => true,
                    'is_cash_flow' => false,
                ],
            );

        $liabilityParent = $nonCurrentLiabilities ?? $currentLiabilities;

        $definitions = [
            'rou' => [$nonCurrentAssets, [
                'code' => '12500',
                'name' => 'Right-of-Use Asset',
                'type' => 'asset',
                'sub_type' => 'non_current_asset',
                'normal_balance' => 'debit',
                'level' => 3,
                'is_cash_flow' => false,
            ]],
            'accum_depr' => [$nonCurrentAssets, [
                'code' => '12510',
                'name' => 'Accumulated Depreciation - ROU Asset',
                'type' => 'asset',
                'sub_type' => 'non_current_asset',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]],
            'liability' => [$liabilityParent, [
                'code' => '22500',
                'name' => 'Lease Liability',
                'type' => 'liability',
                'sub_type' => 'non_current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]],
            'rent_clearing' => [$currentLiabilities, [
                'code' => '21450',
                'name' => 'Lease Payment Clearing / Accrued Rent',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]],
            'restoration' => [$currentLiabilities, [
                'code' => '21460',
                'name' => 'Lease Restoration Provision',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ]],
            'interest' => [$expenses, [
                'code' => '52300',
                'name' => 'Lease Interest Expense',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 2,
                'is_cash_flow' => false,
            ]],
            'depreciation' => [$expenses, [
                'code' => '52310',
                'name' => 'Right-of-Use Depreciation Expense',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 2,
                'is_cash_flow' => false,
            ]],
            'fiscal_rent' => [$expenses, [
                'code' => '52320',
                'name' => 'Lease Rent Expense',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 2,
                'is_cash_flow' => false,
            ]],
        ];

        $accounts = [];

        foreach ($definitions as $key => [$parent, $attributes]) {
            $code = (string) $attributes['code'];
            unset($attributes['code']);

            $account = Account::query()->firstOrCreate(
                ['coa_version_id' => $coaVersionId, 'code' => $code],
                [
                    ...$attributes,
                    'coa_version_id' => $coaVersionId,
                    'parent_id' => $parent->id,
                    'is_active' => true,
                ],
            );

            $accounts[$key] = (int) $account->id;
        }

        return $accounts;
    }

    private function accountByCode(int $coaVersionId, string $code): ?Account
    {
        return Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $code)
            ->first();
    }

    /**
     * @param  array<string, int>  $accounts
     */
    private function seedActiveWarehouseLease(
        Company $company,
        Branch $branch,
        FiscalYear $fiscalYear,
        array $accounts,
        ?int $adminId,
    ): void {
        $contract = $this->ensureContract($company, $branch, $accounts, [
            'contract_number' => 'LS-2026-0001',
            'asset_description' => 'Warehouse Logistics Cikarang',
            'commencement_date' => $fiscalYear->start_date->copy()->addMonths(9)->toDateString(),
            'term_months' => 36,
            'payment_timing' => LeaseContract::TIMING_ARREARS,
            'monthly_payment_amount' => '85000000.00',
            'annual_ibr_percent' => '8.5000',
            'initial_direct_cost' => '25000000.00',
            'restoration_provision' => '15000000.00',
            'residual_guarantee' => '0.00',
            'is_short_term_exempt' => false,
            'is_low_value_exempt' => false,
            'tax_book_treatment' => LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
            'notes' => 'Sewa gudang logistik Cikarang dengan opsi perpanjangan dua tahun.',
        ], $adminId);

        if ($contract->status === LeaseContract::STATUS_DRAFT) {
            if ($this->isPeriodOpenForPosting($contract->commencement_date->toDateString(), (int) $company->id, (int) $branch->id)) {
                $contract = app(PostLeaseCommencementAction::class)->execute($contract);
                $this->normalizeTaxJournalNumbers($contract);
            }
        }

        if ($contract->status !== LeaseContract::STATUS_ACTIVE) {
            return;
        }

        $alreadyPosted = LeaseSchedule::query()
            ->where('lease_contract_id', $contract->id)
            ->where('status', LeaseSchedule::STATUS_POSTED)
            ->exists();

        if ($alreadyPosted) {
            return;
        }

        $firstSchedule = LeaseSchedule::query()
            ->where('lease_contract_id', $contract->id)
            ->where('period_number', 1)
            ->where('status', LeaseSchedule::STATUS_SCHEDULED)
            ->first();

        if ($firstSchedule === null) {
            return;
        }

        if (! $this->isPeriodOpenForPosting($firstSchedule->due_date->toDateString(), (int) $company->id, (int) $branch->id)) {
            return;
        }

        app(PostLeasePeriodicAccrualAction::class)->execute($firstSchedule);
        $this->normalizeTaxJournalNumbers($contract);
    }

    /**
     * Selaraskan nomor jurnal buku TAX dengan format JV demo agar lolos invarian
     * penomoran jurnal demo, tanpa mengubah pasangan jurnal STATUTORY-nya.
     */
    private function normalizeTaxJournalNumbers(LeaseContract $contract): void
    {
        $taxJournals = JournalEntry::query()
            ->where('source_type', LeaseContract::class)
            ->where('source_id', $contract->id)
            ->where('book_code', AccountingBook::CODE_TAX)
            ->where('entry_number', 'like', 'TAX-JV-%')
            ->orderBy('id')
            ->get();

        foreach ($taxJournals as $journal) {
            $prefix = 'JV-' . $journal->entry_date->format('Y') . '-';
            $lastNumber = JournalEntry::query()
                ->where('entry_number', 'like', $prefix . '%')
                ->orderByDesc('entry_number')
                ->value('entry_number');
            $nextSequence = $lastNumber === null
                ? 1
                : ((int) substr((string) $lastNumber, -5)) + 1;

            $journal->forceFill([
                'entry_number' => $prefix . str_pad((string) $nextSequence, 5, '0', STR_PAD_LEFT),
            ])->saveQuietly();
        }
    }

    /**
     * @param  array<string, int>  $accounts
     */
    private function seedDraftFleetLease(
        Company $company,
        Branch $branch,
        FiscalYear $fiscalYear,
        array $accounts,
        ?int $adminId,
    ): void {
        $this->ensureContract($company, $branch, $accounts, [
            'contract_number' => 'LS-2026-0002',
            'asset_description' => 'Fleet Cold-Chain Truck',
            'commencement_date' => $fiscalYear->start_date->copy()->addMonths(2)->toDateString(),
            'term_months' => 24,
            'payment_timing' => LeaseContract::TIMING_ADVANCE,
            'monthly_payment_amount' => '42500000.00',
            'annual_ibr_percent' => '9.2500',
            'initial_direct_cost' => '0.00',
            'restoration_provision' => '0.00',
            'residual_guarantee' => '5000000.00',
            'is_short_term_exempt' => false,
            'is_low_value_exempt' => false,
            'tax_book_treatment' => LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
            'notes' => 'Sewa armada truk berpendingin untuk distribusi produk segar.',
        ], $adminId);
    }

    /**
     * @param  array<string, int>  $accounts
     */
    private function seedExemptPrinterLease(
        Company $company,
        Branch $branch,
        FiscalYear $fiscalYear,
        array $accounts,
        ?int $adminId,
    ): void {
        $this->ensureContract($company, $branch, $accounts, [
            'contract_number' => 'LS-2026-0003',
            'asset_description' => 'Office Printer Low-Value Exempt',
            'commencement_date' => $fiscalYear->start_date->copy()->addMonths(3)->toDateString(),
            'term_months' => 36,
            'payment_timing' => LeaseContract::TIMING_ADVANCE,
            'monthly_payment_amount' => '2750000.00',
            'annual_ibr_percent' => '7.5000',
            'initial_direct_cost' => '0.00',
            'restoration_provision' => '0.00',
            'residual_guarantee' => '0.00',
            'is_short_term_exempt' => false,
            'is_low_value_exempt' => true,
            'tax_book_treatment' => LeaseContract::TAX_TREATMENT_SAME_AS_STATUTORY,
            'notes' => 'Sewa printer kantor bernilai rendah yang dikecualikan dari kapitalisasi.',
        ], $adminId);
    }

    /**
     * @param  array<string, int>  $accounts
     * @param  array<string, mixed>  $attributes
     */
    private function ensureContract(
        Company $company,
        Branch $branch,
        array $accounts,
        array $attributes,
        ?int $adminId,
    ): LeaseContract {
        $existing = LeaseContract::query()
            ->where('company_id', $company->id)
            ->where('contract_number', $attributes['contract_number'])
            ->first();

        if ($existing !== null && $existing->status !== LeaseContract::STATUS_DRAFT) {
            return $existing;
        }

        $payload = [
            ...$attributes,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'currency_code' => 'IDR',
            'exchange_rate' => '1.000000',
            'initial_direct_cost' => $attributes['initial_direct_cost'] ?? '0.00',
            'restoration_provision' => $attributes['restoration_provision'] ?? '0.00',
            'residual_guarantee' => $attributes['residual_guarantee'] ?? '0.00',
            'rou_account_id' => $accounts['rou'],
            'accum_depr_account_id' => $accounts['accum_depr'],
            'liability_account_id' => $accounts['liability'],
            'interest_expense_account_id' => $accounts['interest'],
            'depreciation_expense_account_id' => $accounts['depreciation'],
            'rent_clearing_account_id' => $accounts['rent_clearing'],
            'restoration_provision_account_id' => $accounts['restoration'],
            'fiscal_rent_expense_account_id' => $accounts['fiscal_rent'],
            'status' => LeaseContract::STATUS_DRAFT,
            'version' => 1,
            'created_by' => $adminId,
        ];

        $payload['end_date'] = Carbon::parse($payload['commencement_date'])
            ->addMonthsNoOverflow((int) $payload['term_months'])
            ->subDay()
            ->toDateString();

        $calculation = app(LeasePresentValueCalculator::class)->calculate([
            'term_months' => $payload['term_months'],
            'payment_timing' => $payload['payment_timing'],
            'monthly_payment_amount' => $payload['monthly_payment_amount'],
            'annual_ibr_percent' => $payload['annual_ibr_percent'],
            'initial_direct_cost' => $payload['initial_direct_cost'],
            'restoration_provision' => $payload['restoration_provision'],
            'residual_guarantee' => $payload['residual_guarantee'],
            'exchange_rate' => $payload['exchange_rate'],
            'commencement_date' => $payload['commencement_date'],
            'is_short_term_exempt' => (bool) ($payload['is_short_term_exempt'] ?? false),
            'is_low_value_exempt' => (bool) ($payload['is_low_value_exempt'] ?? false),
        ]);

        $payload['initial_liability_amount'] = $calculation['initial_liability_amount'];
        $payload['initial_rou_amount'] = $calculation['initial_rou_amount'];
        $payload['initial_liability_functional'] = $calculation['initial_liability_functional'];
        $payload['initial_rou_functional'] = $calculation['initial_rou_functional'];

        if ($existing === null) {
            return LeaseContract::query()->create($payload);
        }

        $existing->update($payload);

        return $existing->refresh();
    }

    private function isPeriodOpenForPosting(string $date, int $companyId, int $branchId): bool
    {
        $day = Carbon::parse($date)->startOfDay();

        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $day->toDateString())
            ->where('end_date', '>=', $day->toDateString())
            ->first();

        if ($fiscalYear === null || ! $fiscalYear->isOpen()) {
            return false;
        }

        return ! app(AssertPeriodOpenForPostingAction::class)->isLocked(
            (int) $fiscalYear->id,
            $day,
            $companyId,
            $branchId,
        );
    }
};
