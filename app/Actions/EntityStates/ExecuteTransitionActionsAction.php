<?php

namespace App\Actions\EntityStates;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Models\PipelineTransition;
use App\Models\PipelineTransitionAction;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class ExecuteTransitionActionsAction
{
    public function __construct(
        protected TriggerApprovalAction $triggerApprovalAction
    ) {}

    /**
     * Execute all actions defined for a specific transition on a given entity.
     *
     * @param  PipelineTransition  $transition  The transition being executed
     * @param  Model  $entity  The target entity
     * @return array Results of the executed actions
     *
     * @throws Exception if an action fails and on_failure policy is 'abort'
     */
    public function execute(PipelineTransition $transition, Model $entity): array
    {
        $actions = $transition->actions()->get(); // already ordered in relation
        $results = [];

        foreach ($actions as $actionDefinition) {
            /** @var PipelineTransitionAction $actionDefinition */
            $type = $actionDefinition->action_type;
            $params = $actionDefinition->config ?? [];
            $onFailure = $actionDefinition->on_failure ?? 'abort';

            try {
                $result = match ($type) {
                    'update_field' => $this->handleUpdateField($entity, $params),
                    'create_record' => $this->handleCreateRecord($entity, $params),
                    'send_notification' => $this->handleSendNotification($entity, $params),
                    'dispatch_job' => $this->handleDispatchJob($entity, $params),
                    'trigger_approval' => $this->handleTriggerApproval($entity, $params),
                    'custom' => $this->handleCustomAction($entity, $params),
                    default => throw new Exception("Unsupported transition action type: {$type}"),
                };

                $results[$actionDefinition->id] = [
                    'status' => 'success',
                    'result' => $result,
                ];
            } catch (Exception $e) {
                Log::error(
                    'Pipeline transition action failed. '
                    . "Action ID: {$actionDefinition->id}, "
                    . "Type: {$type}. Error: {$e->getMessage()}"
                );

                $results[$actionDefinition->id] = [
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];

                if ($onFailure === 'abort') {
                    throw $e; // Re-throw to abort the entire transaction
                } elseif ($onFailure === 'log_and_continue') {
                    // Already logged above, just continue
                    continue;
                }
                // 'continue' just ignores it
            }
        }

        return $results;
    }

    private function handleUpdateField(Model $entity, array $params): bool
    {
        if (! isset($params['field']) || ! isset($params['value'])) {
            throw new InvalidArgumentException("Missing 'field' or 'value' for update_field action.");
        }

        $field = $params['field'];
        $value = $params['value'];

        if (! is_string($field) || ! $this->isUpdatableField($entity, $field)) {
            throw new InvalidArgumentException('Field is not updatable by a pipeline action: ' . (is_string($field) ? $field : gettype($field)));
        }

        if ($field === 'status') {
            // Non-scalar ditolak; perbandingan case/whitespace-insensitive menutup bypass 'APPROVED'/'confirmed '
            // pada collation MariaDB case-insensitive (CWE-840).
            if (! is_scalar($value)) {
                throw new InvalidArgumentException(__('approval.status_manual_forbidden'));
            }

            $normalized = strtolower(trim((string) $value));

            if (in_array($normalized, array_map('strtolower', EvaluateGuardAction::approvalOutcomeStatuses($entity)), true)) {
                throw new InvalidArgumentException(__('approval.status_manual_forbidden'));
            }
        }

        $entity->$field = $value;

        return $entity->save(); // Saves the model with the updated field
    }

    /**
     * Hanya kolom mass-assignable yang tidak masuk denylist sensitif.
     */
    private function isUpdatableField(Model $entity, string $field): bool
    {
        if (in_array($field, (array) config('pipelines.denied_update_fields', []), true)) {
            return false;
        }

        return in_array($field, $entity->getFillable(), true);
    }

    private function handleCreateRecord(Model $entity, array $params): bool
    {
        return $this->handleNotImplementedAction($entity, 'create_record');
    }

    private function handleSendNotification(Model $entity, array $params): bool
    {
        return $this->handleNotImplementedAction($entity, 'send_notification');
    }

    private function handleDispatchJob(Model $entity, array $params): bool
    {
        return $this->handleNotImplementedAction($entity, 'dispatch_job');
    }

    private function handleTriggerApproval(Model $entity, array $params): bool
    {
        $request = $this->triggerApprovalAction->execute($entity, $params);

        if ($request === null) {
            throw ValidationException::withMessages([
                'transition_id' => __('approval.flow_not_found'),
            ]);
        }

        return true;
    }

    private function handleCustomAction(Model $entity, array $params): mixed
    {
        if (! isset($params['class']) || ! isset($params['method'])) {
            throw new InvalidArgumentException("Missing 'class' or 'method' for custom action.");
        }

        $class = $params['class'];
        $method = $params['method'];

        if (
            ! is_string($class)
            || ! is_string($method)
            || ! in_array($class, (array) config('pipelines.allowed_custom_actions', []), true)
        ) {
            throw new Exception('Custom action class is not allowlisted.');
        }

        if (! class_exists($class)) {
            throw new Exception("Custom action class not found: {$class}");
        }

        $instance = new $class;
        if (! method_exists($instance, $method)) {
            throw new Exception("Custom action method not found: {$class}::{$method}");
        }

        // Call the custom action, passing the entity and optionally other params
        return $instance->$method($entity, $params['data'] ?? []);
    }

    private function handleNotImplementedAction(Model $entity, string $actionType): bool
    {
        Log::warning(
            "'{$actionType}' transition action requested, "
            . 'but not fully implemented in MVP. '
            . "Entity: {$entity->getMorphClass()} ({$entity->getKey()})"
        );

        return true;
    }
}
