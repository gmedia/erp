<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PivotReportDefinition;
use App\Models\PivotReportDelivery;
use App\Models\PivotReportSchedule;
use App\Models\User;
use App\Services\Pivot\DeliverScheduledPivotReportService;
use App\Support\Access\BranchScopeResolver;
use App\Support\ExportStorage;
use App\Support\Pivot\PivotDatasetRegistry;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoCustomFieldPivotSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('pivot-bi');

beforeEach(function (): void {
    config()->set('filesystems.export_disk', 'local');
    Storage::fake(ExportStorage::privateDiskName());
    Mail::fake();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Employee}
 */
function scheduledPivotUser(array $permissions = []): array
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return [$user, $employee];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function scheduledPivotEmployment(Employee $employee, Company $company, ?Branch $branch, array $overrides = []): Employment
{
    return Employment::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
        'employment_status' => 'active',
        'termination_date' => null,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $config
 */
function scheduledPivotDefinition(
    Company $company,
    ?User $owner,
    bool $isShared = true,
    array $config = [],
    string $name = 'Penjualan per Status',
): PivotReportDefinition {
    return PivotReportDefinition::query()->create([
        'company_id' => $company->id,
        'name' => $name,
        'dataset' => PivotDatasetRegistry::DATASET_SALES_ORDERS,
        'config' => array_merge([
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-31',
            'rows' => ['status'],
            'columns' => [],
            'metrics' => ['count'],
            'filters' => [],
        ], $config),
        'is_shared' => $isShared,
        'created_by' => $owner?->id,
    ]);
}

function scheduledPivotSalesOrder(
    Company $company,
    Branch $branch,
    string $status,
    string $grandTotal,
    ?string $orderDate = null,
): void {
    $orderDate ??= CarbonImmutable::now('Asia/Jakarta')->subDay()->toDateString();
    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
    ]);

    DB::table('sales_orders')->insert([
        'ulid' => strtolower((string) Str::ulid()),
        'order_number' => 'SO-' . strtoupper(Str::random(10)),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'order_date' => $orderDate,
        'billing_mode' => 'standard',
        'currency' => 'IDR',
        'subtotal' => $grandTotal,
        'discount_amount' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => $grandTotal,
        'billed_amount' => '0.00',
        'status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function scheduledPivotPayload(PivotReportDefinition $definition, array $recipientIds, array $overrides = []): array
{
    return array_merge([
        'name' => 'Ringkasan Penjualan Harian',
        'pivot_report_definition_id' => $definition->id,
        'branch_id' => null,
        'frequency' => PivotReportSchedule::FREQUENCY_DAILY,
        'run_hour_wib' => 7,
        'day_of_week' => null,
        'day_of_month' => null,
        'date_window' => PivotReportSchedule::WINDOW_YESTERDAY,
        'export_format' => PivotReportSchedule::FORMAT_CSV,
        'delivery_channels' => [PivotReportSchedule::CHANNEL_IN_APP],
        'recipient_user_ids' => $recipientIds,
        'is_active' => true,
    ], $overrides);
}

// --- BranchScopeResolver: terminated employee fail-closed -------------------------------------

test('allowedBranchIds fails closed for terminated employees while legacy no-employment stays compatible', function () {
    $company = Company::factory()->create(['is_default' => false]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $resolver = app(BranchScopeResolver::class);

    // Perusahaan non-default agar cabang legacy tidak bocor; beri view_all_companies
    // supaya pengujian fokus pada scope cabang (bukan fallback perusahaan default).
    [$legacyUser] = scheduledPivotUser(['view_all_companies']);
    expect($resolver->allowedBranchIds($legacyUser, $company->id))->toBe([$branchA->id, $branchB->id])
        ->and($resolver->strictAllowedBranchIds($legacyUser, $company->id))->toBe([]);

    [$historicalUser, $historicalEmployee] = scheduledPivotUser(['view_all_companies']);
    scheduledPivotEmployment($historicalEmployee, $company, $branchA, [
        'is_current' => false,
        'termination_date' => now()->subMonth()->toDateString(),
    ]);
    expect($resolver->allowedBranchIds($historicalUser, $company->id))->toBe([])
        ->and($resolver->strictAllowedBranchIds($historicalUser, $company->id))->toBe([]);

    [$terminatedUser, $terminatedEmployee] = scheduledPivotUser(['view_all_companies']);
    scheduledPivotEmployment($terminatedEmployee, $company, $branchA, [
        'termination_date' => now()->subDay()->toDateString(),
    ]);
    expect($resolver->allowedBranchIds($terminatedUser, $company->id))->toBe([$branchA->id])
        ->and($resolver->strictAllowedBranchIds($terminatedUser, $company->id))->toBe([]);

    [$activeUser, $activeEmployee] = scheduledPivotUser(['view_all_companies']);
    scheduledPivotEmployment($activeEmployee, $company, $branchA);
    expect($resolver->allowedBranchIds($activeUser, $company->id))->toBe([$branchA->id])
        ->and($resolver->strictAllowedBranchIds($activeUser, $company->id))->toBe([$branchA->id]);

    [$noBranchUser, $noBranchEmployee] = scheduledPivotUser(['view_all_companies']);
    scheduledPivotEmployment($noBranchEmployee, $company, null);
    expect($resolver->strictAllowedBranchIds($noBranchUser, $company->id))->toBe([]);

    [$adminUser, $adminEmployee] = scheduledPivotUser(['view_all_branches', 'view_all_companies']);
    scheduledPivotEmployment($adminEmployee, $company, $branchA);
    expect($resolver->strictAllowedBranchIds($adminUser, $company->id))->toBe([$branchA->id, $branchB->id]);
});

// --- API CRUD, ULID, permissions -------------------------------------------------------------

test('creates, updates, lists, and deletes schedules with ULID route keys', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
        'pivot_report.create',
        'pivot_report.edit',
        'pivot_report.delete',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);

    Sanctum::actingAs($owner, ['*']);

    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id], [
        'branch_id' => $branch->id,
    ]))->assertCreated();

    $ulid = $created->json('data.ulid');
    expect($ulid)->toHaveLength(26)
        ->and($created->json('data.owner_user_id'))->toBe($owner->id)
        ->and($created->json('data.recipient_user_ids'))->toBe([$recipient->id])
        ->and($created->json('data.next_run_at'))->not->toBeNull();

    getJson('/api/pivot-schedules')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $ulid);

    putJson("/api/pivot-schedules/{$ulid}", ['name' => 'Ringkasan Penjualan Harian Revisi'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Ringkasan Penjualan Harian Revisi');

    $schedule = PivotReportSchedule::query()->where('ulid', $ulid)->firstOrFail();
    putJson("/api/pivot-schedules/{$schedule->id}", ['name' => 'Numerik'])->assertNotFound();
    getJson("/api/pivot-schedules/{$schedule->id}/deliveries")->assertNotFound();

    deleteJson("/api/pivot-schedules/{$ulid}")->assertNoContent();
    expect(PivotReportSchedule::query()->whereKey($schedule->id)->exists())->toBeFalse();
});

