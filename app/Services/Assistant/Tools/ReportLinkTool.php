<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;

/**
 * Tool pertama Asisten: mengembalikan tautan SPA ke laporan yang boleh dibuka user.
 * Tidak membaca data laporan; hanya tautan dari ReportLinkCatalog.
 */
final class ReportLinkTool extends AbstractAssistantTool
{
    public function __construct(private readonly ReportLinkCatalog $catalog) {}

    public function name(): string
    {
        return 'report_link';
    }

    public function description(): string
    {
        return 'Return an in-app link to a financial or inventory report the user is allowed to open. '
            . 'Optional filters are limited to the report\'s supported query keys.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['slug'],
            'properties' => [
                'slug' => [
                    'type' => 'string',
                    'enum' => array_keys($this->catalog->entries()),
                    'description' => 'Report identifier.',
                ],
                'filters' => [
                    'type' => 'array',
                    'description' => 'Optional query filters; unsupported keys are dropped.',
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return $this->catalog->permissions();
    }

    public function scopeMode(): string
    {
        return 'none';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $slug = (string) $args['slug'];
        $filters = is_array($args['filters'] ?? null) ? $args['filters'] : [];
        $url = $this->catalog->buildLink($user, $slug, $filters);

        $data = $url === null ? [] : [['slug' => $slug, 'url' => $url]];

        return new ToolInvocationResult(
            data: ['links' => $data],
            rowCount: count($data),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }
}
