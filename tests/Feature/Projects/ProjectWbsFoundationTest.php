<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Project;
use App\Models\ProjectMember;
use App\Models\ProjectMilestone;
use App\Models\ProjectTask;
use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('projects');

const PRJ_ALL_PERMISSIONS = ['project', 'project.create', 'project.edit', 'project.delete'];

/**
 * Pengguna dengan izin proyek, terikat ke cabang lewat penempatan aktif (cakupan cabang berlaku).
 *
 * @param  list<string>  $permissions
 */
function prjUser(Branch $branch, array $permissions = PRJ_ALL_PERMISSIONS): User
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

/**
 * @return array<string, mixed>
 */
function prjPayload(Branch $branch, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branch->id,
        'name' => 'Implementasi Sistem Gudang',
        'billing_type' => 'fixed_price',
        'contract_value' => '150000000.00',
        'budget_amount' => '100000000',
        'start_date' => '2026-01-05',
        'target_end_date' => '2026-06-30',
    ], $overrides);
}

beforeEach(function () {
    $this->branch = Branch::factory()->create();
    $this->user = prjUser($this->branch);
    Sanctum::actingAs($this->user, ['*']);
});

// --- Project CRUD ---------------------------------------------------------

test('membuat proyek menerbitkan nomor PRJ dan ULID serta mengunci cabang dan company', function () {
    $response = postJson('/api/projects', prjPayload($this->branch))->assertCreated();

    expect($response->json('data.project_number'))->toMatch('/^PRJ-' . now()->format('Y') . '-\d{4}$/')
        ->and($response->json('data.ulid'))->toHaveLength(26)
        ->and($response->json('data.status'))->toBe('draft')
        ->and($response->json('data.budget_amount'))->toBe('100000000.00');

    $project = Project::query()->firstOrFail();
    expect($project->company_id)->toBe($this->branch->company_id)
        ->and($project->created_by)->toBe($this->user->id);

    $second = postJson('/api/projects', prjPayload($this->branch, ['name' => 'Renovasi Showroom']))->assertCreated();
    expect($second->json('data.project_number'))->not->toBe($response->json('data.project_number'));
});

test('proyek dibaca, diubah, dan dihapus lewat ULID', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);

    getJson("/api/projects/{$project->ulid}")->assertOk()->assertJsonPath('data.ulid', $project->ulid);
    getJson('/api/projects?search=' . urlencode($project->project_number))->assertOk()->assertJsonPath('meta.total', 1);

    putJson("/api/projects/{$project->ulid}", ['name' => 'Nama Baru', 'status' => 'active'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Nama Baru')
        ->assertJsonPath('data.status', 'active');

    deleteJson("/api/projects/{$project->ulid}")->assertNoContent();
    expect(Project::query()->count())->toBe(0);
});

test('PUT parsial dengan null eksplisit pada kolom NOT NULL ber-default tidak menjadi 500', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id, 'contract_value' => '5000.00']);

    putJson("/api/projects/{$project->ulid}", ['contract_value' => null, 'status' => null])->assertOk();

    expect($project->fresh()->contract_value)->toBe('5000.00')->and($project->fresh()->status)->toBe('draft');
});

test('proyek lintas cabang 404 pada show update delete dan tidak muncul di index', function () {
    $other = Project::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    Project::factory()->create(['branch_id' => $this->branch->id]);

    getJson("/api/projects/{$other->ulid}")->assertNotFound();
    // Cakupan cabang dicek SEBELUM validasi: body tidak valid tetap 404, bukan 422.
    putJson("/api/projects/{$other->ulid}", ['billing_type' => 'bogus'])->assertNotFound();
    deleteJson("/api/projects/{$other->ulid}")->assertNotFound();
    getJson('/api/projects')->assertOk()->assertJsonCount(1, 'data');
});

test('membuat proyek di cabang lain ditolak 403 sebelum validasi', function () {
    $otherBranch = Branch::factory()->create();

    postJson('/api/projects', prjPayload($otherBranch, ['billing_type' => 'bogus']))->assertForbidden();
});

test('izin ditegakkan: tanpa izin 403, hanya baca tidak boleh menulis', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);

    Sanctum::actingAs(prjUser($this->branch, []), ['*']);
    getJson('/api/projects')->assertForbidden();

    Sanctum::actingAs(prjUser($this->branch, ['project']), ['*']);
    getJson('/api/projects')->assertOk();
    postJson('/api/projects', prjPayload($this->branch))->assertForbidden();
    putJson("/api/projects/{$project->ulid}", ['name' => 'X'])->assertForbidden();
    deleteJson("/api/projects/{$project->ulid}")->assertForbidden();
    postJson("/api/projects/{$project->ulid}/tasks", ['code' => '1', 'name' => 'T'])->assertForbidden();
});

