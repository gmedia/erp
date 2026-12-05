<?php

namespace App\Services\Assistant\Tools;

use App\Models\Asset;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;

/**
 * Tool F1 Asisten: mencari aset dalam cabang yang boleh diakses user.
 *
 * Cakupan cabang memakai BranchScopeResolver mode strict: cabang lain ditolak
 * (403), bukan diabaikan diam-diam. Hanya kolom allowlist yang diproyeksikan.
 */
final class AssetLookupTool extends AbstractAssistantTool
{
    private const MAX_LIMIT = 50;

    private const DEFAULT_LIMIT = 20;

    private const SEARCH_FIELDS = ['name', 'asset_code', 'serial_number', 'barcode'];

    public function __construct(private readonly BranchScopeResolver $branchScope) {}

    public function name(): string
    {
        return 'asset_lookup';
    }

    public function description(): string
    {
        return 'Look up fixed assets the user is allowed to see. Supports a free-text search over name, asset code, '
            . 'serial number and barcode, plus exact filters for asset code, status and branch. '
            . 'Returns a limited list of asset summaries without personal data.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'search' => [
                    'type' => 'string',
                    'description' => 'Free-text search over asset name, code, serial number or barcode.',
                ],
                'asset_code' => [
                    'type' => 'string',
                    'description' => 'Exact asset code.',
                ],
                'status' => [
                    'type' => 'string',
                    'description' => 'Asset status filter, for example active, maintenance or draft.',
                ],
                'branch_id' => [
                    'type' => 'integer',
                    'description' => 'Branch to filter by. Must be the user\'s own branch unless the user can view all branches.',
                ],
                'limit' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'maximum' => self::MAX_LIMIT,
                    'default' => self::DEFAULT_LIMIT,
                    'description' => 'Maximum number of rows to return (1-50, default 20).',
                ],
            ],
        ];
    }

    public function permissionsAny(): array
    {
        return ['asset'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->branchScope->resolve(
            $user,
            isset($args['branch_id']) ? (int) $args['branch_id'] : null,
            strict: true,
        );

        $limit = min(max((int) ($args['limit'] ?? self::DEFAULT_LIMIT), 1), self::MAX_LIMIT);
        $search = isset($args['search']) ? trim((string) $args['search']) : '';

        $query = Asset::query()->with(['branch:id,name']);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search): void {
                foreach (self::SEARCH_FIELDS as $field) {
                    $builder->orWhere($field, 'like', '%' . addcslashes($search, '%_\\') . '%');
                }
            });
        }

        if (isset($args['asset_code']) && $args['asset_code'] !== '') {
            $query->where('asset_code', (string) $args['asset_code']);
        }

        if (isset($args['status']) && $args['status'] !== '') {
            $query->where('status', (string) $args['status']);
        }

        $rows = $query
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (Asset $asset): array => [
                'asset_code' => (string) $asset->asset_code,
                'name' => ToolInvocationResult::truncateUntrustedText((string) $asset->name),
                'status' => (string) $asset->status,
                'branch_name' => $asset->branch->name,
                'purchase_date' => $asset->purchase_date->toDateString(),
                'purchase_cost' => (string) $asset->purchase_cost,
                'currency' => (string) $asset->currency,
            ])
            ->values()
            ->all();

        return new ToolInvocationResult(
            data: ['assets' => $rows],
            rowCount: count($rows),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }
}
