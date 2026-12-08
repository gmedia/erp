<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Domain\Branch\BranchResolverRegistry;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Exceptions\ApiErrorException;
use App\Listeners\DispatchGenericNotification;
use App\Listeners\MirrorProjectTimesheetApprovalStatus;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectTask;
use App\Models\ProjectTimesheet;
use App\Models\User;
use App\Support\DocumentNumberResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('projects');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

const TS_WEEK = '2026-03-02'; // Senin

const TS_PERMISSIONS = ['project_timesheet', 'project_timesheet.create', 'project_timesheet.edit', 'project_timesheet.delete', 'project_timesheet.approve'];

/**
 * @param  list<string>  $permissions
 */
function tsUser(Branch $branch, array $permissions = TS_PERMISSIONS): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $user;
}

function tsEmployee(Branch $branch): Employee
{
    return tsUser($branch, [])->employee;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function tsEntry(Project $project, array $overrides = []): array
{
    return array_merge([
        'project_id' => $project->id,
        'work_date' => TS_WEEK,
        'hours' => '8',
        'description' => 'Implementasi modul gudang',
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $entries
 * @return array<string, mixed>
 */
function tsPayload(Employee $employee, array $entries, array $overrides = []): array
{
    return array_merge(['employee_id' => $employee->id, 'week_start_date' => TS_WEEK, 'entries' => $entries], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function tsSheet(Branch $branch, Employee $employee, array $overrides = []): ProjectTimesheet
{
    return ProjectTimesheet::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'employee_id' => $employee->id,
        'week_start_date' => TS_WEEK,
        'week_end_date' => '2026-03-08',
        ...$overrides,
    ]);
}

function tsApprovalRequest(ProjectTimesheet $sheet, User $approver, ?User $submitter = null): ApprovalRequest
{
    $flow = ApprovalFlow::factory()->create(['approvable_type' => ProjectTimesheet::class]);
    $flowStep = ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);

    $request = ApprovalRequest::factory()->create([
        'approval_flow_id' => $flow->id,
        'approvable_type' => ProjectTimesheet::class,
        'approvable_id' => $sheet->id,
        'status' => 'pending',
        'current_step_order' => 1,
        'submitted_by' => ($submitter ?? $approver)->id,
    ]);

    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    return $request;
}

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->manager = tsUser($this->branch);
    $this->employee = tsEmployee($this->branch);
    $this->project = Project::factory()->create(['branch_id' => $this->branch->id]);
    Sanctum::actingAs($this->manager, ['*']);
});

// --- CRUD & aturan minggu -------------------------------------------------

test('membuat timesheet menerbitkan nomor TS, ULID, rentang minggu, dan total BCMath dari tarif anggota', function () {
    ProjectMember::factory()->create([
        'project_id' => $this->project->id,
        'employee_id' => $this->employee->id,
        'hourly_cost_rate' => '75000.50',
        'hourly_bill_rate' => '150000.25',
    ]);

    $response = postJson('/api/project-timesheets', tsPayload($this->employee, [
        tsEntry($this->project, ['hours' => '7.5']),
        tsEntry($this->project, ['work_date' => '2026-03-03', 'hours' => '2.25', 'is_billable' => false]),
    ]))->assertCreated();

    expect($response->json('data.timesheet_number'))->toMatch('/^TS-\d{4}-\d{6}$/')
        ->and($response->json('data.ulid'))->toHaveLength(26)
        ->and($response->json('data.status'))->toBe('draft')
        ->and($response->json('data.week_end_date'))->toBe('2026-03-08')
        ->and($response->json('data.total_hours'))->toBe('9.75')
        ->and($response->json('data.total_billable_hours'))->toBe('7.50')
        ->and($response->json('data.total_cost_amount'))->toBe('731254.87')
        ->and($response->json('data.total_billable_amount'))->toBe('1125001.87')
        ->and($response->json('data.entries.0.hourly_cost_rate'))->toBe('75000.50');

    $sheet = ProjectTimesheet::query()->firstOrFail();
    expect($sheet->branch_id)->toBe($this->branch->id)
        ->and($sheet->company_id)->toBe($this->branch->company_id)
        ->and($sheet->created_by)->toBe($this->manager->id);
});

test('timesheet dibaca, difilter, diubah, dan dihapus lewat ULID', function () {
    $sheet = tsSheet($this->branch, $this->employee);

    getJson("/api/project-timesheets/{$sheet->ulid}")->assertOk()->assertJsonPath('data.ulid', $sheet->ulid);
    getJson('/api/project-timesheets?search=' . urlencode($sheet->timesheet_number))->assertOk()->assertJsonPath('meta.total', 1);
    getJson('/api/project-timesheets?status=approved')->assertOk()->assertJsonPath('meta.total', 0);
    getJson('/api/project-timesheets?employee_id=' . $this->employee->id . '&week_start_date=' . TS_WEEK)->assertOk()->assertJsonPath('meta.total', 1);

    putJson("/api/project-timesheets/{$sheet->ulid}", ['notes' => 'Catatan minggu ini', 'entries' => [tsEntry($this->project, ['hours' => '6'])]])
        ->assertOk()
        ->assertJsonPath('data.notes', 'Catatan minggu ini')
        ->assertJsonPath('data.total_hours', '6.00');

    getJson('/api/project-timesheets?project_id=' . $this->project->id)->assertOk()->assertJsonPath('meta.total', 1);

    deleteJson("/api/project-timesheets/{$sheet->ulid}")->assertNoContent();
    expect(ProjectTimesheet::query()->count())->toBe(0);
});

test('PUT metadata saja mempertahankan ID baris dan snapshot tarif tersimpan', function () {
    ProjectMember::factory()->create([
        'project_id' => $this->project->id,
        'employee_id' => $this->employee->id,
        'is_active' => true,
        'hourly_cost_rate' => '50000.00',
        'hourly_bill_rate' => '100000.00',
    ]);

    $ulid = postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project)]))->assertCreated()->json('data.ulid');
    $sheet = ProjectTimesheet::query()->where('ulid', $ulid)->firstOrFail();
    $before = $sheet->entries()->first();

    // Tarif anggota berubah setelah snapshot; update metadata tidak boleh menyalin ulang tarif baru.
    ProjectMember::query()->where('project_id', $this->project->id)->update(['hourly_cost_rate' => '99000.00', 'hourly_bill_rate' => '199000.00']);

    putJson("/api/project-timesheets/{$ulid}", ['notes' => 'Hanya catatan'])
        ->assertOk()
        ->assertJsonPath('data.notes', 'Hanya catatan');

    $after = $sheet->refresh()->entries()->get();

    expect($after)->toHaveCount(1)
        ->and($after->first()->id)->toBe($before->id)
        ->and((string) $after->first()->hourly_cost_rate)->toBe('50000.00')
        ->and((string) $after->first()->hourly_bill_rate)->toBe('100000.00')
        ->and((string) $sheet->total_cost_amount)->toBe('400000.00');
});

