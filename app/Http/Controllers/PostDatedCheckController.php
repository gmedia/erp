<?php

namespace App\Http\Controllers;

use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\PostDatedCheck\BouncePostDatedCheckRequest;
use App\Http\Requests\PostDatedCheck\ClearPostDatedCheckRequest;
use App\Http\Requests\PostDatedCheck\DepositPostDatedCheckRequest;
use App\Http\Requests\PostDatedCheck\StorePostDatedCheckRequest;
use App\Http\Resources\Finance\PostDatedCheckResource;
use App\Models\PostDatedCheck;
use App\Models\User;
use App\Services\Finance\PostDatedCheck\PostDatedCheckService;
use App\Support\Company\CompanyQueryScope;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API Giro Mundur / Post-Dated Check (T7B1-PR4, #1585).
 *
 * URL publik memakai ULID (`{postDatedCheck}`). Semua query dan aksi dibatasi perusahaan
 * aktif (`ResolvesCompanyScope`) dan cabang user (`ResolvesBranchScope`); record
 * perusahaan lain -> 403 `company.scope_forbidden`, cabang lain -> 404.
 */
class PostDatedCheckController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $companyId = $this->activeCompanyId($request);

        $query = PostDatedCheck::query()
            ->with(PostDatedCheck::RESOURCE_RELATIONS)
            ->tap(fn (Builder $query) => CompanyQueryScope::apply($query, $companyId));

        if ($scopedBranchId !== null) {
            $query->where('branch_id', $scopedBranchId);
        }

        foreach (['direction', 'status'] as $filter) {
            $value = $request->input($filter);

            if (is_string($value) && $value !== '') {
                $query->where($filter, $value);
            }
        }

        $maturityDate = $request->input('maturity_date');

        if (is_string($maturityDate) && trim($maturityDate) !== '') {
            $query->whereDate('maturity_date', trim($maturityDate));
        }

        foreach (['maturity_from' => '>=', 'maturity_to' => '<='] as $param => $operator) {
            $value = $request->input($param);

            if (is_string($value) && trim($value) !== '') {
                $query->whereDate('maturity_date', $operator, trim($value));
            }
        }

        if (is_numeric($request->input('customer_id'))) {
            $query->where('customer_id', (int) $request->input('customer_id'));
        }

        if (is_numeric($request->input('supplier_id'))) {
            $query->where('supplier_id', (int) $request->input('supplier_id'));
        }

        $search = $request->input('search') ?? $request->input('q');

        if (is_string($search) && trim($search) !== '') {
            $term = '%' . addcslashes(trim($search), '%_\\') . '%';

            $query->where(function (Builder $inner) use ($term): void {
                $inner->where('document_number', 'like', $term)
                    ->orWhere('check_number', 'like', $term)
                    ->orWhere('issuer_bank_name', 'like', $term);
            });
        }

        $checks = $query->orderByDesc('id')->paginate($perPage);

        return PostDatedCheckResource::collection($checks)->response();
    }

    public function store(StorePostDatedCheckRequest $request, PostDatedCheckService $service): JsonResponse
    {
        $validated = $request->validated();
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveStoreBranchId($request, $validated);

        $this->ensureRecordInAllowedBranch($branchId, $this->resolveBranchScope(null));
        $this->abortUnlessBranchInActiveCompany($request, $branchId);

        $check = $service->create($validated, $companyId, $branchId, $request->user()?->id);

        return (new PostDatedCheckResource($check))->response()->setStatusCode(201);
    }

    public function show(PostDatedCheck $postDatedCheck): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($postDatedCheck->branch_id, $this->resolveBranchScope(null));

        return (new PostDatedCheckResource(
            $postDatedCheck->load(PostDatedCheck::RESOURCE_RELATIONS),
        ))->response();
    }

    public function deposit(
        DepositPostDatedCheckRequest $request,
        PostDatedCheck $postDatedCheck,
        PostDatedCheckService $service,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($postDatedCheck->branch_id, $this->resolveBranchScope(null));

        $check = $service->deposit($postDatedCheck, $request->validated());

        return (new PostDatedCheckResource($check))->response();
    }

    public function clear(
        ClearPostDatedCheckRequest $request,
        PostDatedCheck $postDatedCheck,
        PostDatedCheckService $service,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($postDatedCheck->branch_id, $this->resolveBranchScope(null));

        $check = $service->clear($postDatedCheck, $request->validated());

        return (new PostDatedCheckResource($check))->response();
    }

    public function bounce(
        BouncePostDatedCheckRequest $request,
        PostDatedCheck $postDatedCheck,
        PostDatedCheckService $service,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($postDatedCheck->branch_id, $this->resolveBranchScope(null));

        $check = $service->bounce($postDatedCheck, $request->validated());

        return (new PostDatedCheckResource($check))->response();
    }

    /**
     * Cabang penyimpanan: scope user, lalu cabang permintaan, lalu cabang kepegawaian saat ini.
     * Cabang kepegawaian baru dibaca (lazy) bila dua sumber pertama kosong.
     *
     * @param  array<string, mixed>  $validated
     */
    private function resolveStoreBranchId(Request $request, array $validated): int
    {
        $requestedBranchId = StrictPositiveInt::coerce($validated['branch_id'] ?? null);

        $branchId = $this->resolveBranchScope($requestedBranchId)
            ?? $requestedBranchId
            ?? $this->employmentBranchId($request);

        if ($branchId === null) {
            throw ApiErrorException::translated(422, 'post_dated_check.branch_required', 'post_dated_check.branch_required');
        }

        return $branchId;
    }

    private function employmentBranchId(Request $request): ?int
    {
        $user = $request->user();
        $branchId = $user instanceof User ? $user->employee?->currentEmployment?->branch_id : null;

        return $branchId !== null ? (int) $branchId : null;
    }
}
