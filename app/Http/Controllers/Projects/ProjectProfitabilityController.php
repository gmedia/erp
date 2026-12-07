<?php

namespace App\Http\Controllers\Projects;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ScopesProjectChildren;
use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\Projects\ProjectProfitabilityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Profitabilitas proyek (T4C-PR3a, #1105). Branch-scoped: proyek di luar cabang user -> 404, dicek SEBELUM
 * validasi filter (tanpa oracle lintas cabang). Rute memakai ULID. Hanya baca.
 */
class ProjectProfitabilityController extends Controller
{
    use ScopesProjectChildren;

    public function __construct(private readonly ProjectProfitabilityService $service) {}

    public function index(Request $request): JsonResponse
    {
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        [$from, $to] = $this->dateRange($request);
        $search = is_string($request->query('search')) ? trim((string) $request->query('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';
        $customerId = $request->query('customer_id');

        $projects = Project::query()
            ->with('customer')
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('project_number', 'like', $term)
                ->orWhere('name', 'like', $term)))
            ->when(is_string($request->query('status')) && $request->query('status') !== '', fn ($query) => $query->where('status', (string) $request->query('status')))
            ->when(is_string($customerId) && preg_match('/\A[1-9]\d*\z/', $customerId) === 1, fn ($query) => $query->where('customer_id', (int) $customerId))
            ->orderByDesc('id')
            ->paginate($this->perPage($request));

        $metrics = $this->service->summarize(collect($projects->items()), $from, $to);

        return response()->json([
            'data' => array_values($metrics),
            'meta' => [
                'current_page' => $projects->currentPage(),
                'last_page' => $projects->lastPage(),
                'per_page' => $projects->perPage(),
                'total' => $projects->total(),
            ],
        ]);
    }

    public function show(Request $request, Project $project): JsonResponse
    {
        $this->authorizeProject($project);

        [$from, $to] = $this->dateRange($request);
        $project->loadMissing('customer');

        return response()->json(['data' => $this->service->detail($project, $from, $to)]);
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function dateRange(Request $request): array
    {
        $from = $this->dateOrNull($request->query('date_from'));
        $to = $this->dateOrNull($request->query('date_to'));

        if ($from !== null && $to !== null && $from > $to) {
            throw ApiErrorException::translated(422, 'project_profitability.invalid_filter', 'project_profitability.invalid_filter');
        }

        return [$from, $to];
    }

    private function dateOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) !== 1 || strtotime($value) === false
            || date('Y-m-d', (int) strtotime($value)) !== $value) {
            throw ApiErrorException::translated(422, 'project_profitability.invalid_filter', 'project_profitability.invalid_filter');
        }

        return $value;
    }
}