test('requires pivot_report.schedule on non-GET routes and hides foreign-company schedules', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser(['pivot_report']);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);

    Sanctum::actingAs($owner, ['*']);
    postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id]))
        ->assertForbidden();

    [$ownerWithSchedulePermission, $ownerWithScheduleEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
    ]);
    scheduledPivotEmployment($ownerWithScheduleEmployee, $company, $branch);
    Sanctum::actingAs($ownerWithSchedulePermission, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id]))
        ->assertCreated();
    $ulid = $created->json('data.ulid');

    $otherCompany = Company::factory()->create();
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    [$otherOwner, $otherEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run', 'pivot_report.schedule']);
    scheduledPivotEmployment($otherEmployee, $otherCompany, $otherBranch);
    $otherDefinition = scheduledPivotDefinition($otherCompany, $otherOwner, true, [], 'Penjualan Lain');
    $foreign = PivotReportSchedule::query()->create([
        'company_id' => $otherCompany->id,
        'pivot_report_definition_id' => $otherDefinition->id,
        'owner_user_id' => $otherOwner->id,
        'branch_id' => $otherBranch->id,
        'name' => 'Jadwal Perusahaan Lain',
        'frequency' => PivotReportSchedule::FREQUENCY_DAILY,
        'run_hour_wib' => 7,
        'date_window' => PivotReportSchedule::WINDOW_YESTERDAY,
        'export_format' => PivotReportSchedule::FORMAT_CSV,
        'delivery_channels' => [PivotReportSchedule::CHANNEL_IN_APP],
        'recipient_user_ids' => [$otherOwner->id],
        'is_active' => true,
    ]);

    getJson("/api/pivot-schedules/{$foreign->ulid}/deliveries")->assertNotFound();
    putJson("/api/pivot-schedules/{$foreign->ulid}", ['name' => 'Diubah'])->assertNotFound();
    expect(PivotReportSchedule::query()->whereKey($foreign->id)->firstOrFail()->name)->toBe('Jadwal Perusahaan Lain');

    expect($ulid)->toHaveLength(26);
});