test('lampiran proyek dipromosikan lewat token chunk upload project_attachment', function () {
    Storage::fake('local');
    $upload = completedChunkedUpload($this->user, 'project_attachment', 'kontrak.pdf', 'application/pdf', '%PDF-1.4 kontrak');

    $response = postJson('/api/projects', prjPayload($this->branch, ['attachment_upload_id' => $upload->id]))->assertCreated();

    expect($response->json('data.attachment_path'))->toStartWith('projects/attachments/')
        ->and($upload->fresh()->used_at)->not->toBeNull();

    postJson('/api/projects', prjPayload($this->branch, ['attachment_upload_id' => $upload->id]))
        ->assertStatus(422)->assertJsonValidationErrors('attachment_upload_id');
});

test('token lampiran milik purpose lain atau pengguna lain ditolak 422', function () {
    Storage::fake('local');
    $wrongPurpose = completedChunkedUpload($this->user, 'expense_receipt', 'k.pdf', 'application/pdf', '%PDF');
    $otherOwner = completedChunkedUpload(User::factory()->create(), 'project_attachment', 'k.pdf', 'application/pdf', '%PDF');

    foreach ([$wrongPurpose->id, $otherOwner->id, 'bukan-token', str_repeat('A', 26)] as $token) {
        postJson('/api/projects', prjPayload($this->branch, ['attachment_upload_id' => $token]))
            ->assertStatus(422)->assertJsonValidationErrors('attachment_upload_id');
    }

    expect(Project::query()->count())->toBe(0)
        ->and(ChunkedUpload::query()->whereNotNull('used_at')->count())->toBe(0);
});

test('hapus proyek ditolak 422 bila memiliki tugas atau milestone sudah ditagih', function () {
    $withTask = Project::factory()->create(['branch_id' => $this->branch->id]);
    ProjectTask::factory()->create(['project_id' => $withTask->id]);

    deleteJson("/api/projects/{$withTask->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'projects.has_tasks');

    $withBilled = Project::factory()->create(['branch_id' => $this->branch->id]);
    ProjectMilestone::factory()->create(['project_id' => $withBilled->id, 'status' => 'billed']);

    deleteJson("/api/projects/{$withBilled->ulid}")->assertStatus(422)->assertJsonPath('error_code', 'projects.has_billed_milestones');
    expect(Project::query()->count())->toBe(2);
});

test('hapus proyek dengan milestone belum ditagih menghapus anak lewat cascade', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    ProjectMilestone::factory()->create(['project_id' => $project->id]);
    ProjectMember::factory()->create(['project_id' => $project->id]);

    deleteJson("/api/projects/{$project->ulid}")->assertNoContent();

    expect(ProjectMilestone::query()->count())->toBe(0)->and(ProjectMember::query()->count())->toBe(0);
});

// --- Validasi ketat ---------------------------------------------------------

test('validasi ketat proyek menolak notasi ilmiah, array, boolean, format tanggal, dan overflow', function () {
    $invalid = [
        ['contract_value' => '1e5'],
        ['budget_amount' => '12345678901234567.00'],
        ['budget_amount' => '10.123'],
        ['budget_amount' => '-5'],
        ['contract_value' => ['1']],
        ['start_date' => '05-01-2026'],
        ['start_date' => ['2026-01-01']],
        ['target_end_date' => '2026-02-30'],
        ['billing_type' => ['fixed_price']],
        ['billing_type' => true],
        ['name' => ['a']],
        ['name' => str_repeat('x', 161)],
        ['customer_id' => ['1']],
        ['customer_id' => true],
        ['customer_id' => '1e1'],
        ['customer_id' => 999999999],
        ['project_manager_id' => [[1]]],
        ['sales_order_id' => 999999999],
        ['currency_id' => 999999999],
        ['department_id' => false],
        ['status' => 'unknown'],
        ['attachment_upload_id' => ['x']],
        ['attachment_upload_id' => true],
        ['target_end_date' => '2025-01-01'],
    ];

    foreach ($invalid as $overrides) {
        $status = postJson('/api/projects', prjPayload($this->branch, $overrides))->status();
        $this->assertSame(422, $status, 'Payload seharusnya ditolak: ' . json_encode($overrides));
    }

    postJson('/api/projects', ['branch_id' => ['1'], 'name' => 'x', 'billing_type' => 'fixed_price'])->assertStatus(422);
    postJson('/api/projects', ['branch_id' => true, 'name' => 'x', 'billing_type' => 'fixed_price'])->assertStatus(422);
    postJson('/api/projects', [])->assertStatus(422)->assertJsonValidationErrors(['branch_id', 'name', 'billing_type']);
    expect(Project::query()->count())->toBe(0);
});

