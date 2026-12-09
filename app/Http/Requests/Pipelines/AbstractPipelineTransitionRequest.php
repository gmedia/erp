<?php

namespace App\Http\Requests\Pipelines;

use App\Actions\EntityStates\EvaluateGuardAction;
use App\Http\Requests\AuthorizedFormRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

abstract class AbstractPipelineTransitionRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        $rules = [
            'from_state_id' => [
                'required',
                'exists:pipeline_states,id',
                $this->fromStateUniqueRule(),
            ],
            'to_state_id' => ['required', 'exists:pipeline_states,id', 'different:from_state_id'],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'required_permission' => ['nullable', 'string', 'max:255'],
            'guard_conditions' => ['nullable', 'array'],
            'requires_confirmation' => ['boolean'],
            'requires_comment' => ['boolean'],
            'requires_approval' => ['boolean'],
            'sort_order' => ['integer'],
            'is_active' => ['boolean'],

            // Nested actions validation
            'actions' => ['nullable', 'array'],
            'actions.*.action_type' => [
                'required',
                'string',
                Rule::in([
                    'update_field',
                    'create_record',
                    'send_notification',
                    'dispatch_job',
                    'trigger_approval',
                    'webhook',
                    'custom',
                ]),
            ],
            'actions.*.execution_order' => ['required', 'integer', 'min:1'],
            'actions.*.config' => ['required', 'array'],
            'actions.*.is_async' => ['boolean'],
            'actions.*.on_failure' => ['required', 'string', Rule::in(['abort', 'continue', 'log_and_continue'])],
            'actions.*.is_active' => ['boolean'],
        ];

        if ($this->validateActionId()) {
            $rules['actions.*.id'] = ['nullable', 'integer', 'exists:pipeline_transition_actions,id'];
        }

        return $rules;
    }

    /**
     * Allowlist class/field pipeline (#1180): custom action, custom_rule, dan update_field ditolak 422
     * saat definisi dibuat (runtime tetap fail-closed di ExecuteTransitionActionsAction/EvaluateGuardAction).
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $customRule = $this->input('guard_conditions.custom_rule');
            if ($customRule !== null && (! is_string($customRule) || ! in_array($customRule, (array) config('pipelines.allowed_custom_guards', []), true))) {
                $validator->errors()->add('guard_conditions.custom_rule', __('entity_state_api.custom_class_not_allowed'));
            }

            $entityClass = $this->route('pipeline')?->entity_type;

            foreach ((array) $this->input('actions', []) as $index => $action) {
                $type = $action['action_type'] ?? null;
                $config = is_array($action['config'] ?? null) ? $action['config'] : [];

                if ($type === 'custom' && (! is_string($config['class'] ?? null) || ! in_array($config['class'], (array) config('pipelines.allowed_custom_actions', []), true))) {
                    $validator->errors()->add("actions.{$index}.config.class", __('entity_state_api.custom_class_not_allowed'));
                }

                if ($type === 'update_field' && ! $this->isUpdatableField($config['field'] ?? null, $entityClass)) {
                    $validator->errors()->add("actions.{$index}.config.field", __('entity_state_api.update_field_not_allowed'));
                } elseif ($type === 'update_field' && ($config['field'] ?? null) === 'status' && $this->isForbiddenStatusValue($config['value'] ?? null, $entityClass)) {
                    $validator->errors()->add("actions.{$index}.config.value", __('approval.status_manual_forbidden'));
                }
            }
        }];
    }

    abstract protected function validateActionId(): bool;

    private function isForbiddenStatusValue(mixed $value, mixed $entityClass): bool
    {
        if ($value === null) {
            return false;
        }

        if (! is_scalar($value)) {
            return true;
        }

        if (! is_string($entityClass) || ! is_subclass_of($entityClass, Model::class)) {
            return false;
        }

        $outcomes = array_map('strtolower', EvaluateGuardAction::approvalOutcomeStatuses(new $entityClass));

        return in_array(strtolower(trim((string) $value)), $outcomes, true);
    }

    private function isUpdatableField(mixed $field, mixed $entityClass): bool
    {
        if ($field === null) {
            // Config tidak lengkap tetap diperbolehkan disimpan (perilaku lama); runtime menolak.
            return true;
        }

        if (! is_string($field) || in_array($field, (array) config('pipelines.denied_update_fields', []), true)) {
            return false;
        }

        if (is_string($entityClass) && is_subclass_of($entityClass, Model::class)) {
            return in_array($field, (new $entityClass)->getFillable(), true);
        }

        return true;
    }

    private function fromStateUniqueRule(): object
    {
        $rule = Rule::unique('pipeline_transitions')->where(function ($query) {
            return $query->where('pipeline_id', $this->route('pipeline')->id)
                ->where('to_state_id', $this->to_state_id);
        });

        $transition = $this->route('transition');
        if ($transition) {
            return $rule->ignore($transition->id);
        }

        return $rule;
    }
}
