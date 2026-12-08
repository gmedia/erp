<?php

namespace App\Actions\Projects;

use App\Models\Project;
use App\Services\Projects\ProjectProfitabilityService;
use App\Support\Company\CompanyQueryScope;
use Generator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Laporan profitabilitas proyek (T4C-PR6, #1120): satu sumber filter untuk daftar halaman, ringkasan KPI
 * (seluruh hasil filter, bukan hanya halaman aktif), dan ekspor. Cakupan cabang dihitung pemanggil dan
 * diteruskan sebagai `$branchIds` (cabang yang diizinkan di perusahaan aktif); angka selalu berasal dari ProjectProfitabilityService (BCMath murni).
 */
class IndexProjectProfitabilityReportAction
{
    private const BATCH_SIZE = 500;

    public function __construct(private readonly ProjectProfitabilityService $service) {}

    /**
     * @param  array<string, mixed>  $filters  search, status, customer_id (kunci lain diabaikan)
     * @param  array<int, int>  $branchIds
     * @param  int|null  $companyId  perusahaan aktif (null = tanpa batas perusahaan, mis. caller lama)
     * @return Builder<Project>
     */
    public function query(array $filters, array $branchIds, ?int $companyId = null): Builder
    {
        $search = is_string($filters['search'] ?? null) ? trim((string) $filters['search']) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $status = $filters['status'] ?? null;
        $customerId = $filters['customer_id'] ?? null;

        return Project::query()
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId))
            ->with('customer')
            ->whereIn('branch_id', $branchIds)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $sub) => $sub
                ->where('project_number', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->when(is_string($status) && $status !== '', fn (Builder $query) => $query->where('status', $status))
            ->when(
                (is_string($customerId) || is_int($customerId)) && preg_match('/\A[1-9]\d*\z/', (string) $customerId) === 1,
                fn (Builder $query) => $query->where('customer_id', (int) $customerId),
            );
    }

    /**
     * Metrik seluruh proyek hasil filter (urut id naik), diproses per batch agar memori tetap datar.
     *
     * @param  array<string, mixed>  $filters
     * @return Generator<int, array<string, mixed>>
     */
    public function allMetrics(array $filters, array $branchIds, ?string $dateFrom, ?string $dateTo, ?int $companyId = null): Generator
    {
        $lastId = 0;

        do {
            $batch = $this->query($filters, $branchIds, $companyId)
                ->where('projects.id', '>', $lastId)
                ->orderBy('projects.id')
                ->limit(self::BATCH_SIZE)
                ->get();

            if ($batch->isEmpty()) {
                return;
            }

            foreach ($this->service->summarize($batch, $dateFrom, $dateTo) as $row) {
                yield $row;
            }

            $lastId = (int) $batch->last()->id;
        } while ($batch->count() === self::BATCH_SIZE);
    }

    /**
     * Total KPI atas seluruh hasil filter.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int|string|null>
     */
    public function summarize(array $filters, array $branchIds, ?string $dateFrom, ?string $dateTo, ?int $companyId = null): array
    {
        return $this->service->totals($this->allMetrics($filters, $branchIds, $dateFrom, $dateTo, $companyId));
    }
}
