<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Models\LeaseScheduleJournal;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Leases\LeasePresentValueCalculator;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('leases');

// DDL MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

function leaseMigration(string $file): Migration
{
    static $cache = [];
    $path = database_path("migrations/{$file}");

    if (! isset($cache[$path])) {
        /** @var Migration $migration */
        $migration = app('files')->getRequire($path);
        $cache[$path] = $migration;
    }

    return $cache[$path];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function leaseCalculatorInput(array $overrides = []): array
{
    return [
        'term_months' => 36,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ARREARS,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-01-01',
        'is_short_term_exempt' => false,
        'is_low_value_exempt' => false,
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $schedule
 */
function leaseSumSchedule(string $key, array $schedule): string
{
    $total = '0.00';

    foreach ($schedule as $row) {
        $total = bcadd($total, (string) $row[$key], 2);
    }

    return $total;
}

it('menghitung jadwal arrears 36 bulan dengan liabilitas dan ROU NBV nol di akhir', function () {
    $result = (new LeasePresentValueCalculator)->calculate(leaseCalculatorInput([
        'term_months' => 36,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ARREARS,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '5000000.00',
        'restoration_provision' => '2500000.00',
    ]));

    $schedule = $result['schedule'];
    $last = $schedule[array_key_last($schedule)];
    $monthlyRate = bcdiv('8.0000', '1200', 12);

    expect($schedule)->toHaveCount(36)
        ->and($schedule[0]['due_date'])->toBe('2027-02-01')
        ->and($last['due_date'])->toBe('2030-01-01')
        ->and($schedule[0]['opening_liability'])->toBe($result['initial_liability_amount'])
        ->and($schedule[0]['interest_amount'])->toBe(
            BcMath::round(bcmul($result['initial_liability_amount'], $monthlyRate, 12), 2),
        )
        ->and($last['closing_liability'])->toBe('0.00')
        ->and($last['closing_rou_nbv'])->toBe('0.00')
        ->and(leaseSumSchedule('principal_reduction', $schedule))->toBe($result['initial_liability_amount'])
        ->and(leaseSumSchedule('rou_depreciation_amount', $schedule))->toBe($result['initial_rou_amount'])
        ->and($result['initial_rou_amount'])->toBe(
            BcMath::round(
                bcadd(bcadd($result['initial_liability_amount'], '5000000.00', 4), '2500000.00', 4),
                2,
            ),
        );

    for ($index = 1; $index < count($schedule); $index++) {
        expect($schedule[$index]['opening_liability'])->toBe($schedule[$index - 1]['closing_liability']);
    }
});

it('menghitung jadwal advance 24 bulan tanpa jaminan residu dengan bunga terakhir nol', function () {
    $result = (new LeasePresentValueCalculator)->calculate(leaseCalculatorInput([
        'term_months' => 24,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ADVANCE,
        'monthly_payment_amount' => '1250000.00',
        'annual_ibr_percent' => '9.6000',
        'residual_guarantee' => '0.00',
    ]));

    $schedule = $result['schedule'];
    $last = $schedule[array_key_last($schedule)];

    expect($schedule)->toHaveCount(24)
        ->and($schedule[0]['due_date'])->toBe('2027-01-01')
        ->and($last['due_date'])->toBe('2028-12-01')
        ->and(bccomp($schedule[0]['interest_amount'], '0', 2))->toBeGreaterThan(0)
        ->and($last['interest_amount'])->toBe('0.00')
        ->and($last['opening_liability'])->toBe('1250000.00')
        ->and($last['payment_amount'])->toBe('1250000.00')
        ->and($last['principal_reduction'])->toBe('1250000.00')
        ->and($last['closing_liability'])->toBe('0.00')
        ->and($last['closing_rou_nbv'])->toBe('0.00')
        ->and(leaseSumSchedule('principal_reduction', $schedule))->toBe($result['initial_liability_amount'])
        ->and(leaseSumSchedule('rou_depreciation_amount', $schedule))->toBe($result['initial_rou_amount']);
});

it('menambah IDC dan provisi restorasi ke ROU tanpa menambah liabilitas serta menutup jaminan residu di akhir', function () {
    $calculator = new LeasePresentValueCalculator;
    $baseInput = leaseCalculatorInput([
        'term_months' => 12,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ADVANCE,
        'monthly_payment_amount' => '2500000.00',
        'annual_ibr_percent' => '7.5000',
        'residual_guarantee' => '0.00',
    ]);
    $withoutResidual = $calculator->calculate($baseInput);
    $residualOnly = $calculator->calculate([
        ...$baseInput,
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '1000000.00',
    ]);
    $result = $calculator->calculate([
        ...$baseInput,
        'initial_direct_cost' => '1500000.00',
        'restoration_provision' => '750000.00',
        'residual_guarantee' => '1000000.00',
    ]);

    $schedule = $result['schedule'];
    $last = $schedule[array_key_last($schedule)];
    $expectedRou = BcMath::round(
        bcadd(bcadd($result['initial_liability_amount'], '1500000.00', 4), '750000.00', 4),
        2,
    );

    expect(bccomp($result['initial_liability_amount'], $withoutResidual['initial_liability_amount'], 2))->toBeGreaterThan(0)
        ->and($result['initial_liability_amount'])->toBe($residualOnly['initial_liability_amount'])
        ->and($result['initial_rou_amount'])->toBe($expectedRou)
        ->and($last['payment_amount'])->toBe('3500000.00')
        ->and($last['closing_liability'])->toBe('0.00')
        ->and($last['closing_rou_nbv'])->toBe('0.00')
        ->and(leaseSumSchedule('principal_reduction', $schedule))->toBe($result['initial_liability_amount'])
        ->and(leaseSumSchedule('rou_depreciation_amount', $schedule))->toBe($result['initial_rou_amount']);
});

it('menghitung sewa tanpa bunga dengan pokok persis sebesar total pembayaran', function () {
    $result = (new LeasePresentValueCalculator)->calculate(leaseCalculatorInput([
        'term_months' => 12,
        'monthly_payment_amount' => '500000.00',
        'annual_ibr_percent' => '0.0000',
    ]));
    $schedule = $result['schedule'];

    expect($result['initial_liability_amount'])->toBe('6000000.00')
        ->and($result['initial_rou_amount'])->toBe('6000000.00')
        ->and(leaseSumSchedule('interest_amount', $schedule))->toBe('0.00')
        ->and(leaseSumSchedule('principal_reduction', $schedule))->toBe('6000000.00')
        ->and($schedule[11]['closing_liability'])->toBe('0.00');
});

it('menangani sewa 1 bulan pada mode advance tanpa bunga', function () {
    $result = (new LeasePresentValueCalculator)->calculate(leaseCalculatorInput([
        'term_months' => 1,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ADVANCE,
        'monthly_payment_amount' => '750000.00',
        'annual_ibr_percent' => '12.0000',
    ]));
    $row = $result['schedule'][0];

    expect($result['schedule'])->toHaveCount(1)
        ->and($result['initial_liability_amount'])->toBe('750000.00')
        ->and($row['due_date'])->toBe('2027-01-01')
        ->and($row['opening_liability'])->toBe('750000.00')
        ->and($row['interest_amount'])->toBe('0.00')
        ->and($row['principal_reduction'])->toBe('750000.00')
        ->and($row['closing_liability'])->toBe('0.00')
        ->and($row['rou_depreciation_amount'])->toBe('750000.00')
        ->and($row['closing_rou_nbv'])->toBe('0.00');
});

it('menangani sewa 1 bulan pada mode arrears dengan bunga satu bulan', function () {
    $result = (new LeasePresentValueCalculator)->calculate(leaseCalculatorInput([
        'term_months' => 1,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ARREARS,
        'monthly_payment_amount' => '750000.00',
        'annual_ibr_percent' => '12.0000',
    ]));
    $row = $result['schedule'][0];

    expect($result['initial_liability_amount'])->toBe('742574.26')
        ->and($row['interest_amount'])->toBe('7425.74')
        ->and($row['principal_reduction'])->toBe('742574.26')
        ->and($row['closing_liability'])->toBe('0.00');
});

it('mengapitalisasi nol untuk sewa short-term dan low-value exempt namun tetap menjadwalkan pembayaran', function () {
    $calculator = new LeasePresentValueCalculator;
    $shortTerm = $calculator->calculate(leaseCalculatorInput([
        'term_months' => 6,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '200000.00',
        'restoration_provision' => '50000.00',
        'is_short_term_exempt' => true,
    ]));

    expect($shortTerm['initial_liability_amount'])->toBe('0.00')
        ->and($shortTerm['initial_rou_amount'])->toBe('0.00')
        ->and($shortTerm['initial_liability_functional'])->toBe('0.00')
        ->and($shortTerm['initial_rou_functional'])->toBe('0.00')
        ->and($shortTerm['schedule'])->toHaveCount(6);

    foreach ($shortTerm['schedule'] as $row) {
        expect($row['opening_liability'])->toBe('0.00')
            ->and($row['payment_amount'])->toBe('1000000.00')
            ->and($row['interest_amount'])->toBe('0.00')
            ->and($row['principal_reduction'])->toBe('0.00')
            ->and($row['closing_liability'])->toBe('0.00')
            ->and($row['rou_depreciation_amount'])->toBe('0.00')
            ->and($row['closing_rou_nbv'])->toBe('0.00')
            ->and($row['payment_functional'])->toBe('1000000.00')
            ->and($row['interest_functional'])->toBe('0.00')
            ->and($row['principal_functional'])->toBe('0.00')
            ->and($row['rou_depreciation_functional'])->toBe('0.00')
            ->and($row['closing_rou_nbv_functional'])->toBe('0.00');
    }

    $lowValue = $calculator->calculate(leaseCalculatorInput([
        'term_months' => 3,
        'monthly_payment_amount' => '100.00',
        'exchange_rate' => '15850.000000',
        'is_low_value_exempt' => true,
    ]));

    expect($lowValue['initial_liability_amount'])->toBe('0.00')
        ->and($lowValue['initial_rou_amount'])->toBe('0.00')
        ->and($lowValue['initial_liability_functional'])->toBe('0.00')
        ->and($lowValue['initial_rou_functional'])->toBe('0.00')
        ->and($lowValue['schedule'])->toHaveCount(3)
        ->and($lowValue['schedule'][0]['payment_amount'])->toBe('100.00')
        ->and($lowValue['schedule'][0]['payment_functional'])->toBe('1585000.00')
        ->and($lowValue['schedule'][0]['closing_liability'])->toBe('0.00')
        ->and($lowValue['schedule'][0]['closing_rou_nbv'])->toBe('0.00');
});

it('menjabarkan ROU non-moneter sekali pada kurs commencement dan menyusutkannya hingga nol dalam mata uang fungsional', function () {
    $result = (new LeasePresentValueCalculator)->calculate(leaseCalculatorInput([
        'term_months' => 36,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ARREARS,
        'monthly_payment_amount' => '1000.00',
        'annual_ibr_percent' => '6.0000',
        'initial_direct_cost' => '500.00',
        'restoration_provision' => '250.00',
        'exchange_rate' => '15850.000000',
    ]));

    $schedule = $result['schedule'];
    $last = $schedule[array_key_last($schedule)];

    expect($result['initial_liability_functional'])->toBe(
        BcMath::round(bcmul($result['initial_liability_amount'], '15850.000000', 8), 2),
    )
        ->and($result['initial_rou_functional'])->toBe(
            BcMath::round(bcmul($result['initial_rou_amount'], '15850.000000', 8), 2),
        )
        ->and($schedule[0]['payment_functional'])->toBe('15850000.00')
        ->and($schedule[0]['closing_rou_nbv_functional'])->toBe(
            bcsub($result['initial_rou_functional'], $schedule[0]['rou_depreciation_functional'], 2),
        )
        ->and($last['closing_rou_nbv_functional'])->toBe('0.00')
        ->and(leaseSumSchedule('rou_depreciation_functional', $schedule))->toBe($result['initial_rou_functional']);
});

it('migrasi skema dan izin sewa dapat di-rollback lalu di-up ulang secara idempoten', function () {
    $schemaMigration = leaseMigration('2027_05_11_000100_create_leases_tables.php');
    $permissionMigration = leaseMigration('2027_05_11_000150_add_leases_permissions.php');

    expect(Schema::hasTable('lease_contracts'))->toBeTrue()
        ->and(Schema::hasTable('lease_schedules'))->toBeTrue()
        ->and(Schema::hasTable('lease_schedule_journals'))->toBeTrue()
        ->and(Schema::hasColumns('lease_contracts', [
            'ulid', 'company_id', 'branch_id', 'contract_number', 'lessor_supplier_id',
            'asset_description', 'currency_code', 'exchange_rate', 'commencement_date',
            'end_date', 'term_months', 'payment_timing', 'monthly_payment_amount',
            'annual_ibr_percent', 'initial_direct_cost', 'restoration_provision',
            'residual_guarantee', 'is_short_term_exempt', 'is_low_value_exempt',
            'tax_book_treatment', 'initial_liability_amount', 'initial_rou_amount',
            'initial_liability_functional', 'initial_rou_functional',
            'rou_account_id', 'accum_depr_account_id', 'liability_account_id',
            'interest_expense_account_id', 'depreciation_expense_account_id',
            'rent_clearing_account_id', 'restoration_provision_account_id',
            'fiscal_rent_expense_account_id', 'status', 'version', 'notes', 'created_by',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('lease_schedules', [
            'ulid', 'lease_contract_id', 'company_id', 'contract_version', 'period_number',
            'due_date', 'opening_liability', 'payment_amount', 'interest_amount',
            'principal_reduction', 'closing_liability', 'rou_depreciation_amount',
            'closing_rou_nbv', 'payment_functional', 'interest_functional',
            'principal_functional', 'rou_depreciation_functional',
            'closing_rou_nbv_functional', 'status',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('lease_schedule_journals', [
            'lease_schedule_id', 'lease_contract_id', 'company_id', 'journal_entry_id',
            'book_code', 'posting_stage',
        ]))->toBeTrue();

    $parent = Permission::query()->where('name', 'lease')->firstOrFail();

    expect($parent->display_name)->toBe('Lease Accounting (PSAK 73)')
        ->and(Permission::query()->where('parent_id', $parent->id)->pluck('name')->all())
        ->toEqualCanonicalizing([
            'lease.create',
            'lease.edit',
            'lease.delete',
            'lease.post',
            'lease.remeasure',
        ]);

    try {
        $permissionMigration->down();

        expect(Permission::query()->where('name', 'lease')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'like', 'lease.%')->exists())->toBeFalse();

        $permissionMigration->down();
        expect(Permission::query()->where('name', 'like', 'lease.%')->exists())->toBeFalse();

        $schemaMigration->down();

        expect(Schema::hasTable('lease_contracts'))->toBeFalse()
            ->and(Schema::hasTable('lease_schedules'))->toBeFalse()
            ->and(Schema::hasTable('lease_schedule_journals'))->toBeFalse();

        $schemaMigration->down();
        expect(Schema::hasTable('lease_contracts'))->toBeFalse();
    } finally {
        if (! Schema::hasTable('lease_contracts')) {
            $schemaMigration->up();
        }

        $permissionMigration->up();
    }

    expect(Schema::hasTable('lease_contracts'))->toBeTrue()
        ->and(Schema::hasTable('lease_schedules'))->toBeTrue()
        ->and(Schema::hasTable('lease_schedule_journals'))->toBeTrue();

    $permissionMigration->up();
    $parent = Permission::query()->where('name', 'lease')->firstOrFail();

    expect(Permission::query()->where('parent_id', $parent->id)->count())->toBe(5);
});

it('menyediakan definisi izin modular lease yang selaras dengan migrasi', function () {
    $definitions = require database_path('seeders/permissions/leases.php');

    expect($definitions)->toHaveCount(1)
        ->and($definitions[0]['name'])->toBe('lease')
        ->and($definitions[0]['display_name'])->toBe('Lease Accounting (PSAK 116)')
        ->and(array_column($definitions[0]['child'], 'name'))->toEqualCanonicalizing([
            'lease.create',
            'lease.edit',
            'lease.delete',
            'lease.post',
            'lease.remeasure',
        ]);
});

it('menyimpan kontrak, jadwal, dan pivot jurnal sewa dengan ULID dan relasi', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $supplier = Supplier::factory()->create(['branch_id' => $branch->id]);
    $user = User::factory()->create();
    $journalEntry = JournalEntry::factory()->create();
    $coa = CoaVersion::factory()->create();
    $makeAccount = fn (): Account => Account::factory()->create(['coa_version_id' => $coa->id]);

    $rouAccount = $makeAccount();
    $accumDeprAccount = $makeAccount();
    $liabilityAccount = $makeAccount();
    $interestExpenseAccount = $makeAccount();
    $depreciationExpenseAccount = $makeAccount();
    $rentClearingAccount = $makeAccount();
    $restorationProvisionAccount = $makeAccount();
    $fiscalRentExpenseAccount = $makeAccount();

    $contract = LeaseContract::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'contract_number' => 'SEWA-2027-0001',
        'lessor_supplier_id' => $supplier->id,
        'asset_description' => 'Gudang distribusi Cikarang',
        'currency_code' => 'IDR',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-01-01',
        'end_date' => '2029-12-31',
        'term_months' => 36,
        'payment_timing' => LeaseContract::TIMING_ARREARS,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'is_short_term_exempt' => false,
        'is_low_value_exempt' => false,
        'tax_book_treatment' => LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
        'initial_liability_amount' => '31500000.00',
        'initial_rou_amount' => '31500000.00',
        'initial_liability_functional' => '31500000.00',
        'initial_rou_functional' => '31500000.00',
        'rou_account_id' => $rouAccount->id,
        'accum_depr_account_id' => $accumDeprAccount->id,
        'liability_account_id' => $liabilityAccount->id,
        'interest_expense_account_id' => $interestExpenseAccount->id,
        'depreciation_expense_account_id' => $depreciationExpenseAccount->id,
        'rent_clearing_account_id' => $rentClearingAccount->id,
        'restoration_provision_account_id' => $restorationProvisionAccount->id,
        'fiscal_rent_expense_account_id' => $fiscalRentExpenseAccount->id,
        'status' => LeaseContract::STATUS_DRAFT,
        'version' => 1,
        'notes' => 'Kontrak sewa gudang',
        'created_by' => $user->id,
    ]);

    expect($contract->ulid)->toHaveLength(26)
        ->and($contract->getRouteKeyName())->toBe('ulid')
        ->and($contract->company->is($company))->toBeTrue()
        ->and($contract->branch->is($branch))->toBeTrue()
        ->and($contract->lessor->is($supplier))->toBeTrue()
        ->and($contract->rouAccount->is($rouAccount))->toBeTrue()
        ->and($contract->accumDeprAccount->is($accumDeprAccount))->toBeTrue()
        ->and($contract->liabilityAccount->is($liabilityAccount))->toBeTrue()
        ->and($contract->interestExpenseAccount->is($interestExpenseAccount))->toBeTrue()
        ->and($contract->depreciationExpenseAccount->is($depreciationExpenseAccount))->toBeTrue()
        ->and($contract->rentClearingAccount->is($rentClearingAccount))->toBeTrue()
        ->and($contract->restorationProvisionAccount->is($restorationProvisionAccount))->toBeTrue()
        ->and($contract->fiscalRentExpenseAccount->is($fiscalRentExpenseAccount))->toBeTrue()
        ->and($contract->commencement_date->toDateString())->toBe('2027-01-01')
        ->and($contract->isExempt())->toBeFalse();

    $exemptContract = LeaseContract::query()->create([
        'branch_id' => $branch->id,
        'contract_number' => 'SEWA-2027-0002',
        'asset_description' => 'Kendaraan operasional',
        'commencement_date' => '2027-02-01',
        'end_date' => '2027-07-31',
        'term_months' => 6,
        'monthly_payment_amount' => '500000.00',
        'annual_ibr_percent' => '0.0000',
        'is_low_value_exempt' => true,
    ]);

    expect($exemptContract->company_id)->toBe($company->id)
        ->and($exemptContract->isExempt())->toBeTrue();

    $schedule = LeaseSchedule::query()->create([
        'lease_contract_id' => $contract->id,
        'company_id' => $company->id,
        'contract_version' => 1,
        'period_number' => 1,
        'due_date' => '2027-02-01',
        'opening_liability' => '31500000.00',
        'payment_amount' => '1000000.00',
        'interest_amount' => '210000.00',
        'principal_reduction' => '790000.00',
        'closing_liability' => '30710000.00',
        'rou_depreciation_amount' => '875000.00',
        'closing_rou_nbv' => '30625000.00',
        'payment_functional' => '1000000.00',
        'interest_functional' => '210000.00',
        'principal_functional' => '790000.00',
        'rou_depreciation_functional' => '875000.00',
        'closing_rou_nbv_functional' => '30625000.00',
        'status' => LeaseSchedule::STATUS_SCHEDULED,
    ]);

    expect($schedule->ulid)->toHaveLength(26)
        ->and($schedule->getRouteKeyName())->toBe('ulid')
        ->and($schedule->contract->is($contract))->toBeTrue()
        ->and($schedule->due_date->toDateString())->toBe('2027-02-01')
        ->and($contract->fresh()->schedules)->toHaveCount(1);

    $journal = LeaseScheduleJournal::query()->create([
        'lease_schedule_id' => $schedule->id,
        'lease_contract_id' => $contract->id,
        'company_id' => $company->id,
        'journal_entry_id' => $journalEntry->id,
        'book_code' => LeaseScheduleJournal::BOOK_STATUTORY,
        'posting_stage' => LeaseScheduleJournal::STAGE_PERIODIC_ACCRUAL,
    ]);

    expect($journal->contract->is($contract))->toBeTrue()
        ->and($journal->schedule->is($schedule))->toBeTrue()
        ->and($journal->journalEntry->is($journalEntry))->toBeTrue()
        ->and($schedule->fresh()->journals)->toHaveCount(1)
        ->and($contract->fresh()->scheduleJournals)->toHaveCount(1);
});
