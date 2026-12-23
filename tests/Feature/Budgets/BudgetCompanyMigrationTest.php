<?php

use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\Company;
use App\Models\Employment;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('budgets');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

test('anggaran lama mengikuti perusahaan pembuatnya dan migrasi bisa dibolak-balik', function () {
    $migration = require database_path('migrations/2027_05_19_000100_add_company_id_to_budgets.php');

    $default = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $companyB = Company::factory()->create();
    $companyC = Company::factory()->create();
    $budgetOf = fn (User $creator): Budget => Budget::factory()->create(['created_by' => $creator->id]);

    $placedInB = $budgetOf(createCompanyUser($companyB));

    $movedToC = createCompanyUser($companyB);
    Employment::query()->where('employee_id', $movedToC->employee->id)->update(['is_current' => false]);
    Employment::factory()->create([
        'employee_id' => $movedToC->employee->id,
        'company_id' => $companyC->id,
        'branch_id' => null,
    ]);
    $createdByMoved = $budgetOf($movedToC);

    $formerEmployee = createCompanyUser($companyB);
    Employment::query()->where('employee_id', $formerEmployee->employee->id)->update(['is_current' => false]);
    $createdByFormer = $budgetOf($formerEmployee);

    $withoutEmployment = $budgetOf(createTestUserWithPermissions());
    $withoutEmployee = $budgetOf(User::factory()->create());
    BudgetLine::factory()->create(['budget_id' => $placedInB->id]);

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('budgets', 'company_id'))->toBeFalse()
        ->and(Schema::hasIndex('budgets', 'budgets_company_fy_status_idx'))->toBeFalse()
        ->and(DB::table('budgets')->count())->toBe(5);

    $migration->up();
    $owner = fn (Budget $budget): int => (int) DB::table('budgets')->where('id', $budget->id)->value('company_id');

    expect($owner($placedInB))->toBe($companyB->id)
        ->and($owner($createdByMoved))->toBe($companyC->id)
        ->and($owner($createdByFormer))->toBe($default->id)
        ->and($owner($withoutEmployment))->toBe($default->id)
        ->and($owner($withoutEmployee))->toBe($default->id)
        ->and(collect(Schema::getColumns('budgets'))->firstWhere('name', 'company_id')['nullable'])->toBeFalse()
        ->and(Schema::hasIndex('budgets', 'budgets_company_fy_status_idx'))->toBeTrue()
        ->and(BudgetLine::query()->where('budget_id', $placedInB->id)->count())->toBe(1);

    // Dijalankan ulang: perusahaan yang sudah terisi tidak ditimpa perusahaan pembuatnya.
    DB::table('budgets')->where('id', $placedInB->id)->update(['company_id' => $companyC->id]);
    $migration->up();
    expect($owner($placedInB))->toBe($companyC->id)
        ->and(fn () => DB::table('companies')->where('id', $companyC->id)->delete())->toThrow(QueryException::class);
});
