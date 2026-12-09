<?php

use App\Models\ApprovalRequest;
use App\Models\Company;
use App\Models\CrmActivity;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\PayrollRun;
use App\Models\User;
use Database\Seeders\CrmDemoSeeder;
use Database\Seeders\HrmLeaveOvertimeDemoSeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\PayrollSampleDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\RefreshDatabaseSeededOnce;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabaseSeededOnce::class)->group('hrm-crm-demo-seeder');

// Seed dibagi antar test di berkas ini; reset agar berkas berikutnya memigrasi ulang.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

/** @return list<string> */
function hrmCrmStatuses(string $modelClass, string $column = 'status'): array
{
    return $modelClass::query()->distinct()->orderBy($column)->pluck($column)->all();
}

/** @return array<string, int> */
function hrmCrmRowCounts(): array
{
    $counts = [];

    foreach ([
        'leave_types', 'employee_leave_balances', 'leave_requests', 'overtime_requests', 'payroll_runs',
        'crm_leads', 'crm_opportunities', 'crm_activities', 'pipeline_entity_states', 'pipeline_state_logs',
        'approval_requests', 'document_sequences',
    ] as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

function hrmCrmAdmin(): User
{
    return User::query()->where('email', config('app.admin'))->firstOrFail();
}

it('mengisi seluruh jenis cuti standar dan saldo cuti', function () {
    expect(LeaveType::query()->pluck('code')->all())->toContain('ANNUAL', 'SICK', 'MATERNITY', 'MARRIAGE', 'UNPAID')
        ->and(EmployeeLeaveBalance::query()->count())->toBeGreaterThanOrEqual(12)
        ->and(EmployeeLeaveBalance::query()->where('used_days', '>', 0)->exists())->toBeTrue()
        ->and(EmployeeLeaveBalance::query()->where('pending_days', '>', 0)->exists())->toBeTrue();
});

it('mengisi seluruh tahap cuti, lembur, dan penggajian', function () {
    $workflow = ['approved', 'cancelled', 'draft', 'pending_approval', 'rejected'];

    expect(hrmCrmStatuses(LeaveRequest::class))->toBe($workflow)
        ->and(hrmCrmStatuses(OvertimeRequest::class))->toBe($workflow)
        ->and(hrmCrmStatuses(PayrollRun::class))->toBe(['approved', 'calculated', 'cancelled', 'draft', 'paid', 'pending_approval', 'posted', 'rejected']);
});

it('mengisi seluruh tahap prospek, peluang, dan aktivitas CRM', function () {
    expect(hrmCrmStatuses(CrmLead::class))->toBe(collect(CrmLead::STATUSES)->sort()->values()->all())
        ->and(hrmCrmStatuses(CrmOpportunity::class))->toBe(['lost', 'open', 'won'])
        ->and(hrmCrmStatuses(CrmOpportunity::class, 'stage'))->toBe(collect(CrmOpportunity::STAGES)->sort()->values()->all())
        ->and(hrmCrmStatuses(CrmActivity::class))->toBe(['cancelled', 'completed', 'planned']);
});

it('menautkan aktivitas ke prospek dan peluang, serta konversi prospek ke peluang dan pelanggan', function () {
    $types = CrmActivity::query()->distinct()->pluck('subject_type')->all();

    expect($types)->toContain((new CrmLead)->getMorphClass(), (new CrmOpportunity)->getMorphClass())
        ->and(CrmActivity::query()->whereNotNull('assigned_to')->exists())->toBeTrue();

    foreach (CrmLead::query()->where('status', CrmLead::STATUS_CONVERTED)->get() as $lead) {
        expect($lead->converted_customer_id)->not->toBeNull()
            ->and($lead->convertedOpportunity?->crm_lead_id)->toBe($lead->id);
    }

    foreach (CrmActivity::query()->get() as $activity) {
        expect($activity->subject)->not->toBeNull();
    }
});

it('menjaga peluang CRM konsisten: probabilitas, status final, pipeline, dan nilai desimal', function () {
    foreach (CrmOpportunity::query()->get() as $opportunity) {
        $final = in_array($opportunity->stage, [CrmOpportunity::STAGE_WON, CrmOpportunity::STAGE_LOST], true);

        expect($opportunity->probability)->toBe(CrmOpportunity::STAGE_PROBABILITIES[$opportunity->stage])
            ->and($opportunity->closed_at !== null)->toBe($final)
            ->and(bccomp((string) $opportunity->expected_amount, '0', 2))->toBe(1)
            ->and($opportunity->pipelineEntityState?->currentState?->code)->toBe($opportunity->stage);

        if ($opportunity->stage === CrmOpportunity::STAGE_LOST) {
            expect($opportunity->lost_reason)->not->toBeEmpty();
        }
    }
});

it('menyisakan peluang terbuka yang dapat ditindaklanjuti pada tahun berjalan', function () {
    $open = CrmOpportunity::query()->where('status', CrmOpportunity::STATUS_OPEN)->get();

    expect($open->count())->toBeGreaterThanOrEqual(6)
        ->and($open->pluck('stage')->unique()->count())->toBe(4);

    foreach ($open as $opportunity) {
        expect($opportunity->expected_close_date->year)->toBe(now()->year)
            ->and($opportunity->expected_close_date->isFuture() || $opportunity->expected_close_date->isToday())->toBeTrue();
    }
});

it('idempoten: menjalankan LeaveTypeSeeder, HrmLeaveOvertimeDemoSeeder, PayrollSampleDataSeeder, dan CrmDemoSeeder dua kali tidak menambah baris', function () {
    $before = hrmCrmRowCounts();

    foreach ([1, 2] as $run) {
        $this->seed(LeaveTypeSeeder::class);
        $this->seed(HrmLeaveOvertimeDemoSeeder::class);
        $this->seed(PayrollSampleDataSeeder::class);
        $this->seed(CrmDemoSeeder::class);
    }

    expect(hrmCrmRowCounts())->toBe($before);
});

it('hanya memakai satu perusahaan dan memberi ULID 26 karakter pada seluruh model ber-ULID yang di-seed', function () {
    expect(Company::query()->count())->toBe(1);

    foreach ([LeaveType::class, EmployeeLeaveBalance::class, LeaveRequest::class, OvertimeRequest::class, PayrollRun::class, CrmLead::class, CrmOpportunity::class, CrmActivity::class] as $model) {
        $ulids = $model::query()->pluck('ulid');

        expect($ulids)->not->toBeEmpty();

        foreach ($ulids as $ulid) {
            expect(strlen((string) $ulid))->toBe(26)
                ->and(Str::isUlid((string) $ulid))->toBeTrue();
        }
    }
});

it('tidak memuat kata terlarang atau merek di field yang terlihat pengguna', function () {
    $strings = [];

    foreach (LeaveType::query()->get() as $type) {
        array_push($strings, $type->code, $type->name);
    }

    foreach (LeaveRequest::query()->get() as $leave) {
        array_push($strings, $leave->request_number, (string) $leave->reason, (string) $leave->rejection_reason);
    }

    foreach (OvertimeRequest::query()->get() as $overtime) {
        array_push($strings, $overtime->request_number, (string) $overtime->reason, (string) $overtime->rejection_reason);
    }

    foreach (CrmLead::query()->get() as $lead) {
        array_push($strings, $lead->lead_number, $lead->company_name, $lead->contact_name, (string) $lead->address, (string) $lead->notes);
    }

    foreach (CrmOpportunity::query()->get() as $opportunity) {
        array_push($strings, $opportunity->opportunity_number, $opportunity->title, (string) $opportunity->lost_reason, (string) $opportunity->notes);
    }

    foreach (CrmActivity::query()->get() as $activity) {
        array_push($strings, $activity->title, (string) $activity->description);
    }

    expect($strings)->not->toBeEmpty();

    foreach ($strings as $value) {
        expect(strtolower($value))->not->toMatch('/dummy|sample|sampel|lorem|contoh|test|gmedia/');
    }
});

it('memakai BCMath murni: tanpa cast float atau Collection::sum pada seeder HRM dan CRM', function () {
    foreach (['CrmDemoSeeder', 'HrmLeaveOvertimeDemoSeeder', 'LeaveTypeSeeder', 'PayrollSampleDataSeeder'] as $seeder) {
        $source = (string) file_get_contents(database_path("seeders/{$seeder}.php"));

        expect($source)->not->toContain('(float)')
            ->and($source)->not->toContain('floatval')
            ->and($source)->not->toMatch('/->sum\(/');
    }
});

it('menjalankan aksi nyata pada data demo tanpa 422/403 (digulung balik per test)', function () {
    Sanctum::actingAs(hrmCrmAdmin(), ['*']);

    $lead = CrmLead::query()->where('status', CrmLead::STATUS_NEW)->orderBy('id')->firstOrFail();
    $opportunity = CrmOpportunity::query()->where('stage', CrmOpportunity::STAGE_QUALIFICATION)->orderBy('id')->firstOrFail();

    putJson("/api/crm-leads/{$lead->ulid}", ['status' => CrmLead::STATUS_CONTACTED])
        ->assertOk()
        ->assertJsonPath('data.status', CrmLead::STATUS_CONTACTED);

    postJson("/api/crm-opportunities/{$opportunity->ulid}/transition", ['to_stage' => CrmOpportunity::STAGE_NEEDS_ANALYSIS])
        ->assertOk()
        ->assertJsonPath('data.stage', CrmOpportunity::STAGE_NEEDS_ANALYSIS);

    expect($lead->refresh()->status)->toBe(CrmLead::STATUS_CONTACTED)
        ->and($opportunity->refresh()->stage)->toBe(CrmOpportunity::STAGE_NEEDS_ANALYSIS);
});

it('mengajukan cuti dan lembur draf demo tanpa 422/403 (digulung balik per test)', function () {
    Sanctum::actingAs(hrmCrmAdmin(), ['*']);

    $leave = LeaveRequest::query()->where('status', LeaveRequest::STATUS_DRAFT)->orderBy('id')->firstOrFail();
    $overtime = OvertimeRequest::query()->where('status', OvertimeRequest::STATUS_DRAFT)->orderBy('id')->firstOrFail();

    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();
    postJson("/api/overtime-requests/{$overtime->ulid}/submit")->assertOk();

    expect($leave->refresh()->status)->toBe(LeaveRequest::STATUS_PENDING_APPROVAL)
        ->and($overtime->refresh()->status)->toBe(OvertimeRequest::STATUS_PENDING_APPROVAL);
});

it('admin menyetujui cuti dan lembur pending_approval tanpa 422/403 (digulung balik per test)', function () {
    Sanctum::actingAs(hrmCrmAdmin(), ['*']);

    $leave = LeaveRequest::query()->where('status', LeaveRequest::STATUS_PENDING_APPROVAL)->orderBy('id')->firstOrFail();
    $overtime = OvertimeRequest::query()->where('status', OvertimeRequest::STATUS_PENDING_APPROVAL)->orderBy('id')->firstOrFail();

    postJson("/api/leave-requests/{$leave->ulid}/approve")->assertOk();
    postJson("/api/overtime-requests/{$overtime->ulid}/approve")->assertOk();

    expect($leave->refresh()->status)->toBe(LeaveRequest::STATUS_APPROVED)
        ->and($overtime->refresh()->status)->toBe(OvertimeRequest::STATUS_APPROVED);
});

it('manager.hr menyetujui payroll pending_approval lewat my-approvals tanpa 422/403 (digulung balik per test)', function () {
    $run = PayrollRun::query()->where('status', PayrollRun::STATUS_PENDING_APPROVAL)->orderBy('id')->firstOrFail();
    $approval = ApprovalRequest::query()
        ->where('approvable_type', $run->getMorphClass())
        ->where('approvable_id', $run->id)
        ->where('status', 'pending')
        ->firstOrFail();

    expect($approval->submitted_by)->not->toBe(hrmCrmAdmin()->id);

    Sanctum::actingAs(User::query()->where('email', 'manager.hr@example.com')->firstOrFail(), ['*']);
    postJson("/api/my-approvals/{$approval->id}/approve")->assertOk();

    expect($run->refresh()->status)->toBe(PayrollRun::STATUS_APPROVED);
});

it('admin memperbarui peluang terbuka dengan customer_id-nya dan peluang tidak menautkan pelanggan lintas cabang', function () {
    Sanctum::actingAs(hrmCrmAdmin(), ['*']);

    $opportunities = CrmOpportunity::query()->where('status', CrmOpportunity::STATUS_OPEN)->whereNotNull('customer_id')->orderBy('id')->get();

    expect($opportunities)->not->toBeEmpty();

    foreach ($opportunities as $opportunity) {
        expect($opportunity->customer->branch_id)->toBe($opportunity->branch_id);

        putJson("/api/crm-opportunities/{$opportunity->ulid}", [
            'title' => $opportunity->title,
            'customer_id' => $opportunity->customer_id,
        ])->assertOk();
    }
});

it('admin mengonversi prospek qualified dan menyelesaikan aktivitas planned tanpa 422/403 (digulung balik per test)', function () {
    Sanctum::actingAs(hrmCrmAdmin(), ['*']);

    $lead = CrmLead::query()->where('status', CrmLead::STATUS_QUALIFIED)->orderBy('id')->firstOrFail();
    $activity = CrmActivity::query()->where('status', CrmActivity::STATUS_PLANNED)->orderBy('id')->firstOrFail();

    postJson("/api/crm-leads/{$lead->ulid}/convert", ['create_opportunity' => true])
        ->assertOk()
        ->assertJsonPath('data.status', CrmLead::STATUS_CONVERTED);

    postJson("/api/crm-activities/{$activity->ulid}/complete")
        ->assertOk()
        ->assertJsonPath('data.status', CrmActivity::STATUS_COMPLETED);
});

it('aktivitas planned tidak dijadwalkan melewati akhir tahun berjalan', function () {
    $yearEnd = now()->endOfYear();

    foreach (CrmActivity::query()->where('status', CrmActivity::STATUS_PLANNED)->get() as $activity) {
        expect($activity->scheduled_at->lte($yearEnd))->toBeTrue();
    }
});

it('payroll paid memiliki urutan waktu approved < posted < paid dan jejak persetujuan di tahun yang sama', function () {
    $paid = PayrollRun::query()->where('status', PayrollRun::STATUS_PAID)->firstOrFail();

    expect($paid->approved_at->lt($paid->posted_at))->toBeTrue()
        ->and($paid->posted_at->lt($paid->paid_at))->toBeTrue();

    $approval = ApprovalRequest::query()
        ->where('approvable_type', $paid->getMorphClass())
        ->where('approvable_id', $paid->id)
        ->firstOrFail();

    expect($approval->completed_at->lte($paid->paid_at))->toBeTrue();
});
