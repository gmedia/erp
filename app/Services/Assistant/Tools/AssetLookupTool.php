<?php

namespace App\Services\Assistant\Tools;

use App\Models\Asset;
use App\Models\User;

/**
 * Tool F1 Asisten: mencari aset dalam cabang yang boleh diakses user.
 *
 * Cakupan cabang strict: cabang lain ditolak (403), bukan diabaikan diam-diam.
 * Hanya kolom allowlist yang diproyeksikan.
 */
final class AssetLookupTool extends AbstractBranchListTool
{
    private const SEARCH_FIELDS = ['name', 'asset_code', 'serial_number', 'barcode'];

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

    public function permissionsAny(): array
    {
        return ['asset'];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $branchId = $this->resolveBranch($user, $args);
        $limit = $this->clampLimit($args);
        $search = $this->searchTerm($args);

        $query = Asset::query()->with(['branch:id,name']);

        if ($branchId !== null) {
            $query->where('branch_id', $branchId);
        }

        if ($search !== '') {
            $pattern = $this->likePattern($search);
            $query->where(function ($builder) use ($pattern): void {
                foreach (self::SEARCH_FIELDS as $field) {
                    $builder->orWhere($field, 'like', $pattern);
                }
            });
        }

        $this->applyExactFilters($query, $args, ['asset_code', 'status']);

        $rows = $this->collectRows($query, $limit, fn (Asset $asset): array => [
            'asset_code' => (string) $asset->asset_code,
            'name' => ToolInvocationResult::truncateUntrustedText((string) $asset->name),
            'status' => (string) $asset->status,
            'branch_name' => $asset->branch->name,
            'purchase_date' => $asset->purchase_date->toDateString(),
            'purchase_cost' => (string) $asset->purchase_cost,
            'currency' => (string) $asset->currency,
        ]);

        return $this->listResult('assets', $rows, $args);
    }

    protected function filterProperties(): array
    {
        return [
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
        ];
    }
}