test('PUT proyek menolak branch_id, tanggal akhir sebelum mulai (memakai nilai tersimpan), dan array', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id, 'start_date' => '2026-03-01', 'target_end_date' => '2026-09-01']);

    putJson("/api/projects/{$project->ulid}", ['branch_id' => Branch::factory()->create()->id])->assertStatus(422);
    putJson("/api/projects/{$project->ulid}", ['target_end_date' => '2026-02-01'])->assertStatus(422)->assertJsonValidationErrors('target_end_date');
    putJson("/api/projects/{$project->ulid}", ['start_date' => '2026-10-01'])->assertStatus(422);
    putJson("/api/projects/{$project->ulid}", ['name' => ['x'], 'contract_value' => ['1']])->assertStatus(422);
    putJson("/api/projects/{$project->ulid}", ['actual_end_date' => '2026-02-28'])->assertStatus(422);
    putJson("/api/projects/{$project->ulid}", ['actual_end_date' => '2026-08-15', 'target_end_date' => null])->assertOk();
});

// --- WBS tasks --------------------------------------------------------------

test('CRUD tugas WBS dengan ULID, kode unik per proyek, dan sub-tugas', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);

    $root = postJson("/api/projects/{$project->ulid}/tasks", ['code' => '1', 'name' => 'Analisis', 'estimated_hours' => '40', 'budget_amount' => '2500000'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'todo')
        ->assertJsonPath('data.estimated_hours', '40.00');
    $rootId = $root->json('data.id');
    $rootUlid = $root->json('data.ulid');

    $child = postJson("/api/projects/{$project->ulid}/tasks", ['code' => '1.1', 'name' => 'Wawancara', 'parent_task_id' => $rootId])->assertCreated();

    postJson("/api/projects/{$project->ulid}/tasks", ['code' => '1', 'name' => 'Duplikat'])->assertStatus(422)->assertJsonValidationErrors('code');

    getJson("/api/projects/{$project->ulid}/tasks")->assertOk()->assertJsonCount(2, 'data');
    getJson("/api/projects/{$project->ulid}/tasks/{$rootUlid}")->assertOk()->assertJsonPath('data.code', '1');
    putJson("/api/projects/{$project->ulid}/tasks/{$rootUlid}", ['status' => 'in_progress', 'code' => '1'])->assertOk()->assertJsonPath('data.status', 'in_progress');

    deleteJson("/api/projects/{$project->ulid}/tasks/{$rootUlid}")->assertStatus(422)->assertJsonPath('error_code', 'projects.task_has_children');
    deleteJson("/api/projects/{$project->ulid}/tasks/{$child->json('data.ulid')}")->assertNoContent();
    deleteJson("/api/projects/{$project->ulid}/tasks/{$rootUlid}")->assertNoContent();
});

test('penjaga siklus WBS menolak self-parent dan A -> B -> A serta rantai panjang', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $a = ProjectTask::factory()->create(['project_id' => $project->id, 'code' => 'A']);
    $b = ProjectTask::factory()->create(['project_id' => $project->id, 'code' => 'B', 'parent_task_id' => $a->id]);
    $c = ProjectTask::factory()->create(['project_id' => $project->id, 'code' => 'C', 'parent_task_id' => $b->id]);

    putJson("/api/projects/{$project->ulid}/tasks/{$a->ulid}", ['parent_task_id' => $a->id])
        ->assertStatus(422)->assertJsonPath('error_code', 'projects.task_cycle');
    putJson("/api/projects/{$project->ulid}/tasks/{$a->ulid}", ['parent_task_id' => $b->id])
        ->assertStatus(422)->assertJsonPath('error_code', 'projects.task_cycle');
    putJson("/api/projects/{$project->ulid}/tasks/{$a->ulid}", ['parent_task_id' => $c->id])
        ->assertStatus(422)->assertJsonPath('error_code', 'projects.task_cycle');

    expect($a->fresh()->parent_task_id)->toBeNull();

    // Memindahkan C ke bawah A (bukan siklus) tetap diperbolehkan, dan melepas induk lewat null.
    putJson("/api/projects/{$project->ulid}/tasks/{$c->ulid}", ['parent_task_id' => $a->id])->assertOk();
    putJson("/api/projects/{$project->ulid}/tasks/{$c->ulid}", ['parent_task_id' => null])->assertOk();
    expect($c->fresh()->parent_task_id)->toBeNull();
});

