<?php

use App\Models\Employee;
use App\Models\Permission;
use App\Models\User;
use App\Support\Access\EntityStatePermissionEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('branch-isolation');

/**
 * @param  array<int, string>  $permissions
 */
function makeEvaluatorUser(array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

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

beforeEach(function () {
    $this->evaluator = app(EntityStatePermissionEvaluator::class);
});

test('user tanpa employee ditolak untuk semua entityType', function () {
    $user = User::factory()->create();

    expect($this->evaluator->canAccess($user, 'purchase_order'))->toBeFalse()
        ->and($this->evaluator->canAccess($user, 'asset'))->toBeFalse();
});

test('user null ditolak', function () {
    expect($this->evaluator->canAccess(null, 'purchase_order'))->toBeFalse();
});

test('izin pipeline mengizinkan semua entityType', function () {
    $user = makeEvaluatorUser(['pipeline']);

    expect($this->evaluator->canAccess($user, 'purchase_order'))->toBeTrue()
        ->and($this->evaluator->canAccess($user, 'purchase_request'))->toBeTrue()
        ->and($this->evaluator->canAccess($user, 'asset'))->toBeTrue()
        ->and($this->evaluator->canAccess($user, 'unknown_entity'))->toBeTrue();
});

test('izin purchase_order hanya mengizinkan entityType purchase_order', function () {
    $user = makeEvaluatorUser(['purchase_order']);

    expect($this->evaluator->canAccess($user, 'purchase_order'))->toBeTrue()
        ->and($this->evaluator->canAccess($user, 'purchase_request'))->toBeFalse()
        ->and($this->evaluator->canAccess($user, 'asset'))->toBeFalse();
});

test('izin purchase_request hanya mengizinkan entityType purchase_request', function () {
    $user = makeEvaluatorUser(['purchase_request']);

    expect($this->evaluator->canAccess($user, 'purchase_request'))->toBeTrue()
        ->and($this->evaluator->canAccess($user, 'purchase_order'))->toBeFalse()
        ->and($this->evaluator->canAccess($user, 'asset'))->toBeFalse();
});

test('user tanpa izin ditolak', function () {
    $user = makeEvaluatorUser([]);

    expect($this->evaluator->canAccess($user, 'purchase_order'))->toBeFalse()
        ->and($this->evaluator->canAccess($user, 'purchase_request'))->toBeFalse()
        ->and($this->evaluator->canAccess($user, 'asset'))->toBeFalse();
});
