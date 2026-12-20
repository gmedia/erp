<?php

use App\Services\DataMigration\Commit\CutoverCommitPlanner;
use App\Services\DataMigration\MigrationPresetRegistry;

uses()->group('data-migration');

it('keeps migration preset entity order in parity with cutover commit planner', function () {
    expect(MigrationPresetRegistry::ENTITY_TYPES)->toBe(CutoverCommitPlanner::ENTITY_ORDER)
        ->and(MigrationPresetRegistry::ENTITY_TYPES[3])->toBe(MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES)
        ->and(MigrationPresetRegistry::ENTITY_TYPES[7])->toBe(MigrationPresetRegistry::ENTITY_FIXED_ASSETS);
});
