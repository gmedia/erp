<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JobApplicant;
use App\Models\PersonalDataRequest;
use App\Models\Setting;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/PersonalDataFixtures.php';

uses(RefreshDatabase::class)->group('personal-data-requests');

beforeEach(function () {
    $this->company = pdrCompany();
    $this->customer = pdrCustomer();
});

it('records a request with a number, the person who recorded it, and a deadline of 72 clock hours', function () {
    $user = pdrActAs(PDR_PROCESS);
    $this->travelTo('2026-06-12 15:30:00');

    postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'access', ['received_at' => '2026-06-12T14:00:00Z']))
        ->assertCreated()
        ->assertJsonPath('data.status', 'received')
        ->assertJsonPath('data.subject.name', 'Ratna Kusumawati')
        ->assertJsonPath('data.steps.registered.by.id', $user->id)
        ->assertJsonPath('data.deadline_state', null);

    $request = PersonalDataRequest::query()->sole();

    // 12 Juni 2026 adalah Jumat: akhir pekan ikut dihitung.
    expect($request->request_number)->toBe('PDR-2026-000001')
        ->and($request->due_at->equalTo($request->received_at->copy()->addHours(72)))->toBeTrue()
        ->and($request->received_at->utc()->format('Y-m-d H:i'))->toBe('2026-06-12 14:00')
        ->and($request->subject_ulid)->toBe($this->customer->ulid);
});

it('uses the configured deadline hours for new requests only', function () {
    pdrActAs([...PDR_PROCESS, 'admin_setting', 'admin_setting.edit']);
    $first = postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'access'))->json('data.due_at');

    putJson('/api/admin-settings', ['personal_data_deadline_hours' => 0])->assertJsonValidationErrors('personal_data_deadline_hours');
    putJson('/api/admin-settings', ['personal_data_deadline_hours' => 48])->assertOk();
    expect(Setting::get('personal_data_deadline_hours'))->toBe(48);

    postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'access'))->assertCreated();
    $hours = PersonalDataRequest::query()->orderBy('id')->get()
        ->map(fn (PersonalDataRequest $request): int => (int) round($request->received_at->diffInHours($request->due_at)));

    expect($hours->all())->toBe([72, 48])
        ->and(PersonalDataRequest::query()->orderBy('id')->first()->due_at->toIso8601String())->toBe($first);
});

it('flags and filters requests that are due soon or overdue', function () {
    $request = pdrVerified('customer', $this->customer, 'access');
    $state = fn () => getJson("/api/personal-data-requests/{$request->ulid}")->assertOk()->json('data.deadline_state');
    $found = fn (string $deadline) => getJson("/api/personal-data-requests?deadline={$deadline}")->assertOk()->json('meta.total');

    expect($state())->toBeNull()->and($found('due_soon'))->toBe(0);

    $this->travel(49)->hours();
    expect($state())->toBe('due_soon')->and($found('due_soon'))->toBe(1)->and($found('overdue'))->toBe(0);

    $this->travel(24)->hours();
    expect($state())->toBe('overdue')->and($found('overdue'))->toBe(1)->and($found('due_soon'))->toBe(0);

    pdrPost($request, 'reject', ['rejection_reason' => 'Pemohon membatalkan.'])->assertOk()->assertJsonPath('data.deadline_state', null);
    expect($found('overdue'))->toBe(0);
});

it('requires a note of the identity check before anything else can happen', function () {
    pdrActAs(PDR_PROCESS);
    postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'access'))->assertCreated();
    $request = PersonalDataRequest::query()->sole();

    pdrPost($request, 'export')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.invalid_status');
    pdrPost($request, 'complete')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.invalid_status');
    pdrPost($request, 'verify')->assertJsonValidationErrors('verification_note');
    pdrPost($request, 'verify', ['verification_note' => 'KTP cocok dengan foto.'])->assertOk()->assertJsonPath('data.status', 'verified');
    pdrPost($request, 'verify', ['verification_note' => 'KTP cocok dengan foto.'])->assertUnprocessable();
});