test('proyek dengan entri timesheet tidak dapat dihapus (422) dan entri tetap utuh', function () {
    $sheet = tsSheet($this->branch, $this->employee);
    $entry = $sheet->entries()->create(['project_id' => $this->project->id, 'work_date' => TS_WEEK, 'hours' => '8']);

    Sanctum::actingAs(tsUser($this->branch, ['project', 'project.delete']), ['*']);

    deleteJson("/api/projects/{$this->project->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'projects.has_timesheet_entries');

    expect(Project::query()->whereKey($this->project->id)->exists())->toBeTrue()
        ->and($sheet->entries()->whereKey($entry->id)->exists())->toBeTrue();
});

test('satu timesheet per karyawan per minggu: duplikat 422, minggu lain boleh', function () {
    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project)]))->assertCreated();

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project)]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('week_start_date');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['work_date' => '2026-03-09'])], ['week_start_date' => '2026-03-09']))
        ->assertCreated();
});

test('validasi: awal minggu bukan Senin, tanggal di luar minggu, jam nol atau > 24 ditolak 422', function () {
    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['work_date' => '2026-03-03'])], ['week_start_date' => '2026-03-03']))
        ->assertUnprocessable()->assertJsonValidationErrors('week_start_date');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['work_date' => '2026-03-09'])]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.work_date');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['hours' => '0'])]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.hours');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['hours' => '25'])]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.hours');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['hours' => '1e1'])]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.hours');

    expect(ProjectTimesheet::query()->count())->toBe(0);
});

test('total jam harian lintas baris dan proyek tidak boleh melebihi 24', function () {
    $other = Project::factory()->create(['branch_id' => $this->branch->id]);

    postJson('/api/project-timesheets', tsPayload($this->employee, [
        tsEntry($this->project, ['hours' => '16']),
        tsEntry($other, ['hours' => '8.5']),
    ]))->assertUnprocessable()->assertJsonValidationErrors('entries.1.hours');

    postJson('/api/project-timesheets', tsPayload($this->employee, [
        tsEntry($this->project, ['hours' => '16']),
        tsEntry($other, ['hours' => '8']),
    ]))->assertCreated();
});

