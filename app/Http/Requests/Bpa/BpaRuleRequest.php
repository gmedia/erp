<?php

declare(strict_types=1);

namespace App\Http\Requests\Bpa;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\BpaRule;
use App\Models\Branch;
use App\Models\WebhookEndpoint;
use App\Services\Bpa\BpaActionExecutor;
use App\Services\Bpa\BpaConditionEvaluator;
use App\Support\Access\BranchScopeResolver;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Validation\Validator;

/**
 * Validasi simpan (store/update parsial) dan dry-run aturan BPA (T8B-BPA2, #1641).
 *
 * Event di luar daftar-putih, AST kondisi tidak sah, dan konfigurasi aksi tidak sah
 * dijawab dengan `error_code` stabil 422 (`bpa.unknown_event`, `bpa.invalid_condition_ast`,
 * `bpa.invalid_action_config`) melalui {@see ApiErrorException}.
 */
class BpaRuleRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->isDryRun()) {
            return [
                'payload' => ['present', 'array'],
            ];
        }

        $partial = $this->currentRule() !== null ? ['sometimes'] : [];

        return [
            'name' => [...$partial, 'bail', 'required', 'string', 'max:160'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'event_name' => [...$partial, 'bail', 'required', 'string', 'max:80'],
            'conditions_json' => [...$partial, 'bail', 'required', 'array'],
            'actions_json' => [...$partial, 'bail', 'required', 'array'],
            'priority' => ['sometimes', 'bail', 'integer', 'min:0', 'max:1000'],
            'is_active' => ['sometimes', 'bail', 'boolean'],
            'branch_id' => ['sometimes', 'nullable', 'bail', 'integer', 'exists:branches,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->isDryRun()) {
                return;
            }

            if ($this->has('event_name')) {
                $event = $this->input('event_name');

                if (
                    ! is_string($event)
                    || $event === WebhookEvents::WEBHOOK_PING
                    || ! WebhookEvents::isAllowed($event)
                ) {
                    throw ApiErrorException::translated(422, 'bpa.unknown_event', 'bpa.unknown_event');
                }
            }

            if ($this->has('conditions_json')) {
                $conditions = $this->input('conditions_json');

                if (is_array($conditions)) {
                    app(BpaConditionEvaluator::class)->validate($conditions);
                }
            }

            if ($this->has('actions_json')) {
                $actions = $this->input('actions_json');

                if (is_array($actions)) {
                    app(BpaActionExecutor::class)->validateActions($actions);
                }
            }

            $this->validateBranch($validator);

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateWebhookActions();
        });
    }

    protected function prepareForValidation(): void
    {
        if ($this->isDryRun()) {
            return;
        }

        if (! $this->has('conditions_json') && $this->has('conditions')) {
            $this->merge(['conditions_json' => $this->input('conditions')]);
        }

        if (! $this->has('actions_json') && $this->has('actions')) {
            $this->merge(['actions_json' => $this->input('actions')]);
        }
    }

    private function isDryRun(): bool
    {
        return $this->routeIs('bpa-rules.dry-run');
    }

    private function currentRule(): ?BpaRule
    {
        $rule = $this->route('bpaRule');

        return $rule instanceof BpaRule ? $rule : null;
    }

    private function validateWebhookActions(): void
    {
        $actions = $this->has('actions_json')
            ? $this->input('actions_json')
            : $this->currentRule()?->actions_json;

        if (! is_array($actions)) {
            return;
        }

        $ulids = $this->webhookEndpointUlids($actions);

        if ($ulids === []) {
            return;
        }

        if (! ($this->user()?->employee?->hasPermission('webhook') ?? false)) {
            throw ApiErrorException::translated(403, 'permission.denied', 'You do not have permission to perform this action.');
        }

        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        if ($companyId === null) {
            throw ApiErrorException::translated(422, 'bpa.invalid_action_config', 'bpa.invalid_action_config');
        }

        $eventName = $this->has('event_name')
            ? (string) $this->input('event_name')
            : (string) ($this->currentRule()?->event_name ?? '');
        $branchId = $this->resultingBranchId($companyId);

        foreach ($ulids as $ulid) {
            $endpoint = WebhookEndpoint::query()
                ->where('company_id', $companyId)
                ->where('ulid', strtolower($ulid))
                ->where('is_active', true)
                ->first();

            if ($endpoint === null
                || ! $endpoint->subscribesTo($eventName)
                || ($branchId !== null && $endpoint->branch_id !== null && (int) $endpoint->branch_id !== $branchId)
            ) {
                throw ApiErrorException::translated(422, 'bpa.invalid_action_config', 'bpa.invalid_action_config');
            }
        }
    }

    /**
     * @param  array<int|string, mixed>  $actions
     * @return list<string>
     */
    private function webhookEndpointUlids(array $actions): array
    {
        $ulids = [];

        foreach ($actions as $action) {
            if (! is_array($action) || ($action['type'] ?? null) !== BpaActionExecutor::TYPE_WEBHOOK) {
                continue;
            }

            $config = is_array($action['config'] ?? null) ? $action['config'] : $action;
            $ulid = $config['webhook_endpoint_ulid'] ?? null;

            if (is_string($ulid) && $ulid !== '') {
                $ulids[] = $ulid;
            }
        }

        return $ulids;
    }

    private function resultingBranchId(int $companyId): ?int
    {
        $rule = $this->currentRule();
        $input = $this->all();
        $hasBranch = array_key_exists('branch_id', $input);

        if ($rule !== null && ! $hasBranch) {
            return $rule->branch_id !== null ? (int) $rule->branch_id : null;
        }

        $requested = $hasBranch && $input['branch_id'] !== null ? (int) $input['branch_id'] : null;

        return app(BranchScopeResolver::class)->resolve($this->user(), $requested, companyId: $companyId);
    }

    private function validateBranch(Validator $validator): void
    {
        if (! $this->filled('branch_id')) {
            return;
        }

        $companyId = app(CompanyScopeResolver::class)->resolve($this);
        $belongs = $companyId !== null
            && Branch::query()->whereKey((int) $this->input('branch_id'))->where('company_id', $companyId)->exists();

        if (! $belongs) {
            $validator->errors()->add('branch_id', __('api_key.branch_not_in_company'));
        }
    }
}