it('completes a correction with a note of the change and then drops the requester contact', function () {
    pdrActAs(PDR_PROCESS);
    postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'correction', ['description' => null]))
        ->assertJsonValidationErrors('description');

    $request = pdrVerified('customer', $this->customer, 'correction');
    pdrPost($request, 'complete')->assertJsonValidationErrors('completion_note');
    pdrPost($request, 'complete', ['completion_note' => 'Nomor telepon diperbarui.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.completion_note', 'Nomor telepon diperbarui.')
        ->assertJsonPath('data.requester_name', null)
        ->assertJsonPath('data.requester_contact', null);

    expect($this->customer->refresh()->name)->toBe('Ratna Kusumawati');
});

it('rejects with a reason and keeps the contact until the requester has been told', function () {
    $request = pdrVerified('customer', $this->customer, 'deletion');

    pdrPost($request, 'reject')->assertJsonValidationErrors('rejection_reason');
    pdrPost($request, 'reject', ['rejection_reason' => 'Identitas tidak dapat dipastikan.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.notification_state', 'missing')
        ->assertJsonPath('data.requester_contact', 'ratna.kusumawati@example.com');

    pdrPost($request, 'notify', ['notified_at' => now()->subYear()->toIso8601String()])->assertJsonValidationErrors('notified_at');
    pdrPost($request, 'notify', ['notified_at' => now()->toIso8601String()])
        ->assertOk()
        ->assertJsonPath('data.notification_state', 'recorded')
        ->assertJsonPath('data.requester_contact', null);
    pdrPost($request, 'verify', ['verification_note' => 'KTP cocok dengan foto.'])->assertUnprocessable();
});

it('lets only a second person approve a deletion', function () {
    $both = pdrActAs([...PDR_PROCESS, ...PDR_APPROVE]);
    postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'deletion'))->assertCreated();
    $request = PersonalDataRequest::query()->sole();
    pdrPost($request, 'approve')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.invalid_status');

    // Orang kedua yang memeriksa identitas: pencatat dan pemeriksa sama-sama tidak boleh menyetujui.
    $verifier = pdrActAs([...PDR_PROCESS, ...PDR_APPROVE]);
    pdrPost($request, 'verify', ['verification_note' => 'KTP cocok dengan foto.'])->assertOk();

    foreach ([$both, $verifier] as $user) {
        Sanctum::actingAs($user);
        pdrPost($request, 'approve')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.second_person_required');
    }

    pdrActAs(PDR_APPROVE);
    pdrPost($request, 'execute')->assertUnprocessable()->assertJsonPath('error_code', 'personal_data.invalid_status');
    pdrPost($request, 'approve')->assertOk()->assertJsonPath('data.status', 'approved');
    expect($this->customer->refresh()->name)->toBe('Ratna Kusumawati');
});

it('keeps each step to its own request type', function () {
    $access = pdrVerified('customer', $this->customer, 'access');
    getJson("/api/personal-data-requests/{$access->ulid}/preview")->assertJsonPath('error_code', 'personal_data.type_mismatch');
    getJson("/api/personal-data-requests/{$access->ulid}/pdf")->assertJsonPath('error_code', 'personal_data.type_mismatch');
    pdrActAs(PDR_APPROVE);
    pdrPost($access, 'approve')->assertJsonPath('error_code', 'personal_data.type_mismatch');
    pdrPost($access, 'execute')->assertJsonPath('error_code', 'personal_data.type_mismatch');

    $deletion = pdrVerified('customer', $this->customer, 'deletion');
    pdrPost($deletion, 'export')->assertJsonPath('error_code', 'personal_data.type_mismatch');
    pdrPost($deletion, 'complete')->assertJsonPath('error_code', 'personal_data.type_mismatch');
    getJson("/api/personal-data-requests/{$deletion->ulid}/pdf")->assertJsonPath('error_code', 'personal_data.invalid_status');
});

it('separates viewing, processing, and approving', function () {
    $request = pdrVerified('customer', $this->customer, 'deletion');
    $url = "/api/personal-data-requests/{$request->ulid}";

    pdrActAs([]);
    getJson('/api/personal-data-requests')->assertForbidden();
    getJson("{$url}/preview")->assertForbidden();

    pdrActAs(PDR_VIEW);
    getJson('/api/personal-data-requests')->assertOk()->assertJsonPath('meta.total', 1);
    getJson($url)->assertOk();
    getJson('/api/personal-data-requests/subjects?subject_type=customer')->assertForbidden();
    postJson('/api/personal-data-requests', [])->assertForbidden();
    foreach (['verify', 'reject', 'complete', 'notify', 'export', 'approve', 'execute'] as $step) {
        pdrPost($request, $step)->assertForbidden();
    }

    pdrActAs(PDR_PROCESS);
    pdrPost($request, 'approve')->assertForbidden();
    pdrPost($request, 'execute')->assertForbidden();

    pdrActAs(PDR_APPROVE);
    pdrPost($request, 'reject')->assertForbidden();
    pdrPost($request, 'export')->assertForbidden();
});

