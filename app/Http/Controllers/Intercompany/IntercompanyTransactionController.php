<?php

namespace App\Http\Controllers\Intercompany;

use App\Actions\Intercompany\ApproveIntercompanyTransactionAction;
use App\Actions\Intercompany\BuildIntercompanyReconciliationAction;
use App\Actions\Intercompany\CancelIntercompanyTransactionAction;
use App\Actions\Intercompany\PostIntercompanyTransactionAction;
use App\Actions\Intercompany\ReverseIntercompanyTransactionAction;
use App\Actions\Intercompany\SaveIntercompanyTransactionAction;
use App\Actions\Intercompany\SubmitIntercompanyTransactionAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Intercompany\SaveIntercompanyTransactionRequest;
use App\Http\Resources\Intercompany\IntercompanyTransactionResource;
use App\Models\Branch;
use App\Models\IntercompanyTransaction;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Transaksi antar perusahaan (T4D-PR4, #1093). Route key `ulid` (Rule 10).
 *
 * Pengguna tanpa `view_all_companies` hanya melihat dan mengubah dokumen yang melibatkan perusahaan
 * aktifnya sebagai sumber ATAU target; dokumen pasangan perusahaan lain berstatus 404. Pemeriksaan
 * cakupan dijalankan SEBELUM validasi/aksi (anti-oracle).
 */
class IntercompanyTransactionController extends Controller
{
    use ResolvesCompanyScope;

    private const SORTABLE = ['transaction_number', 'transaction_date', 'amount', 'status', 'created_at'];

    public function index(Request $request): JsonResponse
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        $sort = in_array($request->input('sort'), self::SORTABLE, true) ? (string) $request->input('sort') : 'transaction_date';
        $direction = $request->input('direction') === 'asc' ? 'asc' : 'desc';
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);

        $transactions = IntercompanyTransaction::query()
            ->with(IntercompanyTransaction::RESOURCE_RELATIONS)
            ->when($scopeCompanyId !== null, fn (Builder $query) => $this->constrainToScope($query, $request, $scopeCompanyId))
            ->when($this->stringFilter($request, 'status') !== null, fn (Builder $query) => $query->where('status', $this->stringFilter($request, 'status')))
            ->when($this->stringFilter($request, 'transaction_type') !== null, fn (Builder $query) => $query->where('transaction_type', $this->stringFilter($request, 'transaction_type')))
            ->when($this->intFilter($request, 'source_company_id') !== null, fn (Builder $query) => $query->where('source_company_id', $this->intFilter($request, 'source_company_id')))
            ->when($this->intFilter($request, 'target_company_id') !== null, fn (Builder $query) => $query->where('target_company_id', $this->intFilter($request, 'target_company_id')))
            ->when($this->dateFilter($request, 'date_from') !== null, fn (Builder $query) => $query->where('transaction_date', '>=', $this->dateFilter($request, 'date_from')))
            ->when($this->dateFilter($request, 'date_to') !== null, fn (Builder $query) => $query->where('transaction_date', '<=', $this->dateFilter($request, 'date_to')))
            ->when($this->stringFilter($request, 'search') !== null, function (Builder $query) use ($request): void {
                $term = '%' . addcslashes((string) $this->stringFilter($request, 'search'), '%_\\') . '%';
                $query->where(function (Builder $inner) use ($term): void {
                    $inner->where('transaction_number', 'like', $term)->orWhere('reference', 'like', $term);
                });
            })
            ->orderBy($sort, $direction)
            ->orderByDesc('id')
            ->paginate($perPage);

        return IntercompanyTransactionResource::collection($transactions)->response();
    }

    public function show(Request $request, IntercompanyTransaction $intercompanyTransaction): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        return $this->present($intercompanyTransaction);
    }

    public function store(Request $request, SaveIntercompanyTransactionAction $action): JsonResponse
    {
        // Cakupan perusahaan/cabang diperiksa pada input mentah SEBELUM validasi (anti-oracle 422 lintas perusahaan).
        $this->ensurePayloadInScope($request, null);

        $validated = $request->validate(SaveIntercompanyTransactionRequest::rulesFor(true));

        return $this->present($action->create($validated), 201);
    }

    public function update(Request $request, IntercompanyTransaction $intercompanyTransaction, SaveIntercompanyTransactionAction $action): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);
        $this->ensurePayloadInScope($request, $intercompanyTransaction);

        $validated = $request->validate(SaveIntercompanyTransactionRequest::rulesFor(false));

        return $this->present($action->update($intercompanyTransaction, $validated));
    }

    public function destroy(Request $request, IntercompanyTransaction $intercompanyTransaction): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        return DB::transaction(function () use ($intercompanyTransaction): JsonResponse {
            // Status dicek ulang di bawah kunci baris agar tidak balapan dengan submit/approve/post.
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($intercompanyTransaction->id);

            if ($locked->status !== IntercompanyTransaction::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'intercompany.not_draft', 'intercompany.not_draft');
            }

            return $this->destroyModel($locked);
        });
    }

    public function submit(Request $request, IntercompanyTransaction $intercompanyTransaction, SubmitIntercompanyTransactionAction $action): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        return $this->present($action->execute($intercompanyTransaction));
    }

    public function approve(Request $request, IntercompanyTransaction $intercompanyTransaction, ApproveIntercompanyTransactionAction $action): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        return $this->present($action->execute($intercompanyTransaction));
    }

    public function post(Request $request, IntercompanyTransaction $intercompanyTransaction, PostIntercompanyTransactionAction $action): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        return $this->present($action->execute($intercompanyTransaction));
    }

    public function reverse(Request $request, IntercompanyTransaction $intercompanyTransaction, ReverseIntercompanyTransactionAction $action): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        $validated = $request->validate([
            'reversal_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        return $this->present($action->execute($intercompanyTransaction, (string) $validated['reversal_date'], (string) $validated['reason']));
    }

    public function cancel(Request $request, IntercompanyTransaction $intercompanyTransaction, CancelIntercompanyTransactionAction $action): JsonResponse
    {
        $this->ensureInScope($request, $intercompanyTransaction);

        return $this->present($action->execute($intercompanyTransaction));
    }

    /**
     * Rekonsiliasi piutang/utang dan pendapatan/beban per pasangan entitas (posted saja).
     */
    public function reconciliation(Request $request, BuildIntercompanyReconciliationAction $action): JsonResponse
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        // Pengguna terbatas tidak mendapat `exists:companies` (oracle keberadaan perusahaan lain): id asing
        // cukup menghasilkan hasil kosong karena query sudah dibatasi ke perusahaan aktif.
        $companyRule = ['bail', 'nullable', 'integer', 'min:1', 'max:999999999999999999'];
        if ($scopeCompanyId === null) {
            $companyRule[] = 'exists:companies,id';
        }

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'date_from' => [
                'bail',
                'nullable',
                'date_format:Y-m-d',
                Rule::when(
                    $request->filled('as_of_date'),
                    ['before_or_equal:as_of_date'],
                    ['before_or_equal:' . now()->toDateString()],
                ),
            ],
            'source_company_id' => $companyRule,
            'target_company_id' => $companyRule,
        ]);

        return response()->json([
            'data' => $action->execute(
                (string) ($validated['as_of_date'] ?? now()->toDateString()),
                $validated['date_from'] ?? null,
                $scopeCompanyId,
                isset($validated['source_company_id']) ? (int) $validated['source_company_id'] : null,
                isset($validated['target_company_id']) ? (int) $validated['target_company_id'] : null,
            ),
        ]);
    }

    /**
     * null = admin lintas perusahaan (tanpa batas); selain itu perusahaan aktif request.
     */
    private function scopeCompanyId(Request $request): ?int
    {
        if (app(CompanyScopeResolver::class)->userCanViewAllCompanies($request->user())) {
            return null;
        }

        return $this->activeCompanyId($request);
    }

    /**
     * Dokumen di luar pasangan perusahaan aktif, atau milik cabang di luar cakupan cabang pengguna pada sisi
     * perusahaan aktifnya, berstatus 404 (tidak membocorkan keberadaan). Sisi tanpa cabang = tingkat perusahaan.
     */
    private function ensureInScope(Request $request, IntercompanyTransaction $transaction): void
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        if ($scopeCompanyId === null) {
            return;
        }

        $isSource = (int) $transaction->source_company_id === $scopeCompanyId;
        $isTarget = (int) $transaction->target_company_id === $scopeCompanyId;

        if (! $isSource && ! $isTarget) {
            abort(404);
        }

        $allowed = $this->allowedBranchIds($request, $scopeCompanyId);

        foreach ([[$isSource, $transaction->source_branch_id], [$isTarget, $transaction->target_branch_id]] as [$involved, $branchId]) {
            if ($involved && $branchId !== null && ! in_array((int) $branchId, $allowed, true)) {
                abort(404);
            }
        }
    }

    /**
     * Daftar: perusahaan aktif sebagai sumber/target, dengan cabang sisi itu null atau diizinkan.
     *
     * @param  Builder<IntercompanyTransaction>  $query
     * @return Builder<IntercompanyTransaction>
     */
    private function constrainToScope(Builder $query, Request $request, int $scopeCompanyId): Builder
    {
        $allowed = $this->allowedBranchIds($request, $scopeCompanyId);

        return $query->where(function (Builder $outer) use ($scopeCompanyId, $allowed): void {
            $outer->where(function (Builder $side) use ($scopeCompanyId, $allowed): void {
                $side->where('source_company_id', $scopeCompanyId)
                    ->where(fn (Builder $branch) => $branch->whereNull('source_branch_id')->orWhereIn('source_branch_id', $allowed));
            })->orWhere(function (Builder $side) use ($scopeCompanyId, $allowed): void {
                $side->where('target_company_id', $scopeCompanyId)
                    ->where(fn (Builder $branch) => $branch->whereNull('target_branch_id')->orWhereIn('target_branch_id', $allowed));
            });
        });
    }

    /**
     * Cabang yang diizinkan bagi pengguna di perusahaan $companyId, termasuk cabang legacy tanpa `company_id`
     * bila $companyId adalah perusahaan default (selaras SaveIntercompanyTransactionAction::assertBranchBelongsTo).
     *
     * @return list<int>
     */
    private function allowedBranchIds(Request $request, int $companyId): array
    {
        $resolver = app(BranchScopeResolver::class);
        $user = $request->user();
        $allowed = $resolver->allowedBranchIds($user, $companyId);

        if ($user !== null && $companyId === app(CompanyScopeResolver::class)->defaultCompanyId()) {
            $legacy = Branch::query()->whereNull('company_id');

            if (! $resolver->userCanViewAllBranches($user)) {
                $ownBranchId = $resolver->resolveUserBranchId($user);

                if ($ownBranchId !== null) {
                    $legacy->whereKey($ownBranchId);
                }
            }

            $allowed = array_values(array_unique([...$allowed, ...$legacy->pluck('id')->map(fn ($id): int => (int) $id)->all()]));
        }

        return $allowed;
    }

    /**
     * Pengguna terbatas hanya boleh menulis dokumen yang melibatkan perusahaan aktifnya, dan cabang milik
     * perusahaan aktif itu wajib termasuk cabang yang diizinkan baginya (BranchScopeResolver).
     * Dijalankan pada input mentah sebelum validasi. Setiap field dinilai MANDIRI: nilai non-ID polos pada satu
     * field tidak membatalkan pemeriksaan field lain (mencegah bypass 403 menjadi oracle 422). Nilai cacat
     * dianggap tidak diketahui (dilewati untuk field itu saja; validasi yang menolaknya). PUT parsial memakai
     * nilai dokumen saat ini untuk perusahaan yang tidak dikirim.
     */
    private function ensurePayloadInScope(Request $request, ?IntercompanyTransaction $current): void
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        if ($scopeCompanyId === null) {
            return;
        }

        $sourceCompanyId = $this->plainId($request->input('source_company_id')) ?? $current?->source_company_id;
        $targetCompanyId = $this->plainId($request->input('target_company_id')) ?? $current?->target_company_id;

        if (
            ($sourceCompanyId !== null || $targetCompanyId !== null)
            && $scopeCompanyId !== (int) $sourceCompanyId
            && $scopeCompanyId !== (int) $targetCompanyId
        ) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $allowedBranchIds = $this->allowedBranchIds($request, $scopeCompanyId);
        $defaultCompanyId = app(CompanyScopeResolver::class)->defaultCompanyId();

        foreach (['source_branch_id', 'target_branch_id'] as $key) {
            $branchId = $this->plainId($request->input($key));

            if ($branchId === null || in_array($branchId, $allowedBranchIds, true)) {
                continue;
            }

            // Cabang milik perusahaan aktif (termasuk legacy tanpa company_id = default) tetapi di luar cakupan
            // cabang pengguna -> 403. Cabang perusahaan lain diputuskan aksi (422 branch_company_mismatch).
            $branch = Branch::query()->whereKey($branchId)->first(['id', 'company_id']);
            $branchCompanyId = $branch === null ? null : ($branch->company_id !== null ? (int) $branch->company_id : $defaultCompanyId);

            if ($branchCompanyId === $scopeCompanyId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }
        }
    }

    private function plainId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/\A[1-9]\d{0,17}\z/', $value) === 1 ? (int) $value : null;
    }

    private function stringFilter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function intFilter(Request $request, string $key): ?int
    {
        $value = $request->input($key);

        return is_scalar($value) && ! is_bool($value) && ctype_digit((string) $value) && strlen((string) $value) <= 18 ? (int) $value : null;
    }

    private function dateFilter(Request $request, string $key): ?string
    {
        $value = $request->input($key);

        return is_string($value) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value) === 1 ? $value : null;
    }

    private function present(IntercompanyTransaction $transaction, int $status = 200): JsonResponse
    {
        $transaction->load(IntercompanyTransaction::RESOURCE_RELATIONS);

        return (new IntercompanyTransactionResource($transaction))->response()->setStatusCode($status);
    }
}