test('parent_task_id lintas proyek ditolak 422 dan tugas proyek lain 404 di URL', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $other = Project::factory()->create(['branch_id' => $this->branch->id]);
    $foreign = ProjectTask::factory()->create(['project_id' => $other->id]);
    $own = ProjectTask::factory()->create(['project_id' => $project->id]);

    postJson("/api/projects/{$project->ulid}/tasks", ['code' => 'X', 'name' => 'Tugas', 'parent_task_id' => $foreign->id])
        ->assertStatus(422)->assertJsonValidationErrors('parent_task_id');
    putJson("/api/projects/{$project->ulid}/tasks/{$own->ulid}", ['parent_task_id' => $foreign->id])
        ->assertStatus(422)->assertJsonValidationErrors('parent_task_id');

    getJson("/api/projects/{$project->ulid}/tasks/{$foreign->ulid}")->assertNotFound();
    putJson("/api/projects/{$project->ulid}/tasks/{$foreign->ulid}", ['name' => 'Z'])->assertNotFound();
    deleteJson("/api/projects/{$project->ulid}/tasks/{$foreign->ulid}")->assertNotFound();
});

test('validasi ketat tugas WBS tidak pernah 500', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $base = ['code' => 'T1', 'name' => 'Tugas'];

    $invalid = [
        ['estimated_hours' => '1e3'],
        ['estimated_hours' => '123456789.00'],
        ['estimated_hours' => ['1']],
        ['budget_amount' => '1e5'],
        ['budget_amount' => ['1']],
        ['status' => 'done'],
        ['status' => ['todo']],
        ['parent_task_id' => ['1']],
        ['parent_task_id' => true],
        ['parent_task_id' => 'abc'],
        ['start_date' => '2026/01/01'],
        ['due_date' => ['2026-01-01']],
        ['sort_order' => -1],
        ['sort_order' => '1e2'],
        ['sort_order' => true],
        ['code' => ['x']],
        ['code' => str_repeat('c', 31)],
        ['name' => ['x']],
        ['start_date' => '2026-05-01', 'due_date' => '2026-04-01'],
    ];

    foreach ($invalid as $overrides) {
        postJson("/api/projects/{$project->ulid}/tasks", array_merge($base, $overrides))->assertStatus(422);
    }

    expect(ProjectTask::query()->count())->toBe(0);

    // null eksplisit pada kolom NOT NULL ber-default dibuang, bukan 500.
    postJson("/api/projects/{$project->ulid}/tasks", array_merge($base, ['status' => null, 'estimated_hours' => null, 'budget_amount' => null, 'sort_order' => null]))
        ->assertCreated()->assertJsonPath('data.status', 'todo')->assertJsonPath('data.sort_order', 0);
});

test('tugas WBS lintas cabang 404 sebelum validasi', function () {
    $other = Project::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $task = ProjectTask::factory()->create(['project_id' => $other->id]);

    getJson("/api/projects/{$other->ulid}/tasks")->assertNotFound();
    postJson("/api/projects/{$other->ulid}/tasks", [])->assertNotFound();
    putJson("/api/projects/{$other->ulid}/tasks/{$task->ulid}", ['status' => 'bogus'])->assertNotFound();
    deleteJson("/api/projects/{$other->ulid}/tasks/{$task->ulid}")->assertNotFound();
});

// --- Members ----------------------------------------------------------------

