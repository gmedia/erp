<?php

namespace App\Services\Assistant\Tools;

use App\Actions\Approvals\ListMyPendingApprovalsAction;
use App\Models\ApprovalRequestStep;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * F1: inbox persetujuan milik user yang sedang bertanya ke Asisten.
 *
 * Hanya memproyeksikan allowlist kolom aman. Payload approvable penuh dan PII
 * tidak pernah dikirim ke model.
 */
final class MyPendingApprovalsTool extends AbstractAssistantTool
{
    private const DEFAULT_LIMIT = 10;

    private const MAX_LIMIT = 50;

    public function __construct(private readonly ListMyPendingApprovalsAction $action) {}

    public function name(): string
    {
        return 'my_pending_approvals';
    }

    public function description(): string
    {
        return 'List approval requests currently waiting for the signed-in user to act on, '
            . 'including steps delegated to the user. Returns document type, number, step name and submission time.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'description' => 'Maximum rows to return (1-50). Defaults to 10.',
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return [];
    }

    public function requiresAuthOnly(): bool
    {
        return true;
    }

    public function scopeMode(): string
    {
        return 'owner';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $limit = $this->resolveLimit($args, self::DEFAULT_LIMIT, self::MAX_LIMIT);

        $pending = $this->action->execute($user)['pending']
            ->take($limit)
            ->values();

        $rows = $pending->map(fn (ApprovalRequestStep $step): array => $this->project($step))->all();

        return new ToolInvocationResult(
            data: ['approvals' => $rows],
            rowCount: count($rows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * Format timestamp mentah dari DB. Null (draf belum dikirim) tetap null.
     */
    private function formatTimestamp(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return Carbon::parse((string) $raw)->toIso8601String();
    }

    /**
     * @return array{id: int, document_type: string, document_number: string|null, status: string, step_name: string|null, submitted_at: string|null}
     */
    private function project(ApprovalRequestStep $step): array
    {
        $request = $step->request;

        return [
            'id' => (int) $step->id,
            'document_type' => (string) $request->approvable_type,
            'document_number' => $request->getAttribute('document_number'),
            'status' => (string) $step->status,
            'step_name' => $step->flowStep->name,
            'submitted_at' => $this->formatTimestamp($request->getRawOriginal('submitted_at')),
        ];
    }
}
