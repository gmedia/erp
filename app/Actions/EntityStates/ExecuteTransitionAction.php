<?php

namespace App\Actions\EntityStates;

use App\Actions\AccountingPosting\PostAssetLossJournalAction;
use App\Models\Asset;
use App\Models\PipelineEntityState;
use App\Models\PipelineStateLog;
use App\Models\PipelineTransition;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Services\Budget\BudgetCommitmentChecker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExecuteTransitionAction
{
    public function __construct(
        protected EvaluateGuardAction $evaluateGuardAction,
        protected ExecuteTransitionActionsAction $executeTransitionActionsAction,
        protected PostAssetLossJournalAction $postAssetLossJournal
    ) {}

    /**
     * Execute a transition for a given entity state.
     *
     * @param  bool  $checkPermission  Bila false, `required_permission` transisi tidak diperiksa.
     *                                 Hanya untuk pemanggil yang sudah mengotorisasi aksinya sendiri
     *                                 lewat izin rute (mis. konversi CRM ke penawaran).
     * @return PipelineEntityState The updated entity state
     *
     * @throws ValidationException If transition is invalid
     */
    public function execute(
        PipelineEntityState $entityState,
        PipelineTransition $transition,
        Model $entity,
        ?string $comment = null,
        array $metadata = [],
        bool $checkPermission = true,
    ): PipelineEntityState {
        // 1. Validate the transition belongs to the entity's current pipeline schema
        if ($transition->pipeline_id !== $entityState->pipeline_id) {
            throw ValidationException::withMessages([
                'transition_id' => 'Transition does not belong to this pipeline.',
            ]);
        }

        // 2. Validate current state matches transition from_state
        if ($transition->from_state_id !== $entityState->current_state_id) {
            throw ValidationException::withMessages([
                'transition_id' => 'Current state does not allow this transition.',
            ]);
        }

        // 3. Check specific permission if defined
        if (
            $checkPermission
            && $transition->required_permission
            && ! auth()->user()?->employee?->hasPermission(
                $transition->required_permission,
            )
        ) {
            // Should be a 403 conceptually, but throwing as validation simplifies controller
            throw ValidationException::withMessages([
                'transition_id' => 'You do not have permission to execute this transition.',
            ]);
        }

        // 4. Evaluate Guards
        $guardFailures = $this->evaluateGuardAction->execute($transition, $entity);
        if (! empty($guardFailures)) {
            throw ValidationException::withMessages([
                'guards' => $guardFailures,
            ]);
        }

        return DB::transaction(function () use ($entityState, $transition, $entity, $comment, $metadata) {
            $fromStateId = $entityState->current_state_id;
            $transition->loadMissing('toState');
            $budgetWarnings = [];

            if (
                ($entity instanceof PurchaseRequest || $entity instanceof PurchaseOrder)
                && $transition->toState->code === 'pending_approval'
            ) {
                $budgetWarnings = app(BudgetCommitmentChecker::class)->evaluateForDocument($entity)['warnings'];
            }

            // 5. Update the entity state
            $entityState->update([
                'current_state_id' => $transition->to_state_id,
                'last_transitioned_by' => auth()->id(),
                'last_transitioned_at' => now(),
            ]);

            // 6. Execute Side-Effect Actions
            $actionResults = $this->executeTransitionActionsAction->execute($transition, $entity);

            // Aset yang menjadi hilang dijurnal rugi pelepasannya (#357, keputusan 3).
            if ($entity instanceof Asset && $entity->fresh()?->status === 'lost') {
                $this->postAssetLossJournal->execute($entity->fresh());
            }

            $logMetadata = array_merge($metadata, ['action_results' => $actionResults]);
            if ($budgetWarnings !== []) {
                $logMetadata['budget_warnings'] = $budgetWarnings;
            }

            // 7. Create State Log
            PipelineStateLog::create([
                'entity_type' => $entity->getMorphClass(),
                'entity_id' => $entity->getKey(),
                'pipeline_entity_state_id' => $entityState->id,
                'from_state_id' => $fromStateId,
                'to_state_id' => $transition->to_state_id,
                'transition_id' => $transition->id,
                'performed_by' => auth()->id(),
                'comment' => $comment,
                'metadata' => $logMetadata,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $entityState->fresh(['currentState']);
        });
    }
}
