<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class)->group('branch-isolation');

/**
 * Membuat user dengan employee. $branchId null = tanpa employment aktif.
 *
 * @param  array<int, string>  $permissions
 */
function makeBranchScopeUser(?int $branchId, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branchId !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'position_id' => null,
        ]);
    }

    if ($permissions !== []) {
        $ids = [];
        foreach ($permissions as $name) {
            $ids[] = Permission::firstOrCreate(
                ['name' => $name],
                ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))]
            )->id;
        }
        $employee->permissions()->sync($ids);
    }

    return $user;
}

/**
 * Membuat user tanpa record employee sama sekali.
 */
function makeUserWithoutEmployee(): User
{
    return User::factory()->create();
}

beforeEach(function () {
    $this->branchA = Branch::factory()->create();
    $this->branchB = Branch::factory()->create();
    $this->resolver = app(BranchScopeResolver::class);
});

describe('mode non-strict (kompatibilitas controller)', function () {
    test('user cabang A dipaksa ke cabang A meskipun meminta cabang B', function () {
        $user = makeBranchScopeUser($this->branchA->id);

        expect($this->resolver->resolve($user, $this->branchB->id))->toBe($this->branchA->id);
    });

    test('user cabang A tanpa request mendapat cabang A', function () {
        $user = makeBranchScopeUser($this->branchA->id);

        expect($this->resolver->resolve($user, null))->toBe($this->branchA->id);
    });

    test('view_all_branches menghormati requested branch_id', function () {
        $user = makeBranchScopeUser($this->branchA->id, ['view_all_branches']);

        expect($this->resolver->resolve($user, $this->branchB->id))->toBe($this->branchB->id);
    });

    test('view_all_branches tanpa request mengembalikan null (semua cabang)', function () {
        $user = makeBranchScopeUser($this->branchA->id, ['view_all_branches']);

        expect($this->resolver->resolve($user, null))->toBeNull();
    });

    test('user tanpa employment aktif mendapat requested branch_id apa adanya', function () {
        $user = makeBranchScopeUser(null);

        expect($this->resolver->resolve($user, $this->branchB->id))->toBe($this->branchB->id)
            ->and($this->resolver->resolve($user, null))->toBeNull();
    });

    test('user tanpa employee mendapat requested branch_id apa adanya', function () {
        $user = makeUserWithoutEmployee();

        expect($this->resolver->resolve($user, $this->branchB->id))->toBe($this->branchB->id)
            ->and($this->resolver->resolve($user, null))->toBeNull();
    });

    test('user null tidak melempar exception dan mengembalikan requested branch_id', function () {
        expect($this->resolver->resolve(null, $this->branchB->id))->toBe($this->branchB->id)
            ->and($this->resolver->resolve(null, null))->toBeNull();
    });

    test('mode non-strict tidak pernah melempar exception meski cabang berbeda', function () {
        $user = makeBranchScopeUser($this->branchA->id);

        expect(fn () => $this->resolver->resolve($user, $this->branchB->id))->not->toThrow(ApiErrorException::class);
    });

    test('applyScope untuk model biasa memfilter kolom branch_id', function () {
        $query = Employment::query();

        $applied = $this->resolver->applyScope($query, $this->branchA->id, Branch::class);

        expect($applied->toSql())->toContain('`branch_id` = ?')
            ->and($applied->getBindings())->toContain($this->branchA->id);
    });

    test('applyScope untuk Employee hanya mengambil employee dengan employment aktif di cabang tsb', function () {
        $inBranch = makeBranchScopeUser($this->branchA->id);
        $otherBranch = makeBranchScopeUser($this->branchB->id);
        $noEmployment = makeBranchScopeUser(null);

        $ids = $this->resolver
            ->applyScope(Employee::query(), $this->branchA->id, Employee::class)
            ->pluck('user_id')
            ->all();

        expect($ids)->toContain($inBranch->id)
            ->and($ids)->not->toContain($otherBranch->id)
            ->and($ids)->not->toContain($noEmployment->id);
    });

    test('applyScope dengan branchId null tidak menambah filter', function () {
        $query = Employee::query();

        $applied = $this->resolver->applyScope($query, null, Employee::class);

        expect($applied->toSql())->toBe($query->toSql());
    });
});

describe('mode strict (tool asisten)', function () {
    test('tanpa employee dilempar 403 assistant.no_employee', function () {
        $user = makeUserWithoutEmployee();

        try {
            $this->resolver->resolve($user, null, true);
            $this->fail('Expected ApiErrorException');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(403)
                ->and($e->errorCode)->toBe('assistant.no_employee');
        }
    });

    test('user null dilempar 403 assistant.no_employee', function () {
        try {
            $this->resolver->resolve(null, null, true);
            $this->fail('Expected ApiErrorException');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(403)
                ->and($e->errorCode)->toBe('assistant.no_employee');
        }
    });

    test('view_all_branches diizinkan tanpa employment aktif', function () {
        $user = makeBranchScopeUser(null, ['view_all_branches']);

        expect($this->resolver->resolve($user, null, true))->toBeNull()
            ->and($this->resolver->resolve($user, $this->branchB->id, true))->toBe($this->branchB->id);
    });

    test('view_all_branches diizinkan dengan employment aktif dan cabang lain', function () {
        $user = makeBranchScopeUser($this->branchA->id, ['view_all_branches']);

        expect($this->resolver->resolve($user, $this->branchB->id, true))->toBe($this->branchB->id)
            ->and($this->resolver->resolve($user, null, true))->toBeNull();
    });

    test('non view_all_branches tanpa employment aktif dilempar 403 assistant.no_active_employment', function () {
        $user = makeBranchScopeUser(null);

        try {
            $this->resolver->resolve($user, null, true);
            $this->fail('Expected ApiErrorException');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(403)
                ->and($e->errorCode)->toBe('assistant.no_active_employment');
        }
    });

    test('non view_all_branches meminta cabang lain dilempar 403 assistant.branch_forbidden', function () {
        $user = makeBranchScopeUser($this->branchA->id);

        try {
            $this->resolver->resolve($user, $this->branchB->id, true);
            $this->fail('Expected ApiErrorException');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(403)
                ->and($e->errorCode)->toBe('assistant.branch_forbidden');
        }
    });

    test('non view_all_branches tanpa request mendapat cabang sendiri', function () {
        $user = makeBranchScopeUser($this->branchA->id);

        expect($this->resolver->resolve($user, null, true))->toBe($this->branchA->id);
    });

    test('non view_all_branches meminta cabang sendiri mendapat cabang sendiri', function () {
        $user = makeBranchScopeUser($this->branchA->id);

        expect($this->resolver->resolve($user, $this->branchA->id, true))->toBe($this->branchA->id);
    });

    test('mode strict berjalan tanpa Auth::user() (simulasi queue worker)', function () {
        $user = makeBranchScopeUser($this->branchA->id);
        Auth::forgetGuards();

        expect(Auth::user())->toBeNull()
            ->and($this->resolver->resolve($user, null, true))->toBe($this->branchA->id);
    });
});
