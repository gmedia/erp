<?php

use App\Models\ApprovalAuditLog;
use App\Models\ApprovalRequest;
use App\Models\Asset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('approval-audit-trail');

dataset('user sort date ranges', [
    'start_date' => [['start_date' => '2026-01-01'], ['Andi 31 Jan', 'Andi 1 Feb', 'Siti 1 Jan']],
    'end_date' => [['end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 31 Des', 'Siti 1 Jan']],
    'start_date and end_date' => [['start_date' => '2026-01-01', 'end_date' => '2026-01-31'], ['Andi 31 Jan', 'Siti 1 Jan']],
]);

/**
 * Baris tepat di batas tanggal. Siti dibuat lebih dulu, jadi urutan nama berbeda dari urutan id dan tanggal (#1935).
 */
function aatcSeedUserSortRows(ApprovalRequest $approvalRequest): void
{
    ApprovalAuditLog::query()->delete();
    $siti = User::factory()->create(['name' => 'Siti Rahayu']);
    $andi = User::factory()->create(['name' => 'Andi Wijaya']);

    foreach ([
        ['Siti 31 Des', $siti, '2025-12-31 23:59:59'],
        ['Siti 1 Jan', $siti, '2026-01-01 00:00:00'],
        ['Andi 31 Jan', $andi, '2026-01-31 23:59:59'],
        ['Andi 1 Feb', $andi, '2026-02-01 00:00:00'],
    ] as [$label, $user, $createdAt]) {
        ApprovalAuditLog::factory()->create([
            'approval_request_id' => $approvalRequest->id,
            'approvable_type' => $approvalRequest->approvable_type,
            'approvable_id' => $approvalRequest->approvable_id,
            'actor_user_id' => $user->id,
            'user_agent' => $label,
            'created_at' => $createdAt,
        ]);
    }
}

beforeEach(function () {
    $this->user = createTestUserWithPermissions(['approval_audit_trail', 'approval_audit_trail.export']);
    $this->superAdmin = createTestUserWithPermissions(['super_admin']);
    $this->noPermissionUser = User::factory()->create();

    // Create some dummy data
    $this->asset = Asset::factory()->create();
    $this->approvalRequest = ApprovalRequest::factory()->create([
        'approvable_type' => Asset::class,
        'approvable_id' => $this->asset->id,
    ]);

    $this->log1 = ApprovalAuditLog::factory()->create([
        'approval_request_id' => $this->approvalRequest->id,
        'approvable_type' => Asset::class,
        'approvable_id' => $this->asset->id,
        'event' => 'submitted',
        'actor_user_id' => $this->user->id,
        'step_order' => 1,
        'created_at' => now()->subDays(2),
    ]);

    $this->log2 = ApprovalAuditLog::factory()->create([
        'approval_request_id' => $this->approvalRequest->id,
        'approvable_type' => Asset::class,
        'approvable_id' => $this->asset->id,
        'event' => 'step_approved',
        'actor_user_id' => $this->superAdmin->id,
        'step_order' => 1,
        'created_at' => now()->subDays(1),
    ]);
});

