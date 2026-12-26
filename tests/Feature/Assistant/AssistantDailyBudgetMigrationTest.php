<?php

use App\Assistant\AssistantSettings;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('assistant');

function runRaiseAssistantDailyBudgetMigration(): void
{
    $migration = require database_path('migrations/2027_06_05_000100_raise_default_assistant_daily_budget.php');
    $migration->up();
}

it('default definisi assistant_daily_budget_units adalah 500000', function () {
    expect(AssistantSettings::definitions()['assistant_daily_budget_units']['default'])->toBe(500000);
});

it('migrasi menaikkan default lama 100000 ke 500000 tanpa mengubah nilai kustom dan aman diulang', function () {
    Setting::set('assistant_daily_budget_units', 100000);
    Setting::getManyCached(['assistant_daily_budget_units']);

    runRaiseAssistantDailyBudgetMigration();

    expect(Setting::get('assistant_daily_budget_units'))->toBe(500000)
        ->and(Setting::getManyCached(['assistant_daily_budget_units'])['assistant_daily_budget_units'])->toBe(500000);

    // Ulang up() dan down() harus no-op aman.
    runRaiseAssistantDailyBudgetMigration();

    $migration = require database_path('migrations/2027_06_05_000100_raise_default_assistant_daily_budget.php');
    $migration->down();
    $migration->down();

    expect(Setting::get('assistant_daily_budget_units'))->toBe(500000);

    runRaiseAssistantDailyBudgetMigration();
    expect(Setting::get('assistant_daily_budget_units'))->toBe(500000);
});

it('migrasi tidak mengubah nilai kuota kustom admin', function (int $custom) {
    Setting::set('assistant_daily_budget_units', $custom);

    runRaiseAssistantDailyBudgetMigration();

    expect(Setting::get('assistant_daily_budget_units'))->toBe($custom);
})->with([
    'kustom lebih kecil' => [250000],
    'kustom lebih besar' => [750000],
    'tanpa batas' => [0],
]);
