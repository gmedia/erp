<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\ProjectMilestone;
use App\Models\ProjectRevenueRecognition;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Models\ProjectTimesheetEntry;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\CurrencySeeder;
use Database\Seeders\ProjectDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('projects');

/** Data master minimum yang dibutuhkan seeder: cabang, pelanggan, tiga karyawan berpenempatan, COA, dan admin. */
function seedProjectDemoPrerequisites(): void
{
    seed(CoaSeeder::class);
    seed(CurrencySeeder::class);

    User::factory()->create(['email' => config('app.admin')]);

    $branch = Branch::factory()->create();
    Customer::factory()->count(3)->create(['status' => 'active']);

    foreach (range(1, 3) as $position) {
        $employee = Employee::factory()->create();
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    }
}

/**
 * @return array<string, int>
 */
function projectDemoCounts(): array
{
    return [
        'projects' => Project::query()->count(),
        'tasks' => ProjectTask::query()->count(),
        'milestones' => ProjectMilestone::query()->count(),
        'timesheets' => ProjectTimesheet::query()->count(),
        'entries' => ProjectTimesheetEntry::query()->count(),
        'recognitions' => ProjectRevenueRecognition::query()->count(),
        'journals' => JournalEntry::query()->count(),
    ];
}

it('seeds every project status and billing mode with production-format numbers and no demo markers', function () {
    seedProjectDemoPrerequisites();

    seed(ProjectDemoSeeder::class);

    $projects = Project::query()->orderBy('project_number')->get();

    expect($projects)->toHaveCount(7)
        ->and($projects->pluck('project_number')->all())->toBe(['PRJ-2026-0001', 'PRJ-2026-0002', 'PRJ-2026-0003', 'PRJ-2026-0004', 'PRJ-2026-0005', 'PRJ-2026-0006', 'PRJ-2026-0007'])
        ->and($projects->pluck('status')->unique()->sort()->values()->all())->toBe(['active', 'cancelled', 'completed', 'draft', 'on_hold'])
        ->and($projects->pluck('billing_type')->unique()->sort()->values()->all())->toBe(['fixed_price', 'internal', 'milestone', 'time_and_material']);

    expect(ProjectTimesheet::query()->pluck('status')->unique()->sort()->values()->all())->toBe(['approved', 'draft', 'rejected', 'submitted'])
        ->and(ProjectTimesheet::query()->pluck('timesheet_number')->every(fn (string $number): bool => preg_match('/\ATS-2026-\d{4}\z/', $number) === 1))->toBeTrue();

    $visible = collect([
        Project::query()->pluck('name', 'project_number')->flatten()->all(),
        ProjectTask::query()->pluck('name')->all(),
        ProjectMilestone::query()->pluck('name')->all(),
        ProjectRevenueRecognition::query()->pluck('notes')->filter()->all(),
        ProjectTimesheet::query()->pluck('rejection_reason')->filter()->all(),
    ])->flatten()->implode(' | ');

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem'] as $marker) {
        expect(mb_strtolower($visible))->not->toContain($marker);
    }
});

it('absorbs approved labor, posts revenue recognition journals, and leaves unapproved timesheets untouched', function () {
    seedProjectDemoPrerequisites();

    seed(ProjectDemoSeeder::class);

    $approved = ProjectTimesheet::query()->where('status', 'approved')->where('total_cost_amount', '>', 0)->get();

    expect($approved)->not->toBeEmpty()
        ->and($approved->every(fn (ProjectTimesheet $sheet): bool => $sheet->labor_absorption_journal_entry_id !== null))->toBeTrue()
        ->and(ProjectTimesheet::query()->where('status', '!=', 'approved')->whereNotNull('labor_absorption_journal_entry_id')->count())->toBe(0);

    $recognition = ProjectRevenueRecognition::query()->where('status', 'posted')->first();

    expect($recognition)->not->toBeNull()
        ->and($recognition->journal_entry_id)->not->toBeNull()
        ->and(bccomp((string) $recognition->period_recognized_revenue, '0', 2))->toBe(1);

    $journal = JournalEntry::query()->with('lines')->findOrFail($recognition->journal_entry_id);

    $debit = $journal->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');
    $credit = $journal->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00');

    expect(bccomp($debit, $credit, 2))->toBe(0);
});

it('is idempotent: seeding twice leaves identical row counts and journals', function () {
    seedProjectDemoPrerequisites();

    seed(ProjectDemoSeeder::class);
    $first = projectDemoCounts();

    seed(ProjectDemoSeeder::class);

    expect(projectDemoCounts())->toBe($first)
        ->and($first['projects'])->toBe(7)
        ->and($first['journals'])->toBeGreaterThan(0);
});

it('does nothing when master data is missing instead of failing', function () {
    seed(ProjectDemoSeeder::class);

    expect(Project::query()->count())->toBe(0);
});
