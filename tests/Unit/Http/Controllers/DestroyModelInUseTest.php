<?php

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;

uses()->group('customers');

function destroyInUseControllerHost(): Controller
{
    return new class extends Controller
    {
        public function runDestroyModel(Model $model, ?string $inUseErrorCode = null, ?string $inUseTranslationKey = null): JsonResponse
        {
            return $this->destroyModel($model, $inUseErrorCode, $inUseTranslationKey);
        }

        public function runIsForeignKeyViolation(QueryException $exception): bool
        {
            return $this->isForeignKeyViolation($exception);
        }
    };
}

function destroyInUseQueryException(int $driverCode, string $sqlState = '23000', bool $withErrorInfo = true): QueryException
{
    if ($withErrorInfo) {
        $previous = new PDOException("SQLSTATE[{$sqlState}]: Integrity constraint violation: {$driverCode} simulated", (int) $sqlState);
        $previous->errorInfo = [$sqlState, $driverCode, 'simulated'];
    } else {
        $previous = new RuntimeException("simulated error {$driverCode}", (int) $sqlState);
    }

    return new QueryException('mariadb', 'delete from `customers` where `customers`.`id` = ?', [1], $previous);
}

function destroyInUseModelThrowing(QueryException $queryException): Model
{
    $model = Mockery::mock(Model::class);
    $model->shouldReceive('delete')->once()->andThrow($queryException);

    return $model;
}

test('destroyModel converts foreign-key violation 1451 inside a transaction into 422 ApiErrorException', function () {
    $model = destroyInUseModelThrowing(destroyInUseQueryException(1451));

    expect(fn () => destroyInUseControllerHost()->runDestroyModel($model, 'customer.in_use', 'customer.cannot_delete_in_use'))
        ->toThrow(function (ApiErrorException $exception): void {
            expect($exception->getStatusCode())->toBe(422)
                ->and($exception->errorCode)->toBe('customer.in_use')
                ->and($exception->getMessage())->toBe(__('customer.cannot_delete_in_use'));
        });
});

test('isForeignKeyViolation rejects driver code 1451 outside SQLSTATE 23000 or without errorInfo', function () {
    $previous = new PDOException('1451 Cannot delete or update a parent row', 1451);
    $previous->errorInfo = null;
    $missingErrorInfo = new QueryException('mariadb', 'delete from `customers`', [], $previous);

    $non23000 = destroyInUseQueryException(1451, 'HY000');

    expect(destroyInUseControllerHost()->runIsForeignKeyViolation($missingErrorInfo))->toBeFalse()
        ->and(destroyInUseControllerHost()->runIsForeignKeyViolation($non23000))->toBeFalse();
});

test('destroyModel rethrows non-FK QueryException instead of converting it to in-use 422', function (int $driverCode, string $sqlState = '23000') {
    $queryException = destroyInUseQueryException($driverCode, $sqlState);
    $model = destroyInUseModelThrowing($queryException);

    expect(fn () => destroyInUseControllerHost()->runDestroyModel($model, 'customer.in_use', 'customer.cannot_delete_in_use'))
        ->toThrow(fn (QueryException $exception) => $exception === $queryException);
})->with([
    'duplicate key 1062' => [1062],
    'not null 1048' => [1048, '23000'],
    'foreign key 1452 is not parent-row restrict 1451' => [1452, '23000'],
    'driver 1451 with non-23000 SQLSTATE 45000' => [1451, '45000'],
]);

test('destroyModel rethrows SQLSTATE 23000 with null errorInfo', function () {
    $queryException = destroyInUseQueryException(1451, '23000', false);
    $model = destroyInUseModelThrowing($queryException);

    expect(destroyInUseControllerHost()->runIsForeignKeyViolation($queryException))->toBeFalse();
    expect(fn () => destroyInUseControllerHost()->runDestroyModel($model, 'customer.in_use', 'customer.cannot_delete_in_use'))
        ->toThrow(fn (QueryException $exception) => $exception === $queryException);
});

test('destroyModel without opt-in error code rethrows FK violation unchanged', function () {
    $queryException = destroyInUseQueryException(1451);
    $model = destroyInUseModelThrowing($queryException);

    expect(fn () => destroyInUseControllerHost()->runDestroyModel($model))
        ->toThrow(fn (QueryException $exception) => $exception === $queryException);
});