it('hides requests and people of another company', function () {
    $other = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $other->id]);
    $former = Employee::factory()->create(['name' => 'Mantan Karyawan Lain', 'user_id' => null]);
    Employment::factory()->create(['employee_id' => $former->id, 'company_id' => $other->id, 'is_current' => false]);
    $foreign = [
        'customer' => Customer::factory()->create(['branch_id' => $branch->id, 'company_id' => $other->id]),
        'supplier' => Supplier::factory()->create(['branch_id' => $branch->id, 'company_id' => $other->id]),
        'job_applicant' => JobApplicant::factory()->create(['company_id' => $other->id]),
        'employee' => $former,
    ];

    pdrActAs(PDR_PROCESS);
    foreach ($foreign as $subjectType => $subject) {
        $names = getJson("/api/personal-data-requests/subjects?subject_type={$subjectType}&search=" . urlencode($subject->name))->assertOk()->json('data');
        expect($names)->toBe([]);

        $foreignAnswer = postJson('/api/personal-data-requests', pdrPayload($subjectType, $subject, 'access'))->assertUnprocessable()->json();
        $missingAnswer = postJson('/api/personal-data-requests', pdrPayload($subjectType, $subject, 'access', ['subject_id' => 99999999]))->json();
        expect($foreignAnswer)->toBe($missingAnswer);
    }

    $request = pdrVerified('customer', $this->customer, 'access');
    pdrActAs([...PDR_PROCESS, ...PDR_APPROVE], $other);
    getJson('/api/personal-data-requests')->assertOk()->assertJsonPath('meta.total', 0);
    getJson("/api/personal-data-requests/{$request->ulid}")->assertNotFound();
    pdrPost($request, 'export')->assertNotFound();
    pdrPost($request, 'reject', ['rejection_reason' => 'Bukan milik kami.'])->assertNotFound();
});

it('limits a branch user to requests and people of the own branch', function () {
    $branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $own = Customer::factory()->create(['branch_id' => $branch->id, 'name' => 'Pelanggan Cabang Sendiri']);
    $request = pdrVerified('customer', $this->customer, 'access');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, PDR_PROCESS));
    getJson('/api/personal-data-requests')->assertOk()->assertJsonPath('meta.total', 0);
    getJson("/api/personal-data-requests/{$request->ulid}")->assertNotFound();
    postJson('/api/personal-data-requests', pdrPayload('customer', $this->customer, 'access'))->assertJsonValidationErrors('subject_id');
    postJson('/api/personal-data-requests', pdrPayload('customer', $own, 'access'))->assertCreated();
    getJson('/api/personal-data-requests')->assertOk()->assertJsonPath('meta.total', 1);
});

it('accepts only the ulid in the url', function () {
    $request = pdrVerified('customer', $this->customer, 'access');

    getJson("/api/personal-data-requests/{$request->ulid}")->assertOk();
    getJson("/api/personal-data-requests/{$request->id}")->assertNotFound();
    getJson('/api/personal-data-requests/' . strtolower((string) Str::ulid()))->assertNotFound();
});

it('searches by request number and by name', function () {
    $request = pdrVerified('customer', $this->customer, 'access');

    foreach ([$request->request_number => 1, 'Kusumawati' => 1, 'Tidak Dikenal' => 0] as $search => $total) {
        getJson('/api/personal-data-requests?search=' . urlencode($search))->assertOk()->assertJsonPath('meta.total', $total);
    }

    getJson('/api/personal-data-requests?type=deletion')->assertOk()->assertJsonPath('meta.total', 0);
    getJson('/api/personal-data-requests?subject_type=customer&status=verified')->assertOk()->assertJsonPath('meta.total', 1);
});
