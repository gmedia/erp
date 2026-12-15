<?php

namespace App\Http\Controllers\Crm;

use App\Actions\Omnichannel\SendOmnichannelMessageAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\ValidatesCrmPayload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\SendOmnichannelMessageRequest;
use App\Http\Requests\Crm\UpdateOmnichannelConversationRequest;
use App\Http\Resources\Crm\OmnichannelConversationResource;
use App\Http\Resources\Crm\OmnichannelMessageResource;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\OmnichannelConversation;
use App\Models\User;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Inbox omnichannel: daftar, detail, pembaruan penugasan/tautan CRM, daftar pesan,
 * dan balasan keluar (T6C-CRM-PR3, #1454). URL publik memakai `ulid` (Rule 10).
 */
class OmnichannelConversationController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;
    use ValidatesCrmPayload;

    /**
     * @var list<string>
     */
    private const RELATIONS = [
        'channel:id,ulid,name,channel_type',
        'assignee:id,name',
        'lead:id,ulid,lead_number,company_name',
        'opportunity:id,ulid,opportunity_number,title',
        'customer:id,name',
        'company:id,name',
        'branch:id,name',
    ];

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);

        $status = $this->stringParam($request, 'status');
        $channel = $this->stringParam($request, 'channel');
        $search = $this->stringParam($request, 'q');
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $assignedUserId = $request->input('assigned_user_id');

        $conversations = OmnichannelConversation::query()
            ->with(self::RELATIONS)
            ->withCount('messages')
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn (Builder $query) => $query->where('branch_id', $scopedBranchId))
            ->when($status !== '', fn (Builder $query) => $query->where('status', $status))
            ->when($assignedUserId !== null && $assignedUserId !== '', function (Builder $query) use ($assignedUserId): void {
                if (is_numeric($assignedUserId)) {
                    $query->where('assigned_user_id', (int) $assignedUserId);
                } else {
                    $query->whereRaw('1 = 0');
                }
            })
            ->when($channel !== '', fn (Builder $query) => $this->filterByChannel($query, $channel))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $sub) use ($term): void {
                $sub->where('contact_name', 'like', $term)
                    ->orWhere('contact_handle', 'like', $term)
                    ->orWhereHas('messages', fn (Builder $messages) => $messages->where('body', 'like', $term));
            }))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return OmnichannelConversationResource::collection($conversations)->response();
    }

    public function show(OmnichannelConversation $conversation): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($conversation->branch_id, $this->resolveBranchScope(null));

        return $this->present($conversation);
    }

    public function update(Request $request, OmnichannelConversation $conversation): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($conversation->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validateCrmPayload($request, UpdateOmnichannelConversationRequest::rulesFor());

        $this->assertLinksMatchConversation($conversation, $validated);
        $this->assertAssigneeInConversationScope($conversation, $validated);
        $conversation->update($validated);

        return $this->present($conversation);
    }

    public function messages(Request $request, OmnichannelConversation $conversation): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($conversation->branch_id, $this->resolveBranchScope(null));

        $perPage = min(max((int) $request->integer('per_page', 50), 1), 100);

        $messages = $conversation->messages()
            ->orderBy('sent_at')
            ->orderBy('id')
            ->paginate($perPage);

        return OmnichannelMessageResource::collection($messages)->response();
    }

    public function storeMessage(
        Request $request,
        OmnichannelConversation $conversation,
        SendOmnichannelMessageAction $sendMessage,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($conversation->branch_id, $this->resolveBranchScope(null));

        $validated = $this->validateCrmPayload($request, SendOmnichannelMessageRequest::rulesFor());

        try {
            $message = $sendMessage->execute(
                $conversation,
                (string) $validated['body'],
                is_array($validated['attachments'] ?? null) ? $validated['attachments'] : [],
                $request->user()?->name,
            );
        } catch (OmnichannelAdapterException|InvalidArgumentException) {
            throw ApiErrorException::translated(502, 'omnichannel.send_failed', 'omnichannel.send_failed');
        }

        return (new OmnichannelMessageResource($message))->response()->setStatusCode(201);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertAssigneeInConversationScope(OmnichannelConversation $conversation, array $validated): void
    {
        if (! array_key_exists('assigned_user_id', $validated) || $validated['assigned_user_id'] === null) {
            return;
        }

        $user = User::query()
            ->with(['employee.currentEmployment.branch'])
            ->find((int) $validated['assigned_user_id']);

        if ($user === null) {
            throw ValidationException::withMessages([
                'assigned_user_id' => [__('omnichannel.assignee_scope_mismatch')],
            ]);
        }

        $resolver = app(CompanyScopeResolver::class);
        $defaultCompanyId = $resolver->defaultCompanyId();
        $conversationCompanyId = $conversation->company_id !== null
            ? (int) $conversation->company_id
            : $defaultCompanyId;
        $userCompanyId = $resolver->userCompanyId($user) ?? $defaultCompanyId;

        if ($conversationCompanyId !== null && $userCompanyId !== $conversationCompanyId) {
            throw ValidationException::withMessages([
                'assigned_user_id' => [__('omnichannel.assignee_scope_mismatch')],
            ]);
        }

        $userBranchId = $user->employee?->currentEmployment?->branch_id;

        if (
            $conversation->branch_id !== null
            && $userBranchId !== null
            && (int) $userBranchId !== (int) $conversation->branch_id
        ) {
            throw ValidationException::withMessages([
                'assigned_user_id' => [__('omnichannel.assignee_scope_mismatch')],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertLinksMatchConversation(OmnichannelConversation $conversation, array $validated): void
    {
        if (array_key_exists('crm_lead_id', $validated) && $validated['crm_lead_id'] !== null) {
            $lead = CrmLead::query()->find((int) $validated['crm_lead_id']);

            if ($lead !== null) {
                $this->assertLinkInConversationScope(
                    $conversation,
                    'crm_lead_id',
                    $lead->company_id !== null ? (int) $lead->company_id : null,
                    (int) $lead->branch_id,
                );
            }
        }

        if (array_key_exists('crm_opportunity_id', $validated) && $validated['crm_opportunity_id'] !== null) {
            $opportunity = CrmOpportunity::query()->find((int) $validated['crm_opportunity_id']);

            if ($opportunity !== null) {
                $this->assertLinkInConversationScope(
                    $conversation,
                    'crm_opportunity_id',
                    $opportunity->company_id !== null ? (int) $opportunity->company_id : null,
                    (int) $opportunity->branch_id,
                );
            }
        }

        if (array_key_exists('customer_id', $validated) && $validated['customer_id'] !== null) {
            $customer = Customer::query()->find((int) $validated['customer_id']);

            if ($customer !== null) {
                $this->assertLinkInConversationScope(
                    $conversation,
                    'customer_id',
                    $customer->company_id !== null ? (int) $customer->company_id : null,
                    (int) $customer->branch_id,
                );
            }
        }
    }

    private function assertLinkInConversationScope(
        OmnichannelConversation $conversation,
        string $field,
        ?int $entityCompanyId,
        ?int $entityBranchId,
    ): void {
        $companies = app(CompanyScopeResolver::class);
        $conversationCompanyId = $companies->normalizeCompanyId(
            $conversation->company_id !== null ? (int) $conversation->company_id : null,
        );
        $resolvedEntityCompanyId = $companies->normalizeCompanyId($entityCompanyId);

        if ($conversationCompanyId !== null && $resolvedEntityCompanyId !== $conversationCompanyId) {
            throw ValidationException::withMessages([
                $field => [__('omnichannel.link_scope_mismatch')],
            ]);
        }

        if ($conversation->branch_id !== null && $entityBranchId !== (int) $conversation->branch_id) {
            throw ValidationException::withMessages([
                $field => [__('omnichannel.link_scope_mismatch')],
            ]);
        }
    }

    private function filterByChannel(Builder $query, string $channel): void
    {
        $normalized = strtolower(trim($channel));

        if (Str::isUlid($normalized)) {
            $query->whereHas('channel', fn (Builder $channelQuery) => $channelQuery->where('ulid', $normalized));

            return;
        }

        if (ctype_digit($channel)) {
            $query->where('omnichannel_channel_id', (int) $channel);

            return;
        }

        $query->whereRaw('1 = 0');
    }

    private function stringParam(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function present(OmnichannelConversation $conversation, int $status = 200): JsonResponse
    {
        $conversation->load(self::RELATIONS)->loadCount('messages');

        return (new OmnichannelConversationResource($conversation))->response()->setStatusCode($status);
    }
}