test('rejects schedule save when recipient is unauthorized or branch intersection is empty', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
        'view_all_branches',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branchA);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branchB);
    $privateDefinition = scheduledPivotDefinition($company, $owner, false);

    Sanctum::actingAs($owner, ['*']);

    postJson('/api/pivot-schedules', scheduledPivotPayload($privateDefinition, [$recipient->id]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('recipient_user_ids');

    $sharedDefinition = scheduledPivotDefinition($company, $owner, true, [], 'Penjualan Bersama');
    postJson('/api/pivot-schedules', scheduledPivotPayload($sharedDefinition, [$recipient->id], [
        'branch_id' => $branchA->id,
    ]))->assertStatus(422)->assertJsonValidationErrors('recipient_user_ids');

    $recipientEmployee->currentEmployment->forceFill([
        'termination_date' => now()->subDay()->toDateString(),
    ])->save();
    postJson('/api/pivot-schedules', scheduledPivotPayload($sharedDefinition, [$recipient->id], [
        'branch_id' => $branchB->id,
    ]))->assertStatus(422)->assertJsonValidationErrors('recipient_user_ids');
});

// --- Scope intersection & delivery runtime ----------------------------------------------------

test('delivers only rows inside owner and recipient branch scope intersection', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branchA = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Jakarta Pusat']);
    $branchB = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Bandung']);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
        'view_all_branches',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branchA);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branchB);
    $definition = scheduledPivotDefinition($company, $owner, true, [
        'rows' => ['branch'],
        'metrics' => ['sum:grand_total'],
    ]);

    scheduledPivotSalesOrder($company, $branchA, 'confirmed', '111.00');
    scheduledPivotSalesOrder($company, $branchB, 'confirmed', '222.00');

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id], [
        'branch_id' => $branchB->id,
        'delivery_channels' => [PivotReportSchedule::CHANNEL_IN_APP],
    ]))->assertCreated();
    $scheduleUlid = $created->json('data.ulid');

    postJson("/api/pivot-schedules/{$scheduleUlid}/run-now")->assertOk();

    $delivery = PivotReportDelivery::query()
        ->where('pivot_report_schedule_id', PivotReportSchedule::query()->where('ulid', $scheduleUlid)->value('id'))
        ->firstOrFail();

    expect($delivery->status)->toBe(PivotReportDelivery::STATUS_DELIVERED)
        ->and($delivery->effective_branch_ids_json)->toBe([$branchB->id])
        ->and($delivery->row_count)->toBe(1)
        ->and($delivery->storage_disk)->toBe(ExportStorage::privateDiskName());

    $content = Storage::disk($delivery->storage_disk)->get($delivery->storage_path);
    expect($content)->toContain('Cabang Bandung')
        ->toContain('222')
        ->not->toContain('Cabang Jakarta Pusat')
        ->not->toContain('111');

    $notification = DatabaseNotification::query()
        ->where('notifiable_id', $recipient->id)
        ->firstOrFail();
    expect($notification->data['target_url'])->toBe("/api/pivot-deliveries/{$delivery->ulid}/download");
});