test('tugas harus milik proyek baris: ketidakcocokan 422', function () {
    $foreignTask = ProjectTask::factory()->create(['project_id' => Project::factory()->create(['branch_id' => $this->branch->id])->id]);
    $ownTask = ProjectTask::factory()->create(['project_id' => $this->project->id]);

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['project_task_id' => $foreignTask->id])]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.project_task_id');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['project_task_id' => $ownTask->id])]))
        ->assertCreated()->assertJsonPath('data.entries.0.project_task_id', $ownTask->id);
});

test('proyek lintas cabang atau yang tidak ada ditolak 422 dengan pesan yang sama', function () {
    $otherBranchProject = Project::factory()->create(['branch_id' => Branch::factory()->create()->id]);

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($otherBranchProject)]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.project_id');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['project_id' => 999999])]))
        ->assertUnprocessable()->assertJsonValidationErrors('entries.0.project_id');
});

test('isolasi cabang: timesheet cabang lain 404 pada show/update/delete/submit dan tidak muncul di index', function () {
    $otherBranch = Branch::factory()->create();
    $other = tsSheet($otherBranch, tsEmployee($otherBranch));
    tsSheet($this->branch, $this->employee);

    getJson("/api/project-timesheets/{$other->ulid}")->assertNotFound();
    putJson("/api/project-timesheets/{$other->ulid}", ['week_start_date' => 'bogus'])->assertNotFound();
    deleteJson("/api/project-timesheets/{$other->ulid}")->assertNotFound();
    postJson("/api/project-timesheets/{$other->ulid}/submit")->assertNotFound();
    postJson("/api/project-timesheets/{$other->ulid}/reject", [])->assertNotFound();
    postJson("/api/project-timesheets/{$other->ulid}/approve")->assertNotFound();
    getJson('/api/project-timesheets')->assertOk()->assertJsonCount(1, 'data');

    // Karyawan cabang lain ditolak sebelum validasi (anti-oracle): 404, bukan 422.
    postJson('/api/project-timesheets', ['employee_id' => $other->employee_id, 'week_start_date' => 'bogus'])->assertNotFound();
});

test('izin ditegakkan: tanpa izin 403, hanya baca tidak bisa menulis atau menyetujui', function () {
    $sheet = tsSheet($this->branch, $this->employee, ['status' => 'submitted']);

    Sanctum::actingAs(tsUser($this->branch, []), ['*']);
    getJson('/api/project-timesheets')->assertForbidden();

    Sanctum::actingAs(tsUser($this->branch, ['project_timesheet']), ['*']);
    getJson('/api/project-timesheets')->assertOk();
    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project)]))->assertForbidden();
    putJson("/api/project-timesheets/{$sheet->ulid}", [])->assertForbidden();
    deleteJson("/api/project-timesheets/{$sheet->ulid}")->assertForbidden();
    postJson("/api/project-timesheets/{$sheet->ulid}/approve")->assertForbidden();
});

test('mengubah atau menghapus timesheet non-draft ditolak 422, ditolak boleh diubah', function () {
    $submitted = tsSheet($this->branch, $this->employee, ['status' => 'submitted']);

    putJson("/api/project-timesheets/{$submitted->ulid}", ['notes' => 'x'])->assertUnprocessable();
    deleteJson("/api/project-timesheets/{$submitted->ulid}")->assertUnprocessable();

    $rejected = tsSheet($this->branch, tsEmployee($this->branch), ['status' => 'rejected', 'rejection_reason' => 'Jam tidak sesuai']);
    putJson("/api/project-timesheets/{$rejected->ulid}", ['notes' => 'Diperbaiki'])->assertOk();
    deleteJson("/api/project-timesheets/{$rejected->ulid}")->assertUnprocessable();
});

// --- Lintas-cek HRM (baca saja) ------------------------------------------

test('cuti approved pada tanggal kerja memblokir 422 project_timesheet.overlaps_approved_leave', function () {
    LeaveRequest::factory()->create([
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'start_date' => '2026-03-03',
        'end_date' => '2026-03-04',
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['work_date' => '2026-03-04'])]))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'project_timesheet.overlaps_approved_leave');

    expect(ProjectTimesheet::query()->count())->toBe(0);

    // Cuti yang belum disetujui tidak memblokir; tanggal di luar cuti tidak memblokir.
    LeaveRequest::factory()->create([
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'start_date' => '2026-03-05',
        'end_date' => '2026-03-05',
        'status' => LeaveRequest::STATUS_PENDING_APPROVAL,
    ]);

    postJson('/api/project-timesheets', tsPayload($this->employee, [
        tsEntry($this->project, ['work_date' => '2026-03-05']),
        tsEntry($this->project, ['work_date' => '2026-03-06']),
    ]))->assertCreated();
});

