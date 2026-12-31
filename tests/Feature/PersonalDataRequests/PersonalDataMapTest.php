<?php

use App\Support\Privacy\PersonalDataColumn;
use App\Support\Privacy\PersonalDataMap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('personal-data-requests');

dataset('subject types', array_keys(PersonalDataMap::SUBJECTS));

it('lists only tables and columns that exist, with a label in both languages', function (string $subjectType) {
    $problems = [];
    $translations = ['en' => translationsAll('en'), 'id' => translationsAll('id')];
    $needsLabel = function (string $key) use ($translations, &$problems): void {
        foreach ($translations as $locale => $texts) {
            if (! isset($texts[$key])) {
                $problems[] = "{$locale}: {$key}";
            }
        }
    };
    $sources = PersonalDataMap::sources($subjectType);

    foreach ($sources as $table => $source) {
        $columns = [$source->primaryKey, ...array_keys($source->columns)];
        foreach ($source->links as $link) {
            $columns = [...$columns, $link['key'], ...array_keys($link['where'] ?? [])];
            if (isset($link['via'])) {
                [$parent, $column] = $link['via'];
                expect($sources)->toHaveKey($parent);
                $problems = Schema::hasColumn($parent, $column) ? $problems : [...$problems, "{$parent}.{$column}"];
            }
        }

        foreach (array_diff($columns, Schema::getColumnListing($table)) as $missing) {
            $problems[] = "{$table}.{$missing}";
        }

        $needsLabel("personal_data.table.{$table}");
        array_map(fn (string $column) => $needsLabel("personal_data.column.{$column}"), array_keys($source->columns));

        if ($source->keepReason !== null) {
            $needsLabel("personal_data.keep_reason.{$source->keepReason}");
        }
    }

    foreach (PersonalDataMap::HOLDS[$subjectType] as $hold) {
        [$keyTable, $extra] = isset($hold['via']) ? [$hold['via'][0], [$hold['via'][1]]] : [$hold['table'], []];
        $status = isset($hold['closed']) ? [PersonalDataMap::STATUS_COLUMNS[$hold['table']] ?? 'status'] : [];
        $balance = isset($hold['balance']) ? [$hold['balance']] : [];

        if (! Schema::hasColumns($keyTable, [$hold['key'], ...$extra]) || ! Schema::hasColumns($hold['table'], [...$status, ...$balance, 'id'])) {
            $problems[] = "hold {$hold['code']}";
        }

        $needsLabel("personal_data.hold.{$hold['code']}");
    }

    expect($problems)->toBe([]);
})->with('subject types');

it('gives every required column a non-null replacement that fits its rules', function (string $subjectType) {
    $problems = [];

    foreach (PersonalDataMap::sources($subjectType) as $table => $source) {
        $schema = array_column(Schema::getColumns($table), null, 'name');

        foreach ($source->deletesRows ? [] : $source->erasedColumns() as $name => $column) {
            if ($column->isScrubbed()) {
                continue;
            }

            $value = $column->replacement($table, 987654321);

            if ($value === null && ! $schema[$name]['nullable']) {
                $problems[] = "{$table}.{$name} is not nullable";
            }

            if (is_string($value) && preg_match('/char\((\d+)\)/', $schema[$name]['type'], $length) === 1 && strlen($value) > (int) $length[1]) {
                $problems[] = "{$table}.{$name} is too short";
            }
        }

        if (! $source->deletesRows && $source->keepReason === null) {
            expect($source->erasedPersonalColumns())->not->toBeEmpty("{$table} is neither erased nor kept with a reason");
        }
    }

    expect($problems)->toBe([]);
})->with('subject types');

it('links security logs only through the subject own user id and never attempted_email', function (string $subjectType) {
    $sources = PersonalDataMap::sources($subjectType);

    if ($subjectType === PersonalDataMap::EMPLOYEE) {
        expect($sources)->toHaveKey('security_logs')
            ->and($sources['security_logs']->links)->toBe([
                ['key' => 'user_id', 'via' => ['users', 'id']],
            ]);
    } else {
        expect($sources)->not->toHaveKey('security_logs');
    }
})->with('subject types');

it('replaces values without using the old one', function () {
    expect(PersonalDataColumn::alias()->replacement('customers', 7))->toBe('ANON-CUSTOMERS-7')
        ->and(PersonalDataColumn::email()->replacement('customers', 7))->toBe('anon-customers-7@anonymised.invalid')
        ->and(PersonalDataColumn::secret()->replacement('employee_hr_profiles', 7))->toBeNull()
        ->and(PersonalDataColumn::randomHash()->replacement('biometric_attendance_logs', 7))
        ->not->toBe(PersonalDataColumn::randomHash()->replacement('biometric_attendance_logs', 7));
});