test('CRUD anggota proyek dengan guard unik komposit dan employee_id tidak dapat diubah', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $employee = Employee::factory()->create();

    $created = postJson("/api/projects/{$project->ulid}/members", ['employee_id' => $employee->id, 'role' => 'Developer', 'hourly_cost_rate' => '75000', 'hourly_bill_rate' => '150000.50'])
        ->assertCreated()
        ->assertJsonPath('data.role', 'Developer')
        ->assertJsonPath('data.hourly_bill_rate', '150000.50')
        ->assertJsonPath('data.is_active', true);
    $memberUlid = $created->json('data.ulid');

    postJson("/api/projects/{$project->ulid}/members", ['employee_id' => $employee->id])->assertStatus(422)->assertJsonValidationErrors('employee_id');

    // Karyawan yang sama boleh menjadi anggota proyek lain.
    $other = Project::factory()->create(['branch_id' => $this->branch->id]);
    postJson("/api/projects/{$other->ulid}/members", ['employee_id' => $employee->id])->assertCreated()->assertJsonPath('data.role', 'member');

    getJson("/api/projects/{$project->ulid}/members")->assertOk()->assertJsonCount(1, 'data');
    getJson("/api/projects/{$project->ulid}/members/{$memberUlid}")->assertOk();
    putJson("/api/projects/{$project->ulid}/members/{$memberUlid}", ['role' => 'Lead', 'is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);
    putJson("/api/projects/{$project->ulid}/members/{$memberUlid}", ['employee_id' => Employee::factory()->create()->id])->assertStatus(422);

    deleteJson("/api/projects/{$project->ulid}/members/{$memberUlid}")->assertNoContent();
    expect(ProjectMember::query()->where('project_id', $project->id)->count())->toBe(0);
});

test('validasi ketat anggota proyek dan 404 lintas proyek/cabang', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $employee = Employee::factory()->create();

    $invalid = [
        ['employee_id' => ['1']],
        ['employee_id' => true],
        ['employee_id' => 999999999],
        ['employee_id' => '1e1'],
        ['employee_id' => $employee->id, 'role' => ['x']],
        ['employee_id' => $employee->id, 'role' => str_repeat('r', 61)],
        ['employee_id' => $employee->id, 'hourly_cost_rate' => '1e5'],
        ['employee_id' => $employee->id, 'hourly_bill_rate' => ['1']],
        ['employee_id' => $employee->id, 'hourly_bill_rate' => '-1'],
        ['employee_id' => $employee->id, 'is_active' => ['1']],
        ['employee_id' => $employee->id, 'is_active' => 'maybe'],
    ];

    foreach ($invalid as $payload) {
        postJson("/api/projects/{$project->ulid}/members", $payload)->assertStatus(422);
    }

    postJson("/api/projects/{$project->ulid}/members", ['employee_id' => $employee->id, 'role' => null, 'hourly_cost_rate' => null, 'is_active' => null])
        ->assertStatus(201)->assertJsonPath('data.role', 'member');

    $foreignProject = Project::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $foreignMember = ProjectMember::factory()->create(['project_id' => $foreignProject->id]);
    $ownOther = Project::factory()->create(['branch_id' => $this->branch->id]);

    getJson("/api/projects/{$foreignProject->ulid}/members")->assertNotFound();
    putJson("/api/projects/{$foreignProject->ulid}/members/{$foreignMember->ulid}", ['role' => 'x'])->assertNotFound();
    getJson("/api/projects/{$ownOther->ulid}/members/{$foreignMember->ulid}")->assertNotFound();
    deleteJson("/api/projects/{$ownOther->ulid}/members/{$foreignMember->ulid}")->assertNotFound();
});

// --- Milestones -------------------------------------------------------------

test('CRUD milestone dengan sequence unik per proyek dan status billed tidak dapat diisi lewat API', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);

    $created = postJson("/api/projects/{$project->ulid}/milestones", ['sequence' => 1, 'name' => 'Termin 1', 'amount' => '30000000', 'percentage' => '20', 'due_date' => '2026-02-01'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.amount', '30000000.00')
        ->assertJsonPath('data.percentage', '20.00');
    $ulid = $created->json('data.ulid');

    postJson("/api/projects/{$project->ulid}/milestones", ['sequence' => 1, 'name' => 'Duplikat'])->assertStatus(422)->assertJsonValidationErrors('sequence');
    postJson("/api/projects/{$project->ulid}/milestones", ['sequence' => 2, 'name' => 'Ditagih', 'status' => 'billed'])->assertStatus(422)->assertJsonValidationErrors('status');

    // Sequence sama boleh di proyek lain.
    $other = Project::factory()->create(['branch_id' => $this->branch->id]);
    postJson("/api/projects/{$other->ulid}/milestones", ['sequence' => 1, 'name' => 'Termin 1'])->assertCreated();

    putJson("/api/projects/{$project->ulid}/milestones/{$ulid}", ['sequence' => 1, 'status' => 'achieved'])->assertOk()->assertJsonPath('data.status', 'achieved');
    getJson("/api/projects/{$project->ulid}/milestones")->assertOk()->assertJsonCount(1, 'data');
    getJson("/api/projects/{$project->ulid}/milestones/{$ulid}")->assertOk();
    deleteJson("/api/projects/{$project->ulid}/milestones/{$ulid}")->assertNoContent();
});

test('milestone yang sudah ditagih tidak dapat diubah atau dihapus', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $billed = ProjectMilestone::factory()->create(['project_id' => $project->id, 'sequence' => 1, 'status' => 'billed']);

    putJson("/api/projects/{$project->ulid}/milestones/{$billed->ulid}", ['name' => 'Ubah'])
        ->assertStatus(422)->assertJsonPath('error_code', 'projects.milestone_billed');
    deleteJson("/api/projects/{$project->ulid}/milestones/{$billed->ulid}")
        ->assertStatus(422)->assertJsonPath('error_code', 'projects.milestone_billed');
});