test('cuti yang disetujui setelah draft dibuat memblokir submit, tanpa mengubah tabel HRM', function () {
    $created = postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project)]))->assertCreated();

    $leave = LeaveRequest::factory()->create([
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'start_date' => TS_WEEK,
        'end_date' => TS_WEEK,
        'status' => LeaveRequest::STATUS_APPROVED,
    ]);
    $before = $leave->fresh()->toArray();

    postJson('/api/project-timesheets/' . $created->json('data.ulid') . '/submit')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'project_timesheet.overlaps_approved_leave');

    expect($leave->fresh()->toArray())->toBe($before)
        ->and(ProjectTimesheet::query()->firstOrFail()->status)->toBe('draft');
});

test('absensi pada tanggal kerja otomatis ditautkan dan jam berlebih menghasilkan peringatan lunak', function () {
    $record = AttendanceRecord::factory()->create([
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'attendance_date' => TS_WEEK,
        'work_minutes' => 480,
    ]);
    $recordBefore = $record->fresh()->toArray();

    $response = postJson('/api/project-timesheets', tsPayload($this->employee, [
        tsEntry($this->project, ['hours' => '6']),
        tsEntry($this->project, ['hours' => '4']),
        tsEntry($this->project, ['work_date' => '2026-03-03', 'hours' => '3']),
    ]))->assertCreated();

    $entries = collect($response->json('data.entries'));

    // 10 jam tercatat vs 8 jam absensi: tertaut + peringatan; hari tanpa absensi: peringatan tanpa tautan.
    expect($entries->where('work_date', TS_WEEK)->pluck('attendance_record_id')->unique()->all())->toBe([$record->id])
        ->and($entries->where('work_date', TS_WEEK)->pluck('attendance_warning')->unique()->all())->toBe(['exceeds_attendance_hours'])
        ->and($entries->firstWhere('work_date', '2026-03-03')['attendance_record_id'])->toBeNull()
        ->and($entries->firstWhere('work_date', '2026-03-03')['attendance_warning'])->toBe('no_attendance_record')
        ->and(collect($response->json('data.attendance_warnings'))->pluck('code', 'work_date')->all())
        ->toBe([TS_WEEK => 'exceeds_attendance_hours', '2026-03-03' => 'no_attendance_record'])
        ->and($record->fresh()->toArray())->toBe($recordBefore);
});

test('jam sesuai absensi tidak menghasilkan peringatan', function () {
    AttendanceRecord::factory()->create([
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'attendance_date' => TS_WEEK,
        'work_minutes' => 480,
    ]);

    $response = postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['hours' => '8'])]))->assertCreated();

    expect($response->json('data.attendance_warnings'))->toBe([])
        ->and($response->json('data.entries.0.attendance_warning'))->toBeNull()
        ->and($response->json('data.entries.0.attendance_record_id'))->not->toBeNull();
});

test('mode ketat (flag permintaan) menolak 422 saat jam melebihi absensi atau absensi tidak ada', function () {
    AttendanceRecord::factory()->create([
        'employee_id' => $this->employee->id,
        'branch_id' => $this->branch->id,
        'attendance_date' => TS_WEEK,
        'work_minutes' => 240,
    ]);

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['hours' => '8'])], ['strict_attendance' => true]))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'project_timesheet.exceeds_attendance_hours');

    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['work_date' => '2026-03-03', 'hours' => '2'])], ['strict_attendance' => true]))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'project_timesheet.no_attendance_record');

    config(['projects.timesheet_strict_attendance' => true]);
    postJson('/api/project-timesheets', tsPayload($this->employee, [tsEntry($this->project, ['hours' => '8'])]))->assertUnprocessable();

    expect(ProjectTimesheet::query()->count())->toBe(0);
});

// --- Workflow, SoD, ApprovalFlow ------------------------------------------

