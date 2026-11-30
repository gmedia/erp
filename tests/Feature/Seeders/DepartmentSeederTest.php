<?php

use App\Models\Department;
use Database\Seeders\DepartmentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('departments');

it('seeds realistic capitalized department names idempotently', function () {
    seed(DepartmentSeeder::class);

    $names = Department::query()->orderBy('name')->pluck('name')->all();

    expect($names)->not->toBeEmpty();

    foreach ($names as $name) {
        expect($name)->toMatch('/^\p{Lu}/u');
    }

    $count = Department::query()->count();
    seed(DepartmentSeeder::class);

    expect(Department::query()->count())->toBe($count)
        ->and(Department::query()->orderBy('name')->pluck('name')->all())
        ->toBe($names);
});

it('normalizes lowercase legacy department names to canonical capitalization', function () {
    Department::query()->delete();
    Department::query()->create(['name' => 'operasional']);

    seed(DepartmentSeeder::class);

    $names = Department::query()->pluck('name')->all();

    expect($names)->not->toContain('operasional')
        ->and($names)->toContain('Operasional');
});