test('validasi ketat milestone dan 404 lintas cabang/proyek', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $base = ['sequence' => 5, 'name' => 'Termin'];

    $invalid = [
        ['sequence' => '1e1'],
        ['sequence' => ['1']],
        ['sequence' => true],
        ['sequence' => 0],
        ['sequence' => 10000],
        ['name' => ['x']],
        ['amount' => '1e5'],
        ['amount' => ['1']],
        ['amount' => '12345678901234567'],
        ['percentage' => '100.01'],
        ['percentage' => '1e1'],
        ['percentage' => '-1'],
        ['percentage' => ['5']],
        ['due_date' => '2026-13-01'],
        ['due_date' => ['2026-01-01']],
        ['status' => 'unknown'],
        ['status' => ['pending']],
    ];

    foreach ($invalid as $overrides) {
        postJson("/api/projects/{$project->ulid}/milestones", array_merge($base, $overrides))->assertStatus(422);
    }

    postJson("/api/projects/{$project->ulid}/milestones", array_merge($base, ['percentage' => '100', 'status' => null, 'amount' => null]))
        ->assertCreated()->assertJsonPath('data.percentage', '100.00')->assertJsonPath('data.status', 'pending');

    $foreign = Project::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $foreignMilestone = ProjectMilestone::factory()->create(['project_id' => $foreign->id]);
    $own = Project::factory()->create(['branch_id' => $this->branch->id]);

    postJson("/api/projects/{$foreign->ulid}/milestones", [])->assertNotFound();
    putJson("/api/projects/{$foreign->ulid}/milestones/{$foreignMilestone->ulid}", ['status' => 'bogus'])->assertNotFound();
    getJson("/api/projects/{$own->ulid}/milestones/{$foreignMilestone->ulid}")->assertNotFound();
    deleteJson("/api/projects/{$own->ulid}/milestones/{$foreignMilestone->ulid}")->assertNotFound();
});

// --- COA, setting GL, permission, report sections ---------------------------