describe('index', function () {
    it('breaks created_at ties by id so same-timestamp events keep a stable order', function () {
        $sameTime = now()->subHour();
        $first = ApprovalAuditLog::factory()->create([
            'approval_request_id' => $this->approvalRequest->id,
            'approvable_type' => Asset::class,
            'approvable_id' => $this->asset->id,
            'event' => 'completed',
            'actor_user_id' => $this->superAdmin->id,
            'step_order' => 1,
            'created_at' => $sameTime,
        ]);
        $second = ApprovalAuditLog::factory()->create([
            'approval_request_id' => $this->approvalRequest->id,
            'approvable_type' => Asset::class,
            'approvable_id' => $this->asset->id,
            'event' => 'step_approved',
            'actor_user_id' => $this->superAdmin->id,
            'step_order' => 1,
            'created_at' => $sameTime,
        ]);

        Sanctum::actingAs($this->user, ['*']);
        $response = getJson('/api/approval-audit-trail?sort_by=created_at&sort_direction=desc');
        $response->assertOk();

        $ids = collect($response->json('data'))->pluck('id')->all();
        expect(array_search($second->id, $ids, true))->toBeLessThan(array_search($first->id, $ids, true));
    });

    it('requires authentication', function () {
        getJson('/api/approval-audit-trail')->assertUnauthorized();
    });

    it('denies access without permission', function () {
        Sanctum::actingAs($this->noPermissionUser, ['*']);
        getJson('/api/approval-audit-trail')
            ->assertForbidden();
    });

    it('allows access with permission', function () {
        Sanctum::actingAs($this->user, ['*']);
        getJson('/api/approval-audit-trail')
            ->assertOk();
    });

    it('returns json data when requested', function () {
        Sanctum::actingAs($this->user, ['*']);
        getJson('/api/approval-audit-trail')
            ->assertOk()
            ->assertJson(function (AssertableJson $json) {
                $json->has('data', 2)
                    ->has('meta')
                    ->has('links')
                    ->etc();
            });
    });

    it('can filter by event', function () {
        Sanctum::actingAs($this->user, ['*']);
        getJson('/api/approval-audit-trail?event=submitted')
            ->assertOk()
            ->assertJson(function (AssertableJson $json) {
                $json->has('data', 1)
                    ->where('data.0.event', 'submitted')
                    ->etc();
            });
    });

    it('can filter by actor', function () {
        Sanctum::actingAs($this->user, ['*']);
        getJson('/api/approval-audit-trail?actor_user_id=' . $this->superAdmin->id)
            ->assertOk()
            ->assertJson(function (AssertableJson $json) {
                $json->has('data', 1)
                    ->where('data.0.actor_user_id', $this->superAdmin->id)
                    ->etc();
            });
    });

    it('sorts by actor within a date range', function (array $range, array $expected) {
        aatcSeedUserSortRows($this->approvalRequest);
        Sanctum::actingAs($this->user, ['*']);

        $listed = fn (string $direction): array => getJson('/api/approval-audit-trail?' . http_build_query([
            ...$range, 'sort_by' => 'actor_user_id', 'sort_direction' => $direction,
        ]))->assertOk()->json('data.*.user_agent');

        expect($listed('asc'))->toBe($expected)
            ->and($listed('desc'))->toBe(array_reverse($expected));
    })->with('user sort date ranges');
});

describe('export', function () {
    it('requires authentication', function () {
        postJson('/api/approval-audit-trail/export')->assertUnauthorized();
    });

    it('denies access without permission', function () {
        Sanctum::actingAs($this->noPermissionUser, ['*']);
        postJson('/api/approval-audit-trail/export')
            ->assertForbidden();
    });

    it('allows access with permission and exports data', function () {
        Sanctum::actingAs($this->user, ['*']);
        $response = postJson('/api/approval-audit-trail/export')
            ->assertOk()
            ->assertJsonStructure(['url', 'filename']);

        // Check file exists in storage
        $filename = $response->json('filename');
        Storage::disk('public')->assertExists('exports/' . $filename);
    });

    it('sorts by actor within a date range', function (array $range, array $expected) {
        Storage::fake('public');
        aatcSeedUserSortRows($this->approvalRequest);
        Sanctum::actingAs($this->user, ['*']);

        $filename = postJson('/api/approval-audit-trail/export', [...$range, 'sort_by' => 'actor_user_id', 'sort_direction' => 'asc'])
            ->assertOk()->json('filename');

        expect(array_column(array_slice(Excel::toArray(null, 'exports/' . $filename, 'public')[0], 1), 8))->toBe($expected);
    })->with('user sort date ranges');

    it('can export csv when requested', function () {
        Carbon::setTestNow('2026-04-04 10:15:00');
        Excel::fake();
        Storage::fake('public');

        Sanctum::actingAs($this->user, ['*']);

        $response = postJson('/api/approval-audit-trail/export', ['format' => 'csv'])
            ->assertOk()
            ->assertJsonStructure(['url', 'filename']);

        $filename = $response->json('filename');

        expect($filename)->toStartWith('approval_audit_trail_2026-04-04_10-15-00_');
        expect($filename)->toEndWith('.csv');

        Excel::assertStored('exports/' . $filename, 'public');
        Carbon::setTestNow();
    });
});
