<?php

namespace App\Http\Controllers\Treasury;

use App\Actions\PettyCash\CancelPettyCashTransactionAction;
use App\Actions\PettyCash\CreatePettyCashTransactionAction;
use App\Actions\PettyCash\PostPettyCashTransactionAction;
use App\Actions\PettyCash\UpdatePettyCashTransactionAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Requests\Treasury\SavePettyCashTransactionRequest;
use App\Http\Resources\Treasury\PettyCashTransactionResource;
use App\Models\PettyCashFund;
use App\Models\PettyCashTransaction;
use App\Support\Company\CompanyQueryScope;
use App\Support\Uploads\UploadTokenRule;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Transaksi kas kecil (T3B-PR1, #1036). Branch-scoped: record di luar cabang user -> 404.
 *
 * Transaksi berstatus draft dapat diubah/dihapus. Posting dan pembatalan mengubah saldo dana
 * lewat action yang mengunci baris dana.
 */
class PettyCashTransactionController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 15), 1), 100);
        $scopedBranchId = $this->resolveBranchFromRequest($request);
        $search = is_string($request->input('search')) ? trim((string) $request->input('search')) : '';
        $term = '%' . addcslashes($search, '%_\\') . '%';

        $companyId = $this->activeCompanyId($request);

        $transactions = PettyCashTransaction::query()
            ->with(PettyCashTransaction::RESOURCE_RELATIONS)
            ->tap(fn ($query) => CompanyQueryScope::apply($query, $companyId))
            ->when($scopedBranchId !== null, fn ($query) => $query->where('branch_id', $scopedBranchId))
            ->when($search !== '', fn ($query) => $query->where(fn ($sub) => $sub
                ->where('transaction_number', 'like', $term)
                ->orWhere('description', 'like', $term)))
            ->when(is_string($request->input('status')) && $request->input('status') !== '', fn ($query) => $query->where('status', (string) $request->input('status')))
            ->when(is_string($request->input('type')) && $request->input('type') !== '', fn ($query) => $query->where('type', (string) $request->input('type')))
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return PettyCashTransactionResource::collection($transactions)->response();
    }

    public function show(PettyCashTransaction $pettyCashTransaction): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashTransaction->branch_id, $this->resolveBranchScope(null));

        return $this->present($pettyCashTransaction);
    }

    public function store(Request $request, CreatePettyCashTransactionAction $action): JsonResponse
    {
        // Cakupan cabang dana diperiksa lebih dulu agar keberadaan dana cabang lain tidak bocor lewat 422 (B5).
        $fundId = $request->input('petty_cash_fund_id');
        // Bentuk yang dipaksa DB (`true`, `1.0`, `"+1"`) tetap dipetakan ke id; validasi menolaknya sesudah cek cakupan.
        $coercedFundId = StrictPositiveInt::coerce($fundId);
        $fund = $coercedFundId !== null ? PettyCashFund::query()->whereKey($coercedFundId)->first() : null;

        if ($fund !== null) {
            $this->abortUnlessCompanyInScope($request, $fund->company_id !== null ? (int) $fund->company_id : $this->companyScopeResolver()->defaultCompanyId());
            $this->ensureRecordInAllowedBranch($fund->branch_id, $this->resolveBranchScope(null));
        }

        $validated = $request->validate(SavePettyCashTransactionRequest::rulesFor(isCreate: true));

        $transaction = $action->execute($validated);

        return $this->present($transaction, 201);
    }

    public function update(Request $request, PettyCashTransaction $pettyCashTransaction, UpdatePettyCashTransactionAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashTransaction->branch_id, $this->resolveBranchScope(null));
        $this->guardDraft($pettyCashTransaction);

        $validated = $request->validate(SavePettyCashTransactionRequest::rulesFor(isCreate: false));

        $updated = $action->execute($pettyCashTransaction, $validated);

        return $this->present($updated);
    }

    public function destroy(PettyCashTransaction $pettyCashTransaction): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashTransaction->branch_id, $this->resolveBranchScope(null));
        $this->guardDraft($pettyCashTransaction);

        return $this->destroyModel($pettyCashTransaction);
    }

    /**
     * Posting transaksi draft. Kwitansi opsional lewat `receipt_upload_id` pada body.
     */
    public function post(Request $request, PettyCashTransaction $pettyCashTransaction, PostPettyCashTransactionAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashTransaction->branch_id, $this->resolveBranchScope(null));

        // Token wajib milik user aktif, purpose petty_cash_voucher, belum kedaluwarsa/terpakai (B4).
        $validated = $request->validate([
            'receipt_upload_id' => ['nullable', 'string', 'size:26', new UploadTokenRule('petty_cash_voucher')],
        ]);

        $receiptUploadId = $validated['receipt_upload_id'] ?? null;

        $posted = $action->execute($pettyCashTransaction, $receiptUploadId);

        return $this->present($posted);
    }

    public function cancel(PettyCashTransaction $pettyCashTransaction, CancelPettyCashTransactionAction $action): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($pettyCashTransaction->branch_id, $this->resolveBranchScope(null));

        return $this->present($action->execute($pettyCashTransaction));
    }

    /**
     * Hanya transaksi draft yang boleh diubah atau dihapus (422 selain itu).
     */
    private function guardDraft(PettyCashTransaction $transaction): void
    {
        if ($transaction->status !== PettyCashTransaction::STATUS_DRAFT) {
            throw ApiErrorException::translated(422, 'treasury.not_draft', 'treasury.not_draft');
        }
    }

    private function present(PettyCashTransaction $transaction, int $status = 200): JsonResponse
    {
        $transaction->load(PettyCashTransaction::RESOURCE_RELATIONS);

        return (new PettyCashTransactionResource($transaction))->response()->setStatusCode($status);
    }
}
