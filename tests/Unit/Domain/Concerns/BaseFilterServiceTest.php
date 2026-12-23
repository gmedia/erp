<?php

use App\Domain\Concerns\BaseFilterService;
use App\Models\PurchaseRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('base-filter-service');

test('applyNumericRanges memakai batas nol dan mengabaikan batas kosong', function (array $filters, array $expected) {
    foreach ([null, '-250.50', '0.00', '0.01', '100.25'] as $amount) {
        PurchaseRequest::factory()->create(['estimated_amount' => $amount]);
    }

    $service = new class
    {
        use BaseFilterService;
    };
    $query = PurchaseRequest::query();

    $service->applyNumericRanges($query, $filters, ['estimated_amount' => ['min' => 'min', 'max' => 'max']]);

    expect($query->orderBy('id')->pluck('estimated_amount')->all())->toBe($expected);
})->with([
    'min 0' => [['min' => 0], ['0.00', '0.01', '100.25']],
    "min '0'" => [['min' => '0'], ['0.00', '0.01', '100.25']],
    'min 0.0' => [['min' => 0.0], ['0.00', '0.01', '100.25']],
    'max 0' => [['max' => 0], ['-250.50', '0.00']],
    "max '0'" => [['max' => '0'], ['-250.50', '0.00']],
    'max 0.0' => [['max' => 0.0], ['-250.50', '0.00']],
    "min dan max '0'" => [['min' => '0', 'max' => '0'], ['0.00']],
    'batas negatif' => [['min' => -250.5, 'max' => '-0.01'], ['-250.50']],
    'batas desimal' => [['min' => '0.01', 'max' => 100.24], ['0.01']],
    'string kosong' => [['min' => '', 'max' => ''], [null, '-250.50', '0.00', '0.01', '100.25']],
    'null' => [['min' => null, 'max' => null], [null, '-250.50', '0.00', '0.01', '100.25']],
    'tanpa key' => [[], [null, '-250.50', '0.00', '0.01', '100.25']],
]);
