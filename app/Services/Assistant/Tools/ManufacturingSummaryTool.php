<?php

namespace App\Services\Assistant\Tools;

use App\Models\BomVersion;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tool F1 Asisten: ringkasan manufaktur (agregat murni, read-only, T4B-PR7 #1114).
 *
 * Mengembalikan jumlah BOM aktif, jumlah perintah produksi per status, total biaya bahan/overhead/selisih
 * perintah produksi yang sudah berjalan, serta kekurangan MRP terakhir per cabang. Seluruh total dijumlahkan
 * dengan BCMath dari nilai desimal string (tanpa cast float). TIDAK pernah memproyeksikan nama pengguna,
 * pelanggan, produk, atau nomor dokumen: hanya angka agregat.
 *
 * Tiap bagian dikunci izinnya sendiri (`bom`, `production_order`, `mrp_run`); bagian tanpa izin bernilai null.
 */
final class ManufacturingSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    private const OPEN_STATUSES = [
        ProductionOrder::STATUS_DRAFT,
        ProductionOrder::STATUS_RELEASED,
        ProductionOrder::STATUS_IN_PROGRESS,
    ];

    /** Status yang biayanya sudah diposting (bahan dikeluarkan atau hasil dicatat). */
    private const COSTED_STATUSES = [
        ProductionOrder::STATUS_IN_PROGRESS,
        ProductionOrder::STATUS_COMPLETED,
    ];

    public function name(): string
    {
        return 'manufacturing_summary';
    }

    public function description(): string
    {
        return 'Summarize manufacturing: number of active bills of materials, production orders by status '
            . '(draft, released, in progress, completed, cancelled), total material, overhead and variance cost '
            . 'of production orders in progress or completed, and the latest MRP shortage count and total '
            . 'shortage value per branch. Returns aggregates only, never document numbers or people.';
    }

    public function permissionsAny(): array
    {
        return ['bom', 'production_order', 'mrp_run'];
    }

    public function scopeMode(): string
    {
        return 'branch';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'branch_id' => $this->branchIdProperty(),
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->assertPositiveBranchId($args);

        $branchId = $this->resolveStrictBranch($user, isset($args['branch_id']) ? (int) $args['branch_id'] : null);
        $employee = $user->employee;

        $boms = $employee?->hasPermission('bom') ? $this->boms($branchId) : null;
        $orders = $employee?->hasPermission('production_order') ? $this->productionOrders($branchId) : null;
        $mrp = $employee?->hasPermission('mrp_run') ? $this->latestMrp($branchId) : null;

        return new ToolInvocationResult(
            data: [
                'branch_id' => $branchId,
                'boms' => $boms,
                'production_orders' => $orders,
                'mrp' => $mrp,
            ],
            rowCount: count(array_filter([$boms, $orders, $mrp], fn (?array $section): bool => $section !== null)),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * BOM bersama (tanpa cabang) ikut dihitung untuk setiap cabang, sama dengan daftar BOM.
     *
     * @return array{active_count: int}
     */
    private function boms(?int $branchId): array
    {
        $count = DB::table('bom_versions')
            ->join('bom_headers', 'bom_headers.id', '=', 'bom_versions.bom_header_id')
            ->where('bom_versions.status', BomVersion::STATUS_ACTIVE)
            ->where('bom_headers.is_active', true)
            ->when($branchId !== null, fn (Builder $query) => $query->where(
                fn (Builder $inner) => $inner->where('bom_headers.branch_id', $branchId)->orWhereNull('bom_headers.branch_id'),
            ))
            ->count();

        return ['active_count' => $count];
    }

    /**
     * @return array<string, mixed>
     */
    private function productionOrders(?int $branchId): array
    {
        $rows = DB::table('production_orders')
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->select('status')
            ->selectRaw('COUNT(*) as order_count, COALESCE(SUM(material_cost), 0) as material_total')
            ->selectRaw('COALESCE(SUM(overhead_cost), 0) as overhead_total, COALESCE(SUM(variance_cost), 0) as variance_total')
            ->groupBy('status')
            ->get()
            ->keyBy('status');

        $count = fn (string $status): int => (int) ($rows->get($status)->order_count ?? 0);
        $material = '0';
        $overhead = '0';
        $variance = '0';

        foreach (self::COSTED_STATUSES as $status) {
            $row = $rows->get($status);
            $material = bcadd($material, (string) ($row->material_total ?? '0'), 2);
            $overhead = bcadd($overhead, (string) ($row->overhead_total ?? '0'), 2);
            $variance = bcadd($variance, (string) ($row->variance_total ?? '0'), 2);
        }

        return [
            'open_count' => array_sum(array_map($count, self::OPEN_STATUSES)),
            'by_status' => [
                ProductionOrder::STATUS_DRAFT => $count(ProductionOrder::STATUS_DRAFT),
                ProductionOrder::STATUS_RELEASED => $count(ProductionOrder::STATUS_RELEASED),
                ProductionOrder::STATUS_IN_PROGRESS => $count(ProductionOrder::STATUS_IN_PROGRESS),
                ProductionOrder::STATUS_COMPLETED => $count(ProductionOrder::STATUS_COMPLETED),
                ProductionOrder::STATUS_CANCELLED => $count(ProductionOrder::STATUS_CANCELLED),
            ],
            'material_cost_total' => $material,
            'overhead_cost_total' => $overhead,
            'variance_cost_total' => $variance,
        ];
    }

    /**
     * Kekurangan dari MRP Run terbaru PER CABANG dalam cakupan (run lama tidak dihitung ulang).
     *
     * @return array{runs_considered: int, shortage_line_count: int, total_shortage_value: string}
     */
    private function latestMrp(?int $branchId): array
    {
        $latestRunIds = DB::table('mrp_runs')
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->selectRaw('MAX(id) as id')
            ->groupBy('branch_id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($latestRunIds === []) {
            return ['runs_considered' => 0, 'shortage_line_count' => 0, 'total_shortage_value' => '0.00'];
        }

        $perProduct = DB::table('mrp_run_lines')
            ->join('products', 'products.id', '=', 'mrp_run_lines.product_id')
            ->whereIn('mrp_run_lines.mrp_run_id', $latestRunIds)
            ->where('mrp_run_lines.net_shortage_qty', '>', 0)
            ->select('mrp_run_lines.product_id', 'products.cost')
            ->selectRaw('COUNT(*) as line_count, SUM(mrp_run_lines.net_shortage_qty) as shortage_qty')
            ->groupBy('mrp_run_lines.product_id', 'products.cost')
            ->get();

        $value = '0';
        $lines = 0;

        foreach ($perProduct as $row) {
            $lines += (int) $row->line_count;
            $value = bcadd($value, bcmul((string) $row->shortage_qty, (string) ($row->cost ?? '0'), 4), 4);
        }

        return [
            'runs_considered' => count($latestRunIds),
            'shortage_line_count' => $lines,
            'total_shortage_value' => bcadd($value, '0', 2),
        ];
    }
}