test('CoaSeeder membuat akun proyek di bawah grup (bukan leaf) dan mengisi setting GL hanya bila kosong', function () {
    $this->seed(CoaSeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $account = fn (string $code): Account => Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->firstOrFail();

    $unbilled = $account('11410');
    expect($unbilled->parent->code)->toBe('11000')
        ->and($unbilled->level)->toBe(3)
        ->and($unbilled->type)->toBe('asset')
        ->and($unbilled->sub_type)->toBe('current_asset')
        ->and($unbilled->normal_balance)->toBe('debit');

    $revenue = $account('41300');
    expect($revenue->parent->code)->toBe('40000')->and($revenue->level)->toBe(2)->and($revenue->type)->toBe('revenue')->and($revenue->normal_balance)->toBe('credit');

    $cost = $account('51300');
    expect($cost->parent->code)->toBe('50000')->and($cost->level)->toBe(2)->and($cost->type)->toBe('expense')->and($cost->normal_balance)->toBe('debit');

    expect(Setting::get('project_unbilled_revenue_account_id'))->toBe((string) $unbilled->id)
        ->and(Setting::get('project_revenue_account_id'))->toBe((string) $revenue->id)
        ->and(Setting::get('project_direct_cost_account_id'))->toBe((string) $cost->id)
        ->and(Setting::get('project_labor_absorption_account_id'))->toBe((string) $account('52100')->id);

    // Konfigurasi admin tidak tertimpa seed ulang, dan akun tidak diduplikasi.
    Setting::set('project_revenue_account_id', (string) $account('41000')->id);
    $this->seed(CoaSeeder::class);

    expect(Setting::get('project_revenue_account_id'))->toBe((string) $account('41000')->id)
        ->and(Account::query()->where('coa_version_id', $coa->id)->where('code', '41300')->count())->toBe(1);
});

test('migrasi COA proyek idempoten: membuat akun, backfill setting kosong saja, dan merge report_sections', function () {
    $this->seed(CoaSeeder::class);
    $this->seed(ReportConfigurationSeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $revenueId = (string) Account::query()->where('coa_version_id', $coa->id)->where('code', '41300')->value('id');

    // Simulasikan instalasi lama: akun & setting belum ada, section tanpa kode proyek + kustomisasi pengguna.
    $custom = ReportSection::query()->where('code', 'operating_revenue')->firstOrFail();
    $custom->update(['account_codes' => ['41000', '41900', '99999']]);
    ReportSection::query()->where('code', 'cost_of_goods_sold')->update(['account_codes' => ['51000']]);
    Account::query()->whereIn('code', ['11410', '51300'])->delete();
    Setting::set('project_unbilled_revenue_account_id', '');
    Setting::set('project_revenue_account_id', '12345');

    $migration = require database_path('migrations/2026_12_30_000061_add_project_coa_and_report_sections.php');
    $migration->up();
    $migration->up();

    expect(Account::query()->where('coa_version_id', $coa->id)->whereIn('code', ['11410', '51300'])->count())->toBe(2)
        ->and(Setting::get('project_unbilled_revenue_account_id'))->toBe((string) Account::query()->where('coa_version_id', $coa->id)->where('code', '11410')->value('id'))
        ->and(Setting::get('project_revenue_account_id'))->toBe('12345')
        ->and($revenueId)->not->toBe('');

    expect(ReportSection::query()->where('code', 'operating_revenue')->firstOrFail()->account_codes)->toContain('41000', '41900', '99999', '41300')
        ->and(ReportSection::query()->where('code', 'cost_of_goods_sold')->firstOrFail()->account_codes)->toContain('51000', '51300')
        ->and(ReportConfiguration::query()->where('report_type', 'income_statement')->exists())->toBeTrue();
});

test('izin proyek terdaftar dengan parent di migrasi dan PermissionSeeder, setting GL kosong tersedia', function () {
    $names = ['project', 'project.create', 'project.edit', 'project.delete', 'project.bill', 'project.recognize_revenue',
        'project_timesheet', 'project_timesheet.create', 'project_timesheet.edit', 'project_timesheet.delete', 'project_timesheet.approve',
        'project_profitability_report'];

    expect(Permission::query()->whereIn('name', $names)->count())->toBe(12)
        ->and(Permission::query()->where('name', 'project.bill')->firstOrFail()->parent->name)->toBe('project');

    foreach (['project_unbilled_revenue_account_id', 'project_revenue_account_id', 'project_direct_cost_account_id', 'project_labor_absorption_account_id'] as $key) {
        expect(Setting::query()->where('key', $key)->exists())->toBeTrue();
    }

    // Migrasi dan seeder dapat dijalankan ulang tanpa duplikasi.
    DB::table('permissions')->whereIn('name', $names)->delete();
    $this->seed(PermissionSeeder::class);
    $this->seed(PermissionSeeder::class);

    expect(Permission::query()->whereIn('name', $names)->count())->toBe(12);
});

test('kunci pengaturan GL proyek tersimpan lewat Admin Settings dan menolak akun non-postable', function () {
    $this->seed(CoaSeeder::class);
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $leaf = Account::query()->where('coa_version_id', $coa->id)->where('code', '41300')->firstOrFail();
    $group = Account::query()->where('coa_version_id', $coa->id)->where('code', '40000')->firstOrFail();

    putJson('/api/admin-settings', ['project_revenue_account_id' => $leaf->id])->assertOk();

    getJson('/api/admin-settings')
        ->assertOk()
        ->assertJsonPath('settings.accounting.project_revenue_account_id', (string) $leaf->id)
        ->assertJsonPath('settings.accounting.project_revenue_account_label', 'Project & Service Revenue');

    foreach (['project_unbilled_revenue_account_id', 'project_revenue_account_id', 'project_direct_cost_account_id', 'project_labor_absorption_account_id'] as $key) {
        putJson('/api/admin-settings', [$key => $group->id])->assertUnprocessable()->assertJsonValidationErrors($key);
        putJson('/api/admin-settings', [$key => [$leaf->id]])->assertUnprocessable()->assertJsonValidationErrors($key);
        putJson('/api/admin-settings', [$key => 999999999])->assertUnprocessable()->assertJsonValidationErrors($key);
    }
});

// --- Perbaikan review PR #1076 ---------------------------------------------

test('POST proyek payload minimal mengembalikan default DB 0.00 pada respons 201', function () {
    $minimal = ['branch_id' => $this->branch->id, 'name' => 'Proyek Minimal', 'billing_type' => 'time_and_material'];

    $omitted = postJson('/api/projects', $minimal)->assertCreated();
    expect($omitted->json('data.contract_value'))->toBe('0.00')
        ->and($omitted->json('data.budget_amount'))->toBe('0.00');

    $explicitNull = postJson('/api/projects', [...$minimal, 'name' => 'Proyek Null', 'contract_value' => null, 'budget_amount' => null])->assertCreated();
    expect($explicitNull->json('data.contract_value'))->toBe('0.00')
        ->and($explicitNull->json('data.budget_amount'))->toBe('0.00');
});

test('PUT anggota dengan employee_id null atau string kosong ditolak 422 bukan 500', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);
    $member = ProjectMember::factory()->create(['project_id' => $project->id]);
    $employeeId = $member->employee_id;

    foreach ([null, ''] as $value) {
        putJson("/api/projects/{$project->ulid}/members/{$member->ulid}", ['employee_id' => $value])
            ->assertStatus(422)
            ->assertJsonValidationErrors('employee_id');
    }

    expect($member->fresh()->employee_id)->toBe($employeeId);
});

