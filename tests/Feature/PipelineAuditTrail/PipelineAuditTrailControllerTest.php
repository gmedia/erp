<?php

use App\Models\Pipeline;
use App\Models\PipelineEntityState;
use App\Models\PipelineState;
use App\Models\PipelineStateLog;
use App\Models\PipelineTransition;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

uses(RefreshDatabase::class)->group('pipeline-audit-trail');

dataset('user sort date ranges', [
    'start_date' => [['start_date' => '2026-01-01'], ['Andi 31 Jan', 'Andi 1 Feb', 'Siti 1 Jan']],
    'end_date' => [['end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 31 Des', 'Siti 1 Jan']],
    'start_date and end_date' => [['start_date' => '2026-01-01', 'end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 1 Jan']],
]);

/**
 * Baris tepat di batas tanggal. Siti dibuat lebih dulu, jadi urutan nama berbeda dari urutan id dan tanggal (#1935).
 */
function patcSeedUserSortRows(PipelineEntityState $entityState): void
{
    PipelineStateLog::query()->delete();
    $siti = User::factory()->create(['name' => 'Siti Rahayu']);
    $andi = User::factory()->create(['name' => 'Andi Wijaya']);

    foreach ([
        ['Siti 31 Des', $siti, '2025-12-31 23:59:59'],
        ['Siti 1 Jan', $siti, '2026-01-01 00:00:00'],
        ['Andi 31 Jan', $andi, '2026-01-31 23:59:59'],
        ['Andi 1 Feb', $andi, '2026-02-01 00:00:00'],
    ] as [$label, $user, $createdAt]) {
        PipelineStateLog::query()->forceCreate([
            'pipeline_entity_state_id' => $entityState->id,
            'entity_type' => $entityState->entity_type,
            'entity_id' => $entityState->entity_id,
            'to_state_id' => $entityState->current_state_id,
            'performed_by' => $user->id,
            'comment' => $label,
            'created_at' => $createdAt,
        ]);
    }
}

beforeEach(function () {
    $this->user = createTestUserWithPermissions(['pipeline_audit_trail']);
    $this->otherUser = createTestUserWithPermissions([]);

    $this->pipeline = Pipeline::factory()->create(['name' => 'Sales Pipeline']);

    $this->stateA = PipelineState::factory()->create(['pipeline_id' => $this->pipeline->id, 'name' => 'Lead']);
    $this->stateB = PipelineState::factory()->create(['pipeline_id' => $this->pipeline->id, 'name' => 'Qualified']);

    $this->transition = PipelineTransition::factory()->create([
        'pipeline_id' => $this->pipeline->id,
        'from_state_id' => $this->stateA->id,
        'to_state_id' => $this->stateB->id,
        'name' => 'Qualify Lead',
    ]);

    $this->entityState = PipelineEntityState::factory()->create([
        'pipeline_id' => $this->pipeline->id,
        'current_state_id' => $this->stateB->id,
        'entity_type' => 'App\Models\Customer',
        'entity_id' => '100',
    ]);

    $this->log = PipelineStateLog::create([
        'pipeline_entity_state_id' => $this->entityState->id,
        'entity_type' => 'App\Models\Customer',
        'entity_id' => '100',
        'from_state_id' => $this->stateA->id,
        'to_state_id' => $this->stateB->id,
        'transition_id' => $this->transition->id,
        'performed_by' => $this->user->id,
        'comment' => 'Customer looks promising.',
        'metadata' => ['score' => 85, 'source' => 'web'],
        'ip_address' => '127.0.0.1',
        'user_agent' => 'Mozilla/5.0',
    ]);
});

test('it requires permission to access the audit trail', function () {
    Sanctum::actingAs($this->otherUser, ['*']);
    $this->getJson('/api/pipeline-audit-trail')
        ->assertForbidden();
});

test('it can fetch audit trail data via json', function () {
    Sanctum::actingAs($this->user, ['*']);
    $this->getJson('/api/pipeline-audit-trail')
        ->assertOk()
        ->assertJson(
            fn (AssertableJson $json) => $json
                ->has('data', 1)
                ->has(
                    'data.0',
                    fn ($json) => $json
                        ->where('entity_type', 'App\\Models\\Customer')
                        ->where('entity_type_short', 'Customer')
                        ->where('entity_id', 100)
                        ->where('pipeline_name', 'Sales Pipeline')
                        ->where('from_state_name', 'Lead')
                        ->where('to_state_name', 'Qualified')
                        ->where('transition_name', 'Qualify Lead')
                        ->where('performed_by_name', $this->user->name)
                        ->where('comment', 'Customer looks promising.')
                        ->where('metadata.score', 85)
                        ->etc(),
                )
                ->has('meta')
                ->has('links')
        );
});