test('records skipped_unauthorized for a private definition recipient and when branch scope is empty', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
        'view_all_branches',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branchA);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branchB);
    $definition = scheduledPivotDefinition($company, $owner, true);

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id], [
        'branch_id' => $branchB->id,
    ]))->assertCreated();
    $schedule = PivotReportSchedule::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

    $definition->update(['is_shared' => false]);

    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $privateDelivery = PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->firstOrFail();
    expect($privateDelivery->status)->toBe(PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED)
        ->and($privateDelivery->reason_code)->toBe('definition_forbidden')
        ->and($privateDelivery->storage_path)->toBeNull()
        ->and($privateDelivery->row_count)->toBe(0);

    // Paksa cabang jadwal ke cabang yang tidak diizinkan penerima (melewati validasi simpan).
    $schedule->forceFill(['branch_id' => $branchA->id])->save();
    $definition->update(['is_shared' => true]);

    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $branchDelivery = PivotReportDelivery::query()
        ->where('pivot_report_schedule_id', $schedule->id)
        ->orderByDesc('id')
        ->firstOrFail();
    expect($branchDelivery->status)->toBe(PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED)
        ->and($branchDelivery->reason_code)->toBe('branch_scope_empty')
        ->and($branchDelivery->storage_path)->toBeNull();
});

test('records skipped_unauthorized after permission revocation or recipient termination', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    $employment = scheduledPivotEmployment($recipientEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);
    scheduledPivotSalesOrder($company, $branch, 'confirmed', '50.00');

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id]))->assertCreated();
    $schedule = PivotReportSchedule::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    expect(PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->where('status', PivotReportDelivery::STATUS_DELIVERED)->count())->toBe(1);

    $recipientEmployee->permissions()->detach(Permission::query()->where('name', 'pivot_report.run')->value('id'));
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $revoked = PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->orderByDesc('id')->firstOrFail();
    expect($revoked->status)->toBe(PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED)
        ->and($revoked->reason_code)->toBe('recipient_unauthorized');

    $recipientEmployee->permissions()->sync(Permission::query()->whereIn('name', ['pivot_report', 'pivot_report.run'])->pluck('id')->all());
    $employment->forceFill(['termination_date' => now()->subDay()->toDateString()])->save();
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $terminated = PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->orderByDesc('id')->firstOrFail();
    expect($terminated->status)->toBe(PivotReportDelivery::STATUS_SKIPPED_UNAUTHORIZED)
        ->and($terminated->reason_code)->toBe('recipient_unauthorized');
});

// --- Download endpoint ------------------------------------------------------------------------

test('download endpoint is locked to the recipient with live active employment and RBAC', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branch);
    [$otherUser, $otherEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($otherEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);
    scheduledPivotSalesOrder($company, $branch, 'confirmed', '75.00');

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id]))->assertCreated();
    $schedule = PivotReportSchedule::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $delivery = PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->firstOrFail();

    Sanctum::actingAs($recipient, ['*']);
    $response = getJson("/api/pivot-deliveries/{$delivery->ulid}/download")->assertOk();
    expect($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->streamedContent())->toContain('confirmed');

    getJson("/api/pivot-deliveries/{$delivery->id}/download")->assertNotFound();

    Sanctum::actingAs($otherUser, ['*']);
    getJson("/api/pivot-deliveries/{$delivery->ulid}/download")->assertNotFound();

    $recipientEmployee->permissions()->detach(Permission::query()->where('name', 'pivot_report')->value('id'));
    Sanctum::actingAs($recipient, ['*']);
    getJson("/api/pivot-deliveries/{$delivery->ulid}/download")->assertForbidden();
});