test('PUT proyek dengan branch_id null atau string kosong ditolak 422 bukan 500', function () {
    $project = Project::factory()->create(['branch_id' => $this->branch->id]);

    foreach ([null, ''] as $value) {
        putJson("/api/projects/{$project->ulid}", ['branch_id' => $value])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');
    }

    expect($project->fresh()->branch_id)->toBe($this->branch->id);
});

test('customer_id dan sales_order_id lintas cabang ditolak 422 pada POST dan PUT', function () {
    $otherBranch = Branch::factory()->create();
    $foreignCustomer = Customer::factory()->create(['branch_id' => $otherBranch->id]);
    $foreignOrder = SalesOrder::factory()->create(['branch_id' => $otherBranch->id, 'customer_id' => $foreignCustomer->id]);
    $ownCustomer = Customer::factory()->create(['branch_id' => $this->branch->id]);
    $ownOrder = SalesOrder::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $ownCustomer->id]);

    postJson('/api/projects', prjPayload($this->branch, ['customer_id' => $foreignCustomer->id]))
        ->assertStatus(422)->assertJsonValidationErrors('customer_id');
    postJson('/api/projects', prjPayload($this->branch, ['sales_order_id' => $foreignOrder->id]))
        ->assertStatus(422)->assertJsonValidationErrors('sales_order_id');

    $project = Project::factory()->create(['branch_id' => $this->branch->id]);

    putJson("/api/projects/{$project->ulid}", ['customer_id' => $foreignCustomer->id])
        ->assertStatus(422)->assertJsonValidationErrors('customer_id');
    putJson("/api/projects/{$project->ulid}", ['sales_order_id' => $foreignOrder->id])
        ->assertStatus(422)->assertJsonValidationErrors('sales_order_id');

    postJson('/api/projects', prjPayload($this->branch, ['customer_id' => $ownCustomer->id, 'sales_order_id' => $ownOrder->id]))
        ->assertCreated()
        ->assertJsonPath('data.customer.id', $ownCustomer->id);
    putJson("/api/projects/{$project->ulid}", ['customer_id' => $ownCustomer->id, 'sales_order_id' => $ownOrder->id])->assertOk();
});

test('filter customer_id index hanya menerima bilangan bulat positif', function () {
    Project::factory()->create(['branch_id' => $this->branch->id]);

    getJson('/api/projects?customer_id=1e1')->assertOk()->assertJsonCount(1, 'data');
    getJson('/api/projects?customer_id=0')->assertOk()->assertJsonCount(1, 'data');
});

test('mengganti lampiran proyek menghapus berkas lama setelah commit', function () {
    Storage::fake(config('uploads.disk'));
    $first = completedChunkedUpload($this->user, 'project_attachment', 'kontrak.pdf', 'application/pdf', '%PDF-1.4 satu');
    $created = postJson('/api/projects', prjPayload($this->branch, ['attachment_upload_id' => $first->id]))->assertCreated();
    $oldPath = $created->json('data.attachment_path');
    $disk = Storage::disk(PromoteChunkedUploadAction::diskFor('project_attachment'));
    expect($disk->exists($oldPath))->toBeTrue();

    $second = completedChunkedUpload($this->user, 'project_attachment', 'addendum.pdf', 'application/pdf', '%PDF-1.4 dua');
    $updated = putJson('/api/projects/' . $created->json('data.ulid'), ['attachment_upload_id' => $second->id])->assertOk();

    expect($updated->json('data.attachment_path'))->not->toBe($oldPath)
        ->and($disk->exists($oldPath))->toBeFalse()
        ->and($disk->exists($updated->json('data.attachment_path')))->toBeTrue();
});

test('migrasi COA proyek memakai COA aktif sebagai fallback saat COA 2026 Enhanced di-rename', function () {
    $this->seed(CoaSeeder::class);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $coa->update(['name' => 'COA Perusahaan', 'status' => 'active']);
    CoaVersion::query()->whereKeyNot($coa->id)->update(['status' => 'archived']);
    Setting::set('project_unbilled_revenue_account_id', '');

    $migration = require database_path('migrations/2026_12_30_000061_add_project_coa_and_report_sections.php');
    $migration->up();

    expect(Setting::get('project_unbilled_revenue_account_id'))
        ->toBe((string) Account::query()->where('coa_version_id', $coa->id)->where('code', '11410')->value('id'));
});
