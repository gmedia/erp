<?php

use App\Actions\Approvals\TriggerApprovalAction;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\NotificationPreference;
use App\Models\PurchaseRequest;
use App\Models\User;
use App\Notifications\GenericAppNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('approvals');

function triggerPurchaseApproval(string $flowCode, array $steps): mixed
{
    $flow = ApprovalFlow::factory()->create([
        'approvable_type' => PurchaseRequest::class,
        'code' => $flowCode,
        'is_active' => true,
        'conditions' => null,
    ]);

    foreach ($steps as $index => $step) {
        ApprovalFlowStep::factory()->create([
            'approval_flow_id' => $flow->id,
            'step_order' => $index + 1,
            'approver_type' => $step['approver_type'],
            'approver_user_id' => $step['approver_user_id'] ?? null,
        ]);
    }

    return app(TriggerApprovalAction::class)->execute(
        PurchaseRequest::factory()->create(),
        ['flow_code' => $flowCode],
    );
}

/**
 * GenericAppNotification implements ShouldQueue, so MailFake records NotificationService's
 * Mail::send() under queued mailables; merge both lists to count every send attempt.
 */
function genericApprovalMailsFor(string $email): int
{
    $matches = fn (GenericAppNotification $mail): bool => $mail->eventKey === 'approval.request.created'
        && $mail->recipientEmail === $email;

    return Mail::queued(GenericAppNotification::class, $matches)->count()
        + Mail::sent(GenericAppNotification::class, $matches)->count();
}

test('approval request creation sends exactly one email and one in-app notification per user approver', function () {
    Mail::fake();

    $submitter = User::factory()->create();
    $firstApprover = User::factory()->create();
    $secondApprover = User::factory()->create();
    Sanctum::actingAs($submitter, ['*']);

    $request = triggerPurchaseApproval('PR-SINGLE-MAIL', [
        ['approver_type' => 'user', 'approver_user_id' => $firstApprover->id],
        ['approver_type' => 'user', 'approver_user_id' => $secondApprover->id],
    ]);

    expect($request)->not->toBeNull();

    // Total outgoing mail across every mailable class: no second legacy email per approver.
    Mail::assertOutgoingCount(2);

    expect(genericApprovalMailsFor($firstApprover->email))->toBe(1)
        ->and(genericApprovalMailsFor($secondApprover->email))->toBe(1);

    foreach ([$firstApprover, $secondApprover] as $approver) {
        $inApp = DatabaseNotification::query()
            ->where('notifiable_id', $approver->id)
            ->where('dedupe_key', 'like', '%:database')
            ->get();

        expect($inApp)->toHaveCount(1)
            ->and($inApp[0]->data['event_key'])->toBe('approval.request.created');
    }
});

test('approver who disables the mail channel gets only the in-app notification', function () {
    Mail::fake();

    Sanctum::actingAs(User::factory()->create(), ['*']);

    $approver = User::factory()->create();
    NotificationPreference::create([
        'user_id' => $approver->id,
        'event_key' => 'approval.request.created',
        'channel' => 'mail',
        'enabled' => false,
    ]);

    triggerPurchaseApproval('PR-PREF-MAIL-OFF', [
        ['approver_type' => 'user', 'approver_user_id' => $approver->id],
    ]);

    Mail::assertNothingOutgoing();

    expect(DatabaseNotification::query()
        ->where('notifiable_id', $approver->id)
        ->where('dedupe_key', 'like', '%:database')
        ->count())->toBe(1);
});

test('approval request with non-user approver sends no email', function () {
    Mail::fake();

    Sanctum::actingAs(User::factory()->create(), ['*']);

    $request = triggerPurchaseApproval('PR-NO-APPROVER', [
        ['approver_type' => 'role', 'approver_user_id' => null],
    ]);

    expect($request)->not->toBeNull();

    Mail::assertNothingOutgoing();
});

test('user approver without an email address receives no email', function () {
    Mail::fake();

    Sanctum::actingAs(User::factory()->create(), ['*']);

    $approver = User::factory()->create();
    $approver->forceFill(['email' => ''])->save();

    $request = triggerPurchaseApproval('PR-NO-EMAIL', [
        ['approver_type' => 'user', 'approver_user_id' => $approver->id],
    ]);

    expect($request)->not->toBeNull();

    Mail::assertNothingOutgoing();
});