// --- Formula neutralization in CSV and XLSX ---------------------------------------------------

test('neutralizes spreadsheet formula prefixes in both CSV and XLSX exports', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);
    scheduledPivotSalesOrder($company, $branch, '=SUM(1,2)', '10.00');

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id], [
        'export_format' => PivotReportSchedule::FORMAT_CSV,
    ]))->assertCreated();
    $schedule = PivotReportSchedule::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();

    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $csvDelivery = PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->firstOrFail();
    $csv = Storage::disk($csvDelivery->storage_disk)->get($csvDelivery->storage_path);
    $csvCells = [];
    foreach (preg_split('/\r\n|\n|\r/', trim((string) $csv)) as $line) {
        $csvCells[] = str_getcsv($line, ',', '"', '\\');
    }
    expect($csvCells[1][0] ?? null)->toBe("'=SUM(1,2)");

    $schedule->forceFill(['export_format' => PivotReportSchedule::FORMAT_XLSX])->save();
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertOk();
    $xlsxDelivery = PivotReportDelivery::query()
        ->where('pivot_report_schedule_id', $schedule->id)
        ->orderByDesc('id')
        ->firstOrFail();
    $xlsxPath = Storage::disk($xlsxDelivery->storage_disk)->path($xlsxDelivery->storage_path);
    $sheet = IOFactory::load($xlsxPath)->getActiveSheet();
    $cell = $sheet->getCell('A2');
    expect($cell->getValue())->toBe("'=SUM(1,2)")
        ->and($cell->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($cell->isFormula())->toBeFalse();
});

// --- Date window WIB resolution ---------------------------------------------------------------

test('resolves date windows in Asia/Jakarta WIB and never exceeds 366 days', function () {
    $service = app(DeliverScheduledPivotReportService::class);

    Carbon::setTestNow(Carbon::parse('2026-12-17 18:30:00', 'UTC')); // 2026-12-18 01:30 WIB
    expect($service->resolveDateWindow(PivotReportSchedule::WINDOW_YESTERDAY))
        ->toBe(['2026-12-17', '2026-12-17'])
        ->and($service->resolveDateWindow(PivotReportSchedule::WINDOW_LAST_7_DAYS))
        ->toBe(['2026-12-12', '2026-12-18'])
        ->and($service->resolveDateWindow(PivotReportSchedule::WINDOW_MONTH_TO_DATE))
        ->toBe(['2026-12-01', '2026-12-18'])
        ->and($service->resolveDateWindow(PivotReportSchedule::WINDOW_PREVIOUS_MONTH))
        ->toBe(['2026-11-01', '2026-11-30'])
        ->and($service->resolveDateWindow(PivotReportSchedule::WINDOW_QUARTER_TO_DATE))
        ->toBe(['2026-10-01', '2026-12-18']);

    Carbon::setTestNow(Carbon::parse('2027-01-01 00:30:00', 'Asia/Jakarta')); // 2026-12-31 17:30 UTC
    expect($service->resolveDateWindow(PivotReportSchedule::WINDOW_PREVIOUS_MONTH))
        ->toBe(['2026-12-01', '2026-12-31']);

    foreach (PivotReportSchedule::DATE_WINDOWS as $window) {
        [$from, $to] = $service->resolveDateWindow($window);
        expect(CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)))->toBeLessThanOrEqual(366);
    }
});

test('runtime delivery uses WIB yesterday window', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-17 18:30:00', 'UTC')); // WIB 2026-12-18
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);
    scheduledPivotSalesOrder($company, $branch, 'confirmed', '10.00', '2026-12-17');
    scheduledPivotSalesOrder($company, $branch, 'draft', '20.00', '2026-12-16');

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id], [
        'date_window' => PivotReportSchedule::WINDOW_YESTERDAY,
    ]))->assertCreated();
    postJson('/api/pivot-schedules/' . $created->json('data.ulid') . '/run-now')->assertOk();

    $delivery = PivotReportDelivery::query()->orderByDesc('id')->firstOrFail();
    $content = Storage::disk($delivery->storage_disk)->get($delivery->storage_path);
    expect($delivery->status)->toBe(PivotReportDelivery::STATUS_DELIVERED)
        ->and($content)->toContain('confirmed')
        ->not->toContain('draft');
});

