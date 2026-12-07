<?php

use App\Models\Branch;
use App\Models\Employment;
use App\Support\Treasury\EmployeeBranchScope;

pest()->group('treasury');

/*
 * companyIdOf (B7): null tidak pernah menjadi 0. Employment dibangun di memori karena
 * kolom employments.company_id NOT NULL; fallback cabang tetap harus aman bila skema melonggar.
 */

test('companyIdOf memakai company_id penempatan bila ada', function () {
    $employment = new Employment(['company_id' => 7, 'branch_id' => 3]);
    $employment->setRelation('branch', new Branch(['company_id' => 9]));

    expect(EmployeeBranchScope::companyIdOf($employment))->toBe(7);
});

test('companyIdOf jatuh ke company_id cabang bila penempatan tidak punya perusahaan', function () {
    $employment = new Employment(['company_id' => null, 'branch_id' => 3]);
    $employment->setRelation('branch', new Branch(['company_id' => 9]));

    expect(EmployeeBranchScope::companyIdOf($employment))->toBe(9);
});

test('companyIdOf mengembalikan null (bukan 0) bila penempatan dan cabang tanpa perusahaan', function () {
    $employment = new Employment(['company_id' => null, 'branch_id' => 3]);
    $employment->setRelation('branch', new Branch(['company_id' => null]));

    expect(EmployeeBranchScope::companyIdOf($employment))->toBeNull();

    $withoutBranch = new Employment(['company_id' => null, 'branch_id' => null]);
    $withoutBranch->setRelation('branch', null);

    expect(EmployeeBranchScope::companyIdOf($withoutBranch))->toBeNull();
});
