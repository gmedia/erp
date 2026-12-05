<?php

namespace App\Actions\Approvals;

use App\Models\ApprovalRequestStep;
use App\Models\User;
use App\Support\DocumentNumberResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Inbox persetujuan milik seorang user (termasuk delegasi aktif).
 *
 * Tidak membaca Auth::* — caller wajib meneruskan user secara eksplisit,
 * sehingga aman dipanggil dari queue worker maupun tool Asisten AI.
 */
class ListMyPendingApprovalsAction
{
    public function __construct(
        private readonly ResolveApprovalStepActorAction $resolveActor,
        private readonly DocumentNumberResolver $resolver,
    ) {}

    /**
     * @return array{pending: Collection<int, ApprovalRequestStep>, approved: Collection<int, ApprovalRequestStep>, rejected: Collection<int, ApprovalRequestStep>, all: Collection<int, ApprovalRequestStep>}
     */
    public function execute(User $user): array
    {
        $userId = (int) $user->id;

        $inboxQuery = fn (): Builder => ApprovalRequestStep::with([
            'request.approvable',
            'request.submitter',
            'flowStep',
        ])->orderByDesc('updated_at')->orderByDesc('id');

        $pending = $inboxQuery()
            ->pendingInboxForUser($userId)
            ->get();

        $approvedByMe = $inboxQuery()
            ->where('status', 'approved')
            ->where('acted_by', $userId)
            ->get();

        $rejectedByMe = $inboxQuery()
            ->where('status', 'rejected')
            ->where('acted_by', $userId)
            ->get();

        $all = $inboxQuery()
            ->where(function ($query) use ($userId) {
                $query->where('acted_by', $userId)
                    ->orWhere(function ($pendingQuery) use ($userId) {
                        $pendingQuery->pendingInboxForUser($userId);
                    });
            })
            ->get();

        $lists = [$pending, $approvedByMe, $rejectedByMe, $all];

        // Flag steps the viewer acts on as a delegate (approver differs from viewer).
        foreach ($lists as $steps) {
            $steps->each(function (ApprovalRequestStep $step) use ($userId): void {
                $step->setAttribute('is_delegated', $this->resolveActor->delegatorFor($step, $userId) !== null);
            });
        }

        // Resolve every document number up front: one query per approvable type,
        // not one per step (avoids N+1 on the inbox lists).
        $this->resolver->preload(
            collect($lists)
                ->flatten(1)
                ->map(fn (ApprovalRequestStep $step) => [
                    $step->request->approvable_type,
                    $step->request->approvable_id,
                ]),
        );

        foreach ($lists as $steps) {
            $steps->each(function (ApprovalRequestStep $step): void {
                $step->request->setAttribute('document_number', $this->resolver->resolve(
                    $step->request->approvable_type,
                    $step->request->approvable_id,
                ));
            });
        }

        return [
            'pending' => $pending,
            'approved' => $approvedByMe,
            'rejected' => $rejectedByMe,
            'all' => $all,
        ];
    }
}