// --- Scheduler command ------------------------------------------------------------------------

test('registers pivot-bi:dispatch-scheduled and delivers due schedules', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'pivot-bi:dispatch-scheduled'));
    expect($event)->not->toBeNull();

    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser([
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
    ]);
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$recipient, $recipientEmployee] = scheduledPivotUser(['pivot_report', 'pivot_report.run']);
    scheduledPivotEmployment($recipientEmployee, $company, $branch);
    $definition = scheduledPivotDefinition($company, $owner, true);
    scheduledPivotSalesOrder($company, $branch, 'confirmed', '15.00');

    Sanctum::actingAs($owner, ['*']);
    $created = postJson('/api/pivot-schedules', scheduledPivotPayload($definition, [$recipient->id]))->assertCreated();
    $schedule = PivotReportSchedule::query()->where('ulid', $created->json('data.ulid'))->firstOrFail();
    $schedule->forceFill(['next_run_at' => now()->subMinute()])->save();

    $this->artisan('pivot-bi:dispatch-scheduled')->assertSuccessful();

    $schedule->refresh();
    expect(PivotReportDelivery::query()->where('pivot_report_schedule_id', $schedule->id)->where('status', PivotReportDelivery::STATUS_DELIVERED)->count())->toBe(1)
        ->and($schedule->last_run_at)->not->toBeNull()
        ->and($schedule->next_run_at?->isFuture())->toBeTrue();
});

// --- Demo seeder idempotency & realistic data -------------------------------------------------

test('DemoCustomFieldPivotSeeder seeds idempotent schedules and deliveries without placeholder text', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    [$owner, $ownerEmployee] = scheduledPivotUser();
    $ownerEmployee->forceFill(['employee_id' => 'EMP-000001'])->save();
    scheduledPivotEmployment($ownerEmployee, $company, $branch);
    [$secondUser, $secondEmployee] = scheduledPivotUser();
    scheduledPivotEmployment($secondEmployee, $company, $branch);

    $this->seed(DemoCustomFieldPivotSeeder::class);
    $scheduleCount = PivotReportSchedule::query()->count();
    $deliveryCount = PivotReportDelivery::query()->count();

    expect($scheduleCount)->toBe(2)
        ->and($deliveryCount)->toBe(2)
        ->and(PivotReportDefinition::query()->count())->toBe(2);

    $this->seed(DemoCustomFieldPivotSeeder::class);

    expect(PivotReportSchedule::query()->count())->toBe($scheduleCount)
        ->and(PivotReportDelivery::query()->count())->toBe($deliveryCount);

    $visible = PivotReportSchedule::query()->pluck('name')->all();
    $visible = [...$visible, ...PivotReportDelivery::query()->pluck('reason_code')->filter()->all()];
    $visible = [...$visible, ...PivotReportDelivery::query()->pluck('storage_path')->filter()->all()];

    foreach ($visible as $value) {
        expect(strtolower((string) $value))->not->toMatch('/sample|dummy|test|contoh|lorem/');
    }

    $delivered = PivotReportDelivery::query()->where('status', PivotReportDelivery::STATUS_DELIVERED)->firstOrFail();
    expect($delivered->storage_disk)->toBe(ExportStorage::privateDiskName())
        ->and(Storage::disk($delivered->storage_disk)->exists($delivered->storage_path))->toBeTrue();

    expect(PivotReportSchedule::query()->where('is_active', true)->count())->toBe(2)
        ->and(PivotReportSchedule::query()->where('next_run_at', '<=', now())->count())->toBe(0)
        ->and($secondUser->id)->not->toBe($owner->id);
});