test('it resolves the document number for known entity types', function () {
    $purchaseRequest = PurchaseRequest::factory()->create([
        'pr_number' => 'PR-2026-0777',
    ]);

    PipelineStateLog::create([
        'pipeline_entity_state_id' => $this->entityState->id,
        'entity_type' => PurchaseRequest::class,
        'entity_id' => (string) $purchaseRequest->id,
        'from_state_id' => $this->stateA->id,
        'to_state_id' => $this->stateB->id,
        'transition_id' => $this->transition->id,
        'performed_by' => $this->user->id,
    ]);

    Sanctum::actingAs($this->user, ['*']);
    $response = $this->getJson('/api/pipeline-audit-trail')->assertOk();

    $row = collect($response->json('data'))
        ->firstWhere('entity_type', PurchaseRequest::class);

    expect($row)->not->toBeNull()
        ->and($row['entity_number'])->toBe('PR-2026-0777');
});

test('it can filter the report by various parameters', function () {
    // Modify log to be older
    $this->log->forceFill(['created_at' => '2025-01-01 00:00:00'])->saveQuietly();

    // Create another log record
    $otherPipeline = Pipeline::factory()->create(['name' => 'Support Tickets']);
    $otherState = PipelineState::factory()->create(['pipeline_id' => $otherPipeline->id, 'name' => 'Open']);

    $otherEntityState = PipelineEntityState::factory()->create([
        'pipeline_id' => $otherPipeline->id,
        'current_state_id' => $otherState->id,
        'entity_type' => 'App\Models\Ticket',
        'entity_id' => '999',
    ]);

    PipelineStateLog::create([
        'pipeline_entity_state_id' => $otherEntityState->id,
        'entity_type' => 'App\Models\Ticket',
        'entity_id' => '999',
        'from_state_id' => null,
        'to_state_id' => $otherState->id,
        'transition_id' => null,
        'performed_by' => $this->otherUser->id,
        'comment' => 'Created via email',
        'metadata' => [],
        'created_at' => now(),
    ]);

    // Filter by pipeline
    Sanctum::actingAs($this->user, ['*']);
    $this->getJson('/api/pipeline-audit-trail?pipeline_id=' . $this->pipeline->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.pipeline_name', 'Sales Pipeline');

    // Filter by entity type
    Sanctum::actingAs($this->user, ['*']);
    $this->getJson('/api/pipeline-audit-trail?entity_type=Ticket')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.entity_type_short', 'Ticket');

    // Filter by performed by
    Sanctum::actingAs($this->user, ['*']);
    $this->getJson('/api/pipeline-audit-trail?performed_by=' . $this->otherUser->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.performed_by_name', $this->otherUser->name);

    // Filter by search term
    Sanctum::actingAs($this->user, ['*']);
    $this->getJson('/api/pipeline-audit-trail?search=email')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.comment', 'Created via email');

    // Filter by date range (relatif terhadap now agar tetap valid setelah rollover tahun)
    Sanctum::actingAs($this->user, ['*']);
    $startDate = now()->subDays(30)->toDateString();
    $endDate = now()->addDay()->toDateString();
    $this->getJson("/api/pipeline-audit-trail?start_date={$startDate}&end_date={$endDate}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.entity_type_short', 'Ticket'); // 1st log is from 2025-01-01
});

test('it sorts the list by performer within a date range', function (array $range, array $expected) {
    patcSeedUserSortRows($this->entityState);
    Sanctum::actingAs($this->user, ['*']);

    $listed = fn (string $direction): array => $this->getJson('/api/pipeline-audit-trail?' . http_build_query([
        ...$range, 'sort_by' => 'performed_by', 'sort_direction' => $direction,
    ]))->assertOk()->json('data.*.comment');

    expect($listed('asc'))->toBe($expected)
        ->and($listed('desc'))->toBe(array_reverse($expected));
})->with('user sort date ranges');

test('it sorts the export by performer within a date range', function (array $range, array $expected) {
    Storage::fake('public');
    patcSeedUserSortRows($this->entityState);
    Sanctum::actingAs($this->user, ['*']);

    $filename = $this->postJson('/api/pipeline-audit-trail/export', [...$range, 'sort_by' => 'performed_by', 'sort_direction' => 'asc'])
        ->assertOk()->json('filename');

    expect(array_column(array_slice(Excel::toArray(null, 'exports/' . $filename, 'public')[0], 1), 8))->toBe($expected);
})->with('user sort date ranges');

test('it can export the audit trail data to excel', function () {
    Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00'));
    Excel::fake();
    Storage::fake('public');

    Sanctum::actingAs($this->user, ['*']);
    $response = $this->postJson('/api/pipeline-audit-trail/export')
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    $filename = $response->json('filename');
    expect($filename)->toStartWith('pipeline_audit_trail_2026-02-01_10-00-00_');
    expect($filename)->toEndWith('.xlsx');

    Excel::assertStored('exports/' . $filename, 'public');
    Carbon::setTestNow();
});

test('it can export the audit trail data to csv', function () {
    Carbon::setTestNow(Carbon::parse('2026-02-01 10:00:00'));
    Excel::fake();
    Storage::fake('public');

    Sanctum::actingAs($this->user, ['*']);
    $response = $this->postJson('/api/pipeline-audit-trail/export', ['format' => 'csv'])
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    $filename = $response->json('filename');
    expect($filename)->toStartWith('pipeline_audit_trail_2026-02-01_10-00-00_');
    expect($filename)->toEndWith('.csv');

    Excel::assertStored('exports/' . $filename, 'public');
    Carbon::setTestNow();
});
