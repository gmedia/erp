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
            ->when($scopeCompanyId !== null, fn (Builder $query) => $query->involvingCompany($scopeCompanyId))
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

        if ($intercompanyTransaction->status !== IntercompanyTransaction::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'intercompany.not_draft', 'intercompany.not_draft');
        }

        return $this->destroyModel($intercompanyTransaction);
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

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date_format:Y-m-d'],
            'date_from' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:as_of_date'],
            'source_company_id' => ['bail', 'nullable', 'integer', 'exists:companies,id'],
            'target_company_id' => ['bail', 'nullable', 'integer', 'exists:companies,id'],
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
     * Dokumen di luar pasangan perusahaan aktif berstatus 404 (tidak membocorkan keberadaan).
     */
    private function ensureInScope(Request $request, IntercompanyTransaction $transaction): void
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        if (
            $scopeCompanyId !== null
            && (int) $transaction->source_company_id !== $scopeCompanyId
            && (int) $transaction->target_company_id !== $scopeCompanyId
        ) {
            abort(404);
        }
    }

    /**
     * Pengguna terbatas hanya boleh menulis dokumen yang melibatkan perusahaan aktifnya, dan cabang di
     * sisi perusahaan aktif itu wajib termasuk cabang yang diizinkan baginya (BranchScopeResolver).
     * Dijalankan pada input mentah sebelum validasi; nilai non-ID polos dilewati agar validasi yang menolaknya.
     * PUT parsial memakai nilai dokumen saat ini untuk atribut yang tidak dikirim.
     */
    private function ensurePayloadInScope(Request $request, ?IntercompanyTransaction $current): void
    {
        $scopeCompanyId = $this->scopeCompanyId($request);

        if ($scopeCompanyId === null) {
            return;
        }

        // Nilai yang dikirim tetapi bukan ID polos (array/bool/notasi) ditolak validasi (422); jangan ditebak di sini.
        foreach (['source_company_id', 'target_company_id', 'source_branch_id', 'target_branch_id'] as $key) {
            if ($request->has($key) && $request->input($key) !== null && $this->plainId($request->input($key)) === null) {
                return;
            }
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

        $allowedBranchIds = app(BranchScopeResolver::class)->allowedBranchIds($request->user(), $scopeCompanyId);

        foreach (['source_branch_id', 'target_branch_id'] as $key) {
            $branchId = $this->plainId($request->input($key));

            // Cabang milik perusahaan aktif tetapi di luar cakupan cabang pengguna -> 403. Cabang milik perusahaan
            // lain diputuskan aksi (422 branch_company_mismatch).
            if (
                $branchId !== null
                && ! in_array($branchId, $allowedBranchIds, true)
                && Branch::query()->whereKey($branchId)->where('company_id', $scopeCompanyId)->exists()
            ) {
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
