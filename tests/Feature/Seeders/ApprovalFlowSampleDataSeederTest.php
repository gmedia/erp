<?php

use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\User;
use Database\Seeders\ApprovalFlowSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('approval-flows');

function seedApprovalFlowDemoUsers(): void
{
    User::factory()->create(['email' => config('app.admin')]);
    User::factory()->create(['email' => 'manager.hr@example.com']);
    User::factory()->create(['email' => 'director.finance@example.com']);
}

it('seeds approval step names in Indonesian and idempotently localizes legacy English labels', function () {
    seedApprovalFlowDemoUsers();

    seed(ApprovalFlowSampleDataSeeder::class);

    $flow = ApprovalFlow::query()
        ->where('code', 'purchase_request_default')
        ->firstOrFail();

    $step = ApprovalFlowStep::query()
        ->where('approval_flow_id', $flow->id)
        ->where('step_order', 1)
        ->firstOrFail();

    expect($step->name)->toBe('Persetujuan Admin')
        ->and(ApprovalFlowStep::query()->where('name', 'Review Admin')->exists())
        ->toBeFalse();

    $flowCount = ApprovalFlow::query()->count();
    $stepCount = ApprovalFlowStep::query()->count();

    // Simulate a row seeded before the step label was localized.
    $step->update(['name' => 'Review Admin']);

    seed(ApprovalFlowSampleDataSeeder::class);

    expect(ApprovalFlow::query()->count())->toBe($flowCount)
        ->and(ApprovalFlowStep::query()->count())->toBe($stepCount)
        ->and($step->fresh()->name)->toBe('Persetujuan Admin')
        ->and(ApprovalFlowStep::query()->where('name', 'Review Admin')->exists())
        ->toBeFalse();
});