test('tanpa flow aktif: submit lalu approve langsung oleh pihak ketiga, reject butuh alasan, rejected bisa diajukan ulang', function () {
    $sheet = tsSheet($this->branch, $this->employee);
    $sheet->entries()->create(['project_id' => $this->project->id, 'work_date' => TS_WEEK, 'hours' => '8']);

    postJson("/api/project-timesheets/{$sheet->ulid}/approve")->assertUnprocessable();

    postJson("/api/project-timesheets/{$sheet->ulid}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.submitted_by', $this->manager->id);

    $approver = tsUser($this->branch);
    Sanctum::actingAs($approver, ['*']);

    postJson("/api/project-timesheets/{$sheet->ulid}/reject", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
    postJson("/api/project-timesheets/{$sheet->ulid}/reject", ['reason' => 'Jam tidak sesuai laporan'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejected_by', $approver->id)
        ->assertJsonPath('data.rejection_reason', 'Jam tidak sesuai laporan');

    // Pengaju ulang adalah $approver; penyetuju akhir harus pihak lain.
    postJson("/api/project-timesheets/{$sheet->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.rejection_reason', null);

    $finalApprover = tsUser($this->branch);
    Sanctum::actingAs($finalApprover, ['*']);

    postJson("/api/project-timesheets/{$sheet->ulid}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approved_by', $finalApprover->id);

    postJson("/api/project-timesheets/{$sheet->ulid}/approve")->assertUnprocessable();
});

test('SoD langsung: pengaju dan karyawan pemilik dilarang menyetujui atau menolak (403)', function () {
    $owner = tsUser($this->branch);
    $sheet = tsSheet($this->branch, $owner->employee);
    $sheet->entries()->create(['project_id' => $this->project->id, 'work_date' => TS_WEEK, 'hours' => '8']);

    // $this->manager mengajukan; pemilik adalah karyawan lain.
    postJson("/api/project-timesheets/{$sheet->ulid}/submit")->assertOk();

    postJson("/api/project-timesheets/{$sheet->ulid}/approve")->assertForbidden()->assertJsonPath('error_code', 'approval.self_approval_forbidden');
    postJson("/api/project-timesheets/{$sheet->ulid}/reject", ['reason' => 'x'])->assertForbidden();

    Sanctum::actingAs($owner, ['*']);
    postJson("/api/project-timesheets/{$sheet->ulid}/approve")->assertForbidden()->assertJsonPath('error_code', 'approval.self_approval_forbidden');
    postJson("/api/project-timesheets/{$sheet->ulid}/reject", ['reason' => 'x'])->assertForbidden();

    expect($sheet->fresh()->status)->toBe('submitted');
});

test('forbidsSelfApprovalUserIds memuat submitted_by dan user karyawan, unik dan tanpa null', function () {
    $owner = tsUser($this->branch);
    $sheet = tsSheet($this->branch, $owner->employee, ['submitted_by' => $this->manager->id]);

    expect($sheet->forbidsSelfApprovalUserIds())->toEqualCanonicalizing([$this->manager->id, $owner->id]);

    $sheet->update(['submitted_by' => $owner->id]);
    expect($sheet->fresh()->forbidsSelfApprovalUserIds())->toBe([$owner->id]);

    $noUser = tsSheet($this->branch, Employee::factory()->create(['user_id' => null]), ['submitted_by' => null, 'week_start_date' => '2026-03-09', 'week_end_date' => '2026-03-15']);
    expect($noUser->forbidsSelfApprovalUserIds())->toBe([]);
});

test('ApprovalFlow aktif: submit membuat approval request dan menutup keputusan langsung', function () {
    $approver = tsUser($this->branch);
    $flow = ApprovalFlow::factory()->create(['approvable_type' => ProjectTimesheet::class, 'is_active' => true]);
    ApprovalFlowStep::factory()->create(['approval_flow_id' => $flow->id, 'step_order' => 1, 'approver_type' => 'user', 'approver_user_id' => $approver->id]);

    $sheet = tsSheet($this->branch, $this->employee);
    $sheet->entries()->create(['project_id' => $this->project->id, 'work_date' => TS_WEEK, 'hours' => '8']);

    postJson("/api/project-timesheets/{$sheet->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');

    $request = ApprovalRequest::query()->where('approvable_type', ProjectTimesheet::class)->where('approvable_id', $sheet->id)->firstOrFail();
    expect($request->branch_id)->toBe($this->branch->id)
        ->and($request->submitted_by)->toBe($this->manager->id);

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/project-timesheets/{$sheet->ulid}/approve")->assertUnprocessable()->assertJsonPath('error_code', 'project_timesheet.approval_flow_active');

    $step = $request->steps()->firstOrFail();
    app(ApproveApprovalRequestAction::class)->execute($request, $step, $approver->id, null);

    expect($sheet->fresh()->status)->toBe('approved')
        ->and($sheet->fresh()->approved_by)->toBe($approver->id)
        ->and($sheet->fresh()->approved_at)->not->toBeNull();
});

test('SoD via ApprovalFlow: pengaju dan karyawan pemilik ditolak ApproveApprovalRequestAction (403)', function () {
    $owner = tsUser($this->branch);
    $submitter = tsUser($this->branch);
    $sheet = tsSheet($this->branch, $owner->employee, ['submitted_by' => $submitter->id]);

    foreach ([$submitter, $owner] as $blocked) {
        $request = tsApprovalRequest($sheet, $blocked, $submitter);
        $step = $request->steps()->firstOrFail();

        try {
            app(ApproveApprovalRequestAction::class)->execute($request, $step, $blocked->id, null);
            $this->fail('Persetujuan sendiri harus ditolak.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(403)->and($e->errorCode)->toBe('approval.self_approval_forbidden');
        }

        expect($step->fresh()->status)->toBe('pending');
    }
});

test('inbox persetujuan tertunda menyembunyikan timesheet bagi pengaju dan karyawan pemilik, tetap tampil bagi pihak ketiga', function () {
    $owner = tsUser($this->branch);
    $submitter = tsUser($this->branch);
    $third = tsUser($this->branch);
    $sheet = tsSheet($this->branch, $owner->employee, ['status' => 'submitted', 'submitted_by' => $submitter->id]);

    // Satu request per kandidat penyetuju (step_order unik per flow), semuanya untuk timesheet yang sama.
    foreach ([$submitter, $owner, $third] as $user) {
        tsApprovalRequest($sheet, $user, $submitter);
    }

    expect(ApprovalRequestStep::query()->pendingInboxForUser($submitter->id)->count())->toBe(0)
        ->and(ApprovalRequestStep::query()->pendingInboxForUser($owner->id)->count())->toBe(0)
        ->and(ApprovalRequestStep::query()->pendingInboxForUser($third->id)->count())->toBe(1);
});

test('listener mirror: reject mengisi rejected_by/at/reason, final approve mengisi approved_by/at, perantara dan non-submitted diabaikan', function () {
    $approver = tsUser($this->branch);
    $listener = app(MirrorProjectTimesheetApprovalStatus::class);

    $rejected = tsSheet($this->branch, $this->employee, ['status' => 'submitted']);
    $listener->handle(new ApprovalRequestRejected(tsApprovalRequest($rejected, $approver), $approver->id, 'Proyek salah'));
    expect($rejected->fresh()->status)->toBe('rejected')
        ->and($rejected->fresh()->rejected_by)->toBe($approver->id)
        ->and($rejected->fresh()->rejected_at)->not->toBeNull()
        ->and($rejected->fresh()->rejection_reason)->toBe('Proyek salah');

    $approved = tsSheet($this->branch, tsEmployee($this->branch), ['status' => 'submitted']);
    $listener->handle(new ApprovalRequestApproved(tsApprovalRequest($approved, $approver), $approver->id, true));
    expect($approved->fresh()->status)->toBe('approved')->and($approved->fresh()->approved_by)->toBe($approver->id);

    $partial = tsSheet($this->branch, tsEmployee($this->branch), ['status' => 'submitted']);
    $listener->handle(new ApprovalRequestApproved(tsApprovalRequest($partial, $approver), $approver->id, false));
    expect($partial->fresh()->status)->toBe('submitted');

    $draft = tsSheet($this->branch, tsEmployee($this->branch));
    $listener->handle(new ApprovalRequestApproved(tsApprovalRequest($draft, $approver), $approver->id, true));
    expect($draft->fresh()->status)->toBe('draft');
});

test('lima registri: BranchResolver, DocumentNumberResolver, listener terdaftar, URL notifikasi ULID, riwayat approval', function () {
    $sheet = tsSheet($this->branch, $this->employee, ['status' => 'submitted']);
    $approver = tsUser($this->branch, ['pipeline']);

    $registry = app(BranchResolverRegistry::class);
    expect($registry->isRegistered(ProjectTimesheet::class))->toBeTrue()
        ->and($registry->resolve($sheet))->toBe($this->branch->id)
        ->and(app(DocumentNumberResolver::class)->resolve(ProjectTimesheet::class, $sheet->id))->toBe($sheet->timesheet_number);

    $listeners = app('events')->getListeners(ApprovalRequestApproved::class);
    expect(collect(app('events')->getListeners(ApprovalRequestRejected::class))->count())->toBeGreaterThan(0)
        ->and($listeners)->not->toBeEmpty();

    $request = tsApprovalRequest($sheet, $approver);
    $notifier = app(DispatchGenericNotification::class);
    $method = new ReflectionMethod($notifier, 'targetUrlFor');
    $method->setAccessible(true);
    expect($method->invoke($notifier, $request))->toBe('/projects/timesheets/' . $sheet->ulid);

    Sanctum::actingAs($approver, ['*']);
    $history = getJson('/api/entity-states/project_timesheet/' . $sheet->ulid . '/approvals')->assertOk();
    expect(collect($history->json('data'))->pluck('id')->all())->toContain($request->id);
});

// --- ESS -------------------------------------------------------------------

test('ESS: karyawan membuat, membaca, mengubah, mengirim, dan menghapus timesheet miliknya; employee_id klien diabaikan', function () {
    $user = tsUser($this->branch, ['ess']);
    Sanctum::actingAs($user, ['*']);

    $created = postJson('/api/ess/timesheets', [
        'week_start_date' => TS_WEEK,
        'entries' => [tsEntry($this->project)],
    ])->assertCreated();

    $ulid = $created->json('data.ulid');
    expect($created->json('data.employee_id'))->toBe($user->employee->id)
        ->and($created->json('data.status'))->toBe('draft');

    // employee_id dari klien tidak diterima sebagai identitas (aturan 'missing' tidak ada di ESS -> diabaikan).
    $victim = tsEmployee($this->branch);
    $spoofed = postJson('/api/ess/timesheets', [
        'employee_id' => $victim->id,
        'week_start_date' => '2026-03-09',
        'entries' => [tsEntry($this->project, ['work_date' => '2026-03-09'])],
    ]);
    expect($spoofed->status())->toBe(201)
        ->and($spoofed->json('data.employee_id'))->toBe($user->employee->id);

    getJson('/api/ess/timesheets')->assertOk()->assertJsonCount(2, 'data');
    getJson("/api/ess/timesheets/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);
    putJson("/api/ess/timesheets/{$ulid}", ['entries' => [tsEntry($this->project, ['hours' => '5'])]])->assertOk()->assertJsonPath('data.total_hours', '5.00');
    postJson("/api/ess/timesheets/{$ulid}/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
    deleteJson("/api/ess/timesheets/{$ulid}")->assertUnprocessable();
    deleteJson('/api/ess/timesheets/' . $spoofed->json('data.ulid'))->assertNoContent();
});

test('ESS IDOR: timesheet karyawan lain 404 pada show/update/delete/submit dan tidak ada di daftar', function () {
    $other = tsSheet($this->branch, tsEmployee($this->branch));
    $user = tsUser($this->branch, ['ess']);
    Sanctum::actingAs($user, ['*']);

    getJson("/api/ess/timesheets/{$other->ulid}")->assertNotFound();
    putJson("/api/ess/timesheets/{$other->ulid}", ['notes' => 'x'])->assertNotFound();
    deleteJson("/api/ess/timesheets/{$other->ulid}")->assertNotFound();
    postJson("/api/ess/timesheets/{$other->ulid}/submit")->assertNotFound();
    getJson('/api/ess/timesheets')->assertOk()->assertJsonCount(0, 'data');

    expect($other->fresh()->status)->toBe('draft');
});

test('ESS: user tanpa izin ess atau tanpa karyawan terhubung ditolak 403', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['*']);
    getJson('/api/ess/timesheets')->assertForbidden();

    Sanctum::actingAs(tsUser($this->branch, []), ['*']);
    getJson('/api/ess/timesheets')->assertForbidden();
});

test('ESS: pencarian ?search= menyaring daftar timesheet milik sendiri berdasarkan nomor atau catatan', function () {
    $user = tsUser($this->branch, ['ess']);
    Sanctum::actingAs($user, ['*']);

    $alpha = tsSheet($this->branch, $user->employee, ['notes' => 'Sprint gudang alfa']);
    $beta = tsSheet($this->branch, $user->employee, ['week_start_date' => '2026-03-09', 'week_end_date' => '2026-03-15', 'notes' => 'Sprint penjualan beta']);
    $foreign = tsSheet($this->branch, tsEmployee($this->branch), ['notes' => 'Sprint gudang milik orang lain']);

    getJson('/api/ess/timesheets')->assertOk()->assertJsonCount(2, 'data');

    $byNote = getJson('/api/ess/timesheets?search=' . urlencode('gudang'))->assertOk()->assertJsonCount(1, 'data');
    expect($byNote->json('data.0.ulid'))->toBe($alpha->ulid);

    $byNumber = getJson('/api/ess/timesheets?search=' . urlencode($beta->timesheet_number))->assertOk()->assertJsonCount(1, 'data');
    expect($byNumber->json('data.0.ulid'))->toBe($beta->ulid);

    // Milik karyawan lain tidak pernah muncul, dan karakter wildcard diperlakukan literal.
    getJson('/api/ess/timesheets?search=' . urlencode($foreign->timesheet_number))->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/ess/timesheets?search=' . urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/ess/timesheets?search=' . str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors('search');
});

test('ESS lookup: user dengan izin ess saja (tanpa project) memuat proyek dan tugas yang ia ikuti', function () {
    $user = tsUser($this->branch, ['ess']);
    Sanctum::actingAs($user, ['*']);
    $joined = Project::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Proyek Gudang Terpadu']);
    ProjectMember::factory()->create(['project_id' => $joined->id, 'employee_id' => $user->employee->id, 'is_active' => true]);
    $task = ProjectTask::factory()->create(['project_id' => $joined->id]);

    // Pastikan jalur admin memang tertutup untuk user ini.
    getJson('/api/projects')->assertForbidden();
    getJson("/api/projects/{$joined->ulid}/tasks")->assertForbidden();

    $projects = getJson('/api/ess/projects')->assertOk()->assertJsonPath('meta.total', 1);
    expect($projects->json('data.0.ulid'))->toBe($joined->ulid)
        ->and($projects->json('data.0.id'))->toBe($joined->id)
        ->and($projects->json('data.0'))->not->toHaveKeys(['contract_value', 'budget_amount']);

    getJson('/api/ess/projects?search=' . urlencode('Gudang'))->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/ess/projects?search=' . urlencode('tidak-ada'))->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/ess/projects?search=' . urlencode('%'))->assertOk()->assertJsonCount(0, 'data');
    getJson('/api/ess/projects?search=' . str_repeat('a', 101))->assertUnprocessable()->assertJsonValidationErrors('search');
    getJson('/api/ess/projects?search[]=x')->assertUnprocessable()->assertJsonValidationErrors('search');
    getJson('/api/ess/timesheets?search[]=x')->assertUnprocessable()->assertJsonValidationErrors('search');

    $tasks = getJson("/api/ess/projects/{$joined->ulid}/tasks")->assertOk()->assertJsonPath('meta.total', 1);
    expect($tasks->json('data.0.id'))->toBe($task->id)
        ->and($tasks->json('data.0.code'))->toBe($task->code);
});

test('ESS lookup: proyek bukan anggota, anggota nonaktif, lintas cabang, atau lintas perusahaan tidak terlihat (fail-closed)', function () {
    $user = tsUser($this->branch, ['ess']);
    Sanctum::actingAs($user, ['*']);
    $employeeId = $user->employee->id;

    $notMember = Project::factory()->create(['branch_id' => $this->branch->id]);

    $inactive = Project::factory()->create(['branch_id' => $this->branch->id]);
    ProjectMember::factory()->create(['project_id' => $inactive->id, 'employee_id' => $employeeId, 'is_active' => false]);

    $otherBranch = Branch::factory()->create(['company_id' => $this->branch->company_id]);
    $crossBranch = Project::factory()->create(['branch_id' => $otherBranch->id]);
    ProjectMember::factory()->create(['project_id' => $crossBranch->id, 'employee_id' => $employeeId, 'is_active' => true]);

    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $crossCompany = Project::factory()->create(['branch_id' => $this->branch->id, 'company_id' => $foreignCompany->id]);
    ProjectMember::factory()->create(['project_id' => $crossCompany->id, 'employee_id' => $employeeId, 'is_active' => true]);
    $foreignProject = Project::factory()->create(['branch_id' => $foreignBranch->id]);
    ProjectMember::factory()->create(['project_id' => $foreignProject->id, 'employee_id' => $employeeId, 'is_active' => true]);

    getJson('/api/ess/projects')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);

    foreach ([$notMember, $inactive, $crossBranch, $crossCompany, $foreignProject] as $hidden) {
        ProjectTask::factory()->create(['project_id' => $hidden->id]);
        getJson("/api/ess/projects/{$hidden->ulid}/tasks")->assertNotFound();
    }
});

test('ESS lookup: user tanpa izin ess ditolak 403 dan user ess tanpa karyawan/penempatan 404 seragam tanpa bocoran', function () {
    Sanctum::actingAs(tsUser($this->branch, ['project']), ['*']);
    getJson('/api/ess/projects')->assertForbidden();
    getJson("/api/ess/projects/{$this->project->ulid}/tasks")->assertForbidden();

    $loner = createTestUserWithPermissions(['ess']);
    Sanctum::actingAs($loner, ['*']);
    getJson('/api/ess/projects')->assertNotFound();
    getJson("/api/ess/projects/{$this->project->ulid}/tasks")->assertNotFound();
});

// --- Skema -----------------------------------------------------------------

test('migrasi 000063: down() menghapus tabel dan up() memulihkannya tanpa menyentuh izin', function () {
    $migration = app('files')->getRequire(database_path('migrations/2026_12_30_000063_create_project_timesheets_tables.php'));

    try {
        $migration->down();

        expect(Schema::hasTable('project_timesheets'))->toBeFalse()
            ->and(Schema::hasTable('project_timesheet_entries'))->toBeFalse();
    } finally {
        if (! Schema::hasTable('project_timesheets')) {
            $migration->up();
        }
    }

    expect(Schema::hasTable('project_timesheets'))->toBeTrue()
        ->and(Schema::hasColumn('project_timesheet_entries', 'attendance_warning'))->toBeTrue();

    RefreshDatabaseState::$migrated = false;
});
