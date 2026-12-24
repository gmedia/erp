<?php

namespace App\Actions\TwoFactor;

use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Models\SecurityLog;
use App\Models\SocialLoginTicket;
use App\Models\User;
use App\Notifiables\SecurityLogEvent;
use App\Services\NotificationService;
use App\Support\Access\PermissionEscalation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;

/**
 * Lets an administrator turn off 2FA for a user who lost both the phone and the recovery codes.
 */
class ResetUserTwoFactorAction
{
    public function __construct(
        private readonly DisableTwoFactorAuthentication $disable,
        private readonly RecordSecurityLogAction $recorder,
        private readonly NotificationService $notifications,
    ) {
        // Intentionally empty. Dependencies are assigned via promoted properties.
    }

    /**
     * Separate from execute() because these refusals come before the administrator's password is checked.
     */
    public function ensureAllowed(User $actor, User $target): void
    {
        if ($actor->is($target)) {
            throw ApiErrorException::translated(422, 'two_factor.reset_self_forbidden', 'two_factor.reset_self_forbidden');
        }

        $targetPermissionIds = $target->employee?->permissions()->pluck('permissions.id')->all() ?? [];

        if (PermissionEscalation::missingFor($actor, $targetPermissionIds) !== []) {
            throw ApiErrorException::translated(
                403,
                'two_factor.reset_escalation_forbidden',
                'two_factor.reset_escalation_forbidden',
            );
        }
    }

    public function execute(User $actor, User $target, Request $request): void
    {
        $log = DB::transaction(function () use ($actor, $target, $request): SecurityLog {
            $locked = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();

            if (! $locked->hasConfirmedTwoFactor()) {
                throw ApiErrorException::translated(422, 'two_factor.not_enabled', 'two_factor.not_enabled');
            }

            ($this->disable)($locked);
            $locked->tokens()->delete();

            // With 2FA off, a social login ticket still waiting for its code could be exchanged without one.
            // Password login tickets need nothing here: LoginTwoFactorChallenge rejects them once 2FA is off.
            SocialLoginTicket::query()
                ->where('user_id', $locked->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => now()]);

            return $this->recorder->execute(
                SecurityLog::EVENT_TWO_FACTOR_RESET,
                userId: $locked->id,
                metadata: ['reset_by_user_id' => $actor->id],
                request: $request,
            );
        });

        // The reset is already committed, so a mail or notification failure is reported instead of answered as a 500.
        rescue(fn () => $this->notify($target, $log));
    }

    private function notify(User $target, SecurityLog $log): void
    {
        $this->notifications->send(new SecurityLogEvent(
            eventKey: 'security.two_factor_reset',
            // One log row per reset, so a later reset notifies again.
            dedupeIdentity: (string) $log->id,
            audience: collect([$target]),
            payload: [
                'title' => __('two_factor.reset_notification_title'),
                'body' => __('two_factor.reset_notification_body'),
            ],
            targetUrl: '/settings/two-factor',
        ));
    }
}
