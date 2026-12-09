<?php

namespace App\Actions\EntityStates;

use App\Models\PipelineTransition;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Traits\HandlesConditions;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class EvaluateGuardAction
{
    use HandlesConditions;

    /**
     * @return list<string>
     */
    public static function approvalOutcomeStatuses(Model $entity): array
    {
        return match ($entity::class) {
            PurchaseRequest::class => PurchaseRequest::APPROVAL_OUTCOME_STATUSES,
            PurchaseOrder::class => PurchaseOrder::APPROVAL_OUTCOME_STATUSES,
            default => [],
        };
    }

    /**
     * Evaluate the guard conditions for a specific transition on a given entity.
     *
     * @param  PipelineTransition  $transition  The proposed transition
     * @param  Model  $entity  The target entity
     * @return array Array of failure messages (empty means all guards passed)
     */
    public function execute(PipelineTransition $transition, Model $entity): array
    {
        $failures = [];

        if ($this->targetsApprovalOutcome($transition, $entity)) {
            $failures[] = __('approval.status_manual_forbidden');
        }

        $guards = $transition->guard_conditions;

        if (empty($guards)) {
            return $failures; // No guards, open transition
        }

        // 1. Evaluate field_checks: [ {"field": "status", "operator": "equals", "value": "active"} ]
        if (isset($guards['field_checks']) && is_array($guards['field_checks'])) {
            foreach ($guards['field_checks'] as $check) {
                if (! $this->evaluateFieldCheck($check, $entity)) {
                    $field = $check['field'] ?? 'unknown';
                    $operator = $check['operator'] ?? 'equals';
                    $expectedValue = $check['value'] ?? 'unknown';
                    $actualValue = $entity->$field;
                    $failures[] = "Field check failed: {$field} must "
                        . str_replace('_', ' ', $operator)
                        . " '{$expectedValue}' (current value: '{$actualValue}')";
                }
            }
        }

        // 2. Evaluate relation_checks:
        // [ {"relation": "category", "field": "code", "operator": "equals", "value": "IT"} ]
        if (isset($guards['relation_checks']) && is_array($guards['relation_checks'])) {
            foreach ($guards['relation_checks'] as $check) {
                if (! $this->evaluateRelationCheck($check, $entity)) {
                    $relation = $check['relation'] ?? 'unknown';
                    $field = $check['field'] ?? 'unknown';
                    $operator = $check['operator'] ?? 'equals';
                    $expectedValue = $check['value'] ?? 'unknown';

                    if (! $entity->relationLoaded($relation)) {
                        $entity->load($relation);
                    }
                    $relatedModel = $entity->getRelation($relation);
                    $actualValue = $relatedModel ? $relatedModel->$field : 'null';

                    $failures[] = "Relation check failed: {$relation}.{$field} must "
                        . str_replace('_', ' ', $operator)
                        . " '{$expectedValue}' (current value: '{$actualValue}')";
                }
            }
        }

        // 3. Evaluate custom_rule: "App\Rules\MyCustomRule" (must implement a specific interface or method)
        if (isset($guards['custom_rule']) && is_string($guards['custom_rule'])) {
            $ruleClass = $guards['custom_rule'];
            if (! in_array($ruleClass, (array) config('pipelines.allowed_custom_guards', []), true)) {
                // Fail-closed: class di luar allowlist tidak pernah di-instansiasi.
                Log::warning("Pipeline custom_rule class is not allowlisted: {$ruleClass}");
                $failures[] = "Custom rule class not allowed: {$ruleClass}";
            } elseif (class_exists($ruleClass)) {
                try {
                    $rule = new $ruleClass;
                    if (method_exists($rule, 'evaluate')) {
                        $passed = $rule->evaluate($entity, $transition);
                        if (! $passed) {
                            $failures[] = "Custom rule check failed: {$ruleClass}";
                        }
                    }
                } catch (Exception $e) {
                    Log::error(
                        "Failed to evaluate custom pipeline guard rule: {$ruleClass}. Error: {$e->getMessage()}"
                    );
                    $failures[] = "Custom rule execution failed: {$ruleClass}";
                }
            } else {
                $failures[] = "Custom rule class not found: {$ruleClass}";
            }
        }

        return $failures;
    }

    /**
     * Approval outcome states (approved/rejected/confirmed for PO) are only reached
     * through the approval flow, never by a manual pipeline transition.
     */
    private function targetsApprovalOutcome(PipelineTransition $transition, Model $entity): bool
    {
        return in_array($transition->toState->code, self::approvalOutcomeStatuses($entity), true);
    }
}
