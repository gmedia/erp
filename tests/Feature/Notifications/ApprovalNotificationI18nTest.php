<?php

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestCreated;
use App\Events\ApprovalRequestRejected;
use App\Listeners\DispatchGenericNotification;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\PurchaseRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class)->group('notifications');

beforeEach(function () {
    Mail::fake();
});

function notificationI18nInApp(User $user): DatabaseNotification
{
    return DatabaseNotification::query()
        ->where('notifiable_id', $user->id)
        ->where('dedupe_key', 'like', '%:database')
        ->latest('created_at')
        ->sole();
}

test('approved notification uses Indonesian title and translated document label on id locale', function () {
    app()->setLocale('id');

    $submitter = User::factory()->create();
    $pr = PurchaseRequest::factory()->create();
    $request = ApprovalRequest::factory()->create([
        'approvable_type' => PurchaseRequest::class,
        'approvable_id' => $pr->id,
        'submitted_by' => $submitter->id,
    ]);

    app(DispatchGenericNotification::class)->handle(new ApprovalRequestApproved($request, $submitter->id, true));

    $notification = notificationI18nInApp($submitter);

    expect($notification->data['title'])->toBe('Permintaan Anda telah disetujui')
        ->and($notification->data['body'])->toBe("Permintaan Pembelian #{$pr->id} telah disetujui.")
        ->and($notification->data['body'])->not->toContain('PurchaseRequest')
        ->and($notification->data['target_url'])->toBe("/purchase-requests/{$pr->ulid}");
});

test('rejected notification uses Indonesian reason label and handles blank reason cleanly', function () {
    app()->setLocale('id');

    $submitter = User::factory()->create();
    $pr = PurchaseRequest::factory()->create();
    $request = ApprovalRequest::factory()->create([
        'approvable_type' => PurchaseRequest::class,
        'approvable_id' => $pr->id,
        'submitted_by' => $submitter->id,
    ]);

    $listener = app(DispatchGenericNotification::class);
    $listener->handle(new ApprovalRequestRejected($request, $submitter->id, 'Anggaran cabang sudah habis'));

    $notification = notificationI18nInApp($submitter);
    expect($notification->data['title'])->toBe('Permintaan Anda ditolak')
        ->and($notification->data['body'])->toBe("Permintaan Pembelian #{$pr->id} ditolak. Alasan: Anggaran cabang sudah habis");

    DatabaseNotification::query()->where('notifiable_id', $submitter->id)->delete();

    $listener->handle(new ApprovalRequestRejected($request, $submitter->id, '   '));
    $blank = notificationI18nInApp($submitter);
    expect($blank->data['body'])->toBe("Permintaan Pembelian #{$pr->id} ditolak. Alasan: Tanpa alasan tercatat");
});

test('created notification uses Indonesian strings and humanized label for approver on id locale', function () {
    app()->setLocale('id');

    $approver = User::factory()->create();
    $pr = PurchaseRequest::factory()->create();
    $request = ApprovalRequest::factory()->create([
        'approvable_type' => PurchaseRequest::class,
        'approvable_id' => $pr->id,
    ]);

    $flowStep = ApprovalFlowStep::factory()->create([
        'step_order' => 1,
        'name' => 'Persetujuan Manajer',
        'approver_type' => 'user',
        'approver_user_id' => $approver->id,
    ]);
    ApprovalRequestStep::factory()->create([
        'approval_request_id' => $request->id,
        'approval_flow_step_id' => $flowStep->id,
        'step_order' => 1,
        'status' => 'pending',
    ]);

    app(DispatchGenericNotification::class)->handle(new ApprovalRequestCreated($request->fresh()));

    $notification = notificationI18nInApp($approver);
    expect($notification->data['title'])->toBe('Persetujuan baru menunggu tindakan Anda')
        ->and($notification->data['body'])->toBe("Permintaan Pembelian #{$pr->id} memerlukan persetujuan Anda.")
        ->and($notification->data['target_url'])->toBe('/my-approvals');
});

test('approval notifications keep English strings on en locale with humanized labels', function () {
    app()->setLocale('en');

    $submitter = User::factory()->create();
    $pr = PurchaseRequest::factory()->create();
    $request = ApprovalRequest::factory()->create([
        'approvable_type' => PurchaseRequest::class,
        'approvable_id' => $pr->id,
        'submitted_by' => $submitter->id,
    ]);

    $listener = app(DispatchGenericNotification::class);
    $listener->handle(new ApprovalRequestApproved($request, $submitter->id, true));

    $approved = notificationI18nInApp($submitter);
    expect($approved->data['title'])->toBe('Your request was approved')
        ->and($approved->data['body'])->toBe("Purchase Request #{$pr->id} has been approved.");

    DatabaseNotification::query()->where('notifiable_id', $submitter->id)->delete();

    $listener->handle(new ApprovalRequestRejected($request, $submitter->id, 'Budget limit'));
    $rejected = notificationI18nInApp($submitter);
    expect($rejected->data['title'])->toBe('Your request was rejected')
        ->and($rejected->data['body'])->toBe("Purchase Request #{$pr->id} was rejected. Reason: Budget limit");
});

test('notifications translation keys stay in parity between english and indonesian', function () {
    $en = json_decode((string) file_get_contents(lang_path('en/notifications.json')), true, 512, JSON_THROW_ON_ERROR);
    $id = json_decode((string) file_get_contents(lang_path('id/notifications.json')), true, 512, JSON_THROW_ON_ERROR);

    expect(array_diff(array_keys($en), array_keys($id)))->toBe([])
        ->and(array_diff(array_keys($id), array_keys($en)))->toBe([]);

    foreach ($en as $key => $enText) {
        expect($id[$key])->not->toBe($enText, "{$key} was not translated");
    }
});
