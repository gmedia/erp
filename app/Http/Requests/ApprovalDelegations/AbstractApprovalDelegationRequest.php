<?php

namespace App\Http\Requests\ApprovalDelegations;

use App\Domain\ApprovalDelegations\ApprovalDelegationAccess;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSometimesArrayRules;
use App\Models\ApprovalDelegation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Validator;

abstract class AbstractApprovalDelegationRequest extends AuthorizedFormRequest
{
    use HasSometimesArrayRules;

    /**
     * Delegasi route-bound di luar perusahaan aktif / bukan milik user -> 404 seragam SEBELUM validasi
     * (anti-oracle). Payload (delegator/delegate) dijaga di `after()`.
     */
    public function authorize(): bool
    {
        $delegation = $this->route('approval_delegation');

        if ($delegation instanceof ApprovalDelegation && $this->user() !== null) {
            app(ApprovalDelegationAccess::class)->assertAccessible($this, $delegation, true);
        }

        return true;
    }

    /**
     * Anti-impersonasi approver: non-admin hanya boleh mendelegasikan haknya sendiri, dan kedua
     * pihak wajib berada di perusahaan aktif.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->user() === null) {
                return;
            }

            $access = app(ApprovalDelegationAccess::class);
            $current = $this->route('approval_delegation');
            $delegatorId = (int) ($this->input('delegator_user_id') ?? ($current instanceof ApprovalDelegation ? $current->delegator_user_id : 0));
            $delegateId = (int) ($this->input('delegate_user_id') ?? ($current instanceof ApprovalDelegation ? $current->delegate_user_id : 0));

            if (! $access->canManageAll($this->user()) && $delegatorId !== (int) $this->user()->getKey()) {
                throw ApiErrorException::translated(403, 'approval_delegation_api.delegator_forbidden', 'approval_delegation_api.delegator_forbidden');
            }

            $companyId = $access->activeCompanyId($this);

            foreach ([$delegatorId, $delegateId] as $userId) {
                if ($access->companyIdForUser($userId) !== $companyId) {
                    throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
                }
            }
        }];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'delegator_user_id' => $this->withSometimes(['required', 'exists:users,id']),
            'delegate_user_id' => $this->withSometimes(['required', 'exists:users,id', 'different:delegator_user_id']),
            'approvable_type' => $this->withSometimes(['nullable', 'string', 'max:255']),
            'start_date' => $this->withSometimes(['required', 'date']),
            'end_date' => $this->withSometimes(['required', 'date', 'after_or_equal:start_date']),
            'reason' => $this->withSometimes(['nullable', 'string', 'max:255']),
            'is_active' => $this->withSometimes(['boolean']),
        ];
    }

    /**
     * Prepare the data for validation.
     */
    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge([
                'is_active' => filter_var($this->is_active, FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    abstract protected function usesSometimes(): bool;
}
