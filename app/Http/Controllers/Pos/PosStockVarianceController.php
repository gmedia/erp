<?php

namespace App\Http\Controllers\Pos;

use App\Actions\Pos\ReconcilePosStockVarianceAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosStockVariance;
use App\Models\Product;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Access\BranchScopeResolver;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Endpoint back-office ERP untuk antrean selisih stok POS (T6C-POS-PR11, #1265).
 *
 * Route key `ulid` (Rule 10). Terlingkup perusahaan aktif + cabang operator; record di luar
 * cakupan = 404 seragam, dicek SEBELUM validasi payload atau mutasi (anti-oracle lintas
 * perusahaan/cabang). Token kasir `pos:operate` ditolak middleware
 * `RejectRestrictedTokenOnGeneralApi` di grup `auth:sanctum` umum.
 */
class PosStockVarianceController extends Controller
{
    use ResolvesCompanyScope;

    /**
     * Scope dicek manual agar lintas perusahaan/cabang menjawab 404 seragam, bukan 403 generik
     * trait sebelum validasi.
     *
     * @return array<int, array{middleware: Closure, options: array<string, mixed>}>
     */
    public function getMiddleware(): array
    {
        return [];
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['bail', 'nullable', 'string', 'max:120'],
            'status' => ['bail', 'nullable', 'string', 'max:40'],
            'branch_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'warehouse_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'product_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'search' => ['bail', 'nullable', 'string', 'max:191'],
            'per_page' => ['bail', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $companyId = $this->activeCompanyId($request);
        $branchId = $this->operatorBranchId(
            $companyId,
            isset($validated['branch_id']) ? (int) $validated['branch_id'] : null,
        );
        $perPage = isset($validated['per_page']) ? (int) $validated['per_page'] : 15;
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';

        $variances = PosStockVariance::query()
            ->where('company_id', $companyId)
            ->when($branchId !== null, fn (Builder $query) => $query->where('branch_id', $branchId))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $term) => $term
                ->whereHas('posOrder', fn (Builder $order) => $order->where('order_number', 'like', "%{$search}%"))
                ->orWhereHas('product', fn (Builder $product) => $product
                    ->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%"))))
            ->when(isset($validated['status']), fn (Builder $query) => $query->where('status', (string) $validated['status']))
            ->when(isset($validated['branch_id']), fn (Builder $query) => $query->where('branch_id', (int) $validated['branch_id']))
            ->when(isset($validated['warehouse_id']), fn (Builder $query) => $query->where('warehouse_id', (int) $validated['warehouse_id']))
            ->when(isset($validated['product_id']), fn (Builder $query) => $query->where('product_id', (int) $validated['product_id']))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%' . addcslashes($search, '%_\\') . '%';

                $query->where(function (Builder $inner) use ($term): void {
                    $inner->whereHas('posOrder', fn (Builder $order) => $order->where('order_number', 'like', $term))
                        ->orWhereHas('product', fn (Builder $product) => $product->where('name', 'like', $term));
                });
            })
            ->with($this->relations())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            ...$variances->toArray(),
            'data' => $variances->getCollection()
                ->map(fn (PosStockVariance $variance): array => $this->serialize($variance))
                ->values()
                ->all(),
            'meta' => [
                'current_page' => $variances->currentPage(),
                'last_page' => $variances->lastPage(),
                'per_page' => $variances->perPage(),
                'total' => $variances->total(),
                'from' => $variances->firstItem() ?? 0,
                'to' => $variances->lastItem() ?? 0,
            ],
        ]);
    }

    public function show(Request $request, PosStockVariance $posStockVariance): JsonResponse
    {
        $this->ensureInScope($request, $posStockVariance);

        return response()->json([
            'data' => $this->serialize($posStockVariance->load($this->relations())),
        ]);
    }

    public function reconcile(
        Request $request,
        PosStockVariance $posStockVariance,
        ReconcilePosStockVarianceAction $action,
    ): JsonResponse {
        $this->ensureInScope($request, $posStockVariance);

        $validated = $request->validate([
            'resolution_mode' => [
                'bail',
                'required',
                'string',
                'in:' . implode(',', [
                    ReconcilePosStockVarianceAction::MODE_RECEIPT,
                    ReconcilePosStockVarianceAction::MODE_TRANSFER,
                    ReconcilePosStockVarianceAction::MODE_INBOUND_ADJUSTMENT,
                    ReconcilePosStockVarianceAction::MODE_STOCKTAKE,
                ]),
            ],
            'notes' => ['bail', 'nullable', 'string', 'max:2000'],
            'allow_expired_lot' => ['bail', 'nullable', 'boolean'],
            'counter_account_id' => ['bail', 'nullable', 'integer', 'min:1'],
            'lot_allocations' => ['bail', 'nullable', 'array', 'max:100'],
            'lot_allocations.*.product_lot_id' => ['bail', 'required', 'integer', 'min:1'],
            'lot_allocations.*.quantity' => ['bail', 'required', 'regex:/^\d{1,13}(\.\d{1,2})?$/'],
            'serial_numbers' => ['bail', 'nullable', 'array', 'max:100'],
            'serial_numbers.*' => ['bail', 'required', 'string', 'max:191'],
        ]);

        $actor = Auth::user();

        if (! $actor instanceof User) {
            throw new NotFoundHttpException;
        }

        $variance = $action->execute($posStockVariance, $validated, $actor);

        return response()->json([
            'data' => $this->serialize($variance->load($this->relations())),
        ]);
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return [
            'posOrder:id,ulid,order_number,status,stock_reconciliation_status,effective_posting_date,tax_status,tax_treatment,transacted_at',
            'posOrder.payments:id,pos_order_id,proof_status',
            'posOrderItem:id,quantity,allocated_quantity,shortage_quantity,scanned_serial_numbers,lot_reconciliation_status',
            'product:id,name',
            'warehouse:id,name',
            'branch:id,name',
            'resolver:id,name',
            'resolutionJournalEntry:id,ulid,entry_number',
        ];
    }

    private function ensureInScope(Request $request, PosStockVariance $variance): void
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->operatorBranchId($companyId, null);

        if ((int) $variance->company_id !== $companyId
            || ($branchId !== null && (int) $variance->branch_id !== $branchId)) {
            throw new NotFoundHttpException;
        }
    }

    private function operatorBranchId(int $companyId, ?int $requestedBranchId): ?int
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }

        $this->assertActiveEmployment($user, $companyId);

        try {
            return app(BranchScopeResolver::class)->resolve(
                $user,
                $requestedBranchId,
                strict: true,
                companyId: $companyId,
            );
        } catch (ApiErrorException) {
            // Cabang di luar cakupan operator diperlakukan sebagai tidak ada (404 seragam).
            throw new NotFoundHttpException;
        }
    }

    /**
     * Fail-closed seperti `EnsurePosTerminalContext`: operator back-office wajib punya kepegawaian
     * aktif di perusahaan aktif. Tanpa pengecekan ini, mantan pegawai (currentEmployment = null)
     * dapat jatuh ke perusahaan default melalui CompanyScopeResolver.
     */
    private function assertActiveEmployment(User $user, int $companyId): void
    {
        $employee = $user->employee;

        if ($employee === null) {
            throw new NotFoundHttpException;
        }

        $employment = $employee->currentEmployment;

        if ($employment === null || ! $employment->is_current) {
            throw new NotFoundHttpException;
        }

        if ($employment->termination_date !== null && ! $employment->termination_date->isFuture()) {
            throw new NotFoundHttpException;
        }

        if (! Company::query()->whereKey($companyId)->where('is_active', true)->exists()) {
            throw new NotFoundHttpException;
        }

        $employmentCompanyId = $employment->company_id ?? $employment->branch?->company_id;

        if (! app(CompanyScopeResolver::class)->userCanViewAllCompanies($user)
            && (int) $employmentCompanyId !== $companyId) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(PosStockVariance $variance): array
    {
        /** @var PosOrder|null $order */
        $order = $variance->posOrder;
        /** @var PosOrderItem|null $item */
        $item = $variance->posOrderItem;
        /** @var Product|null $product */
        $product = $variance->product;
        /** @var Warehouse|null $warehouse */
        $warehouse = $variance->warehouse;
        /** @var Branch|null $branch */
        $branch = $variance->branch;
        /** @var User|null $resolver */
        $resolver = $variance->resolver;
        $journalEntry = $variance->resolutionJournalEntry;

        return [
            'id' => $variance->id,
            'ulid' => $variance->ulid,
            'company_id' => $variance->company_id,
            'branch_id' => $variance->branch_id,
            'warehouse_id' => $variance->warehouse_id,
            'pos_order_id' => $variance->pos_order_id,
            'pos_order_item_id' => $variance->pos_order_item_id,
            'product_id' => $variance->product_id,
            'tracking_mode' => $variance->tracking_mode,
            'shortage_quantity' => (string) $variance->shortage_quantity,
            'provisional_unit_cost' => (string) $variance->provisional_unit_cost,
            'provisional_cogs_amount' => (string) $variance->provisional_cogs_amount,
            'status' => $variance->status,
            'resolution_journal_entry_id' => $variance->resolution_journal_entry_id,
            'resolved_by' => $variance->resolved_by,
            'resolved_at' => $variance->resolved_at?->toIso8601String(),
            'notes' => $variance->notes,
            'created_at' => $variance->created_at?->toIso8601String(),
            'updated_at' => $variance->updated_at?->toIso8601String(),
            'pos_order' => $order === null ? null : [
                'id' => $order->id,
                'ulid' => $order->ulid,
                'order_number' => $order->order_number,
                'status' => $order->status,
                'stock_reconciliation_status' => $order->stock_reconciliation_status,
                'effective_posting_date' => $order->effective_posting_date->toDateString(),
                'tax_status' => $order->tax_status,
                'tax_treatment' => $order->tax_treatment,
                'transacted_at' => $order->transacted_at->toIso8601String(),
                'pending_payment_proofs_count' => $this->pendingPaymentProofsCount($order),
            ],
            'pos_order_item' => $item === null ? null : [
                'id' => $item->id,
                'quantity' => (string) $item->quantity,
                'allocated_quantity' => (string) $item->allocated_quantity,
                'shortage_quantity' => (string) $item->shortage_quantity,
                'scanned_serial_numbers' => $item->scanned_serial_numbers ?? [],
                'lot_reconciliation_status' => $item->lot_reconciliation_status,
                'lot_status' => $item->lot_reconciliation_status,
            ],
            'product' => $product === null ? null : [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
            ],
            'warehouse' => $warehouse === null ? null : [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
            ],
            'branch' => $branch === null ? null : [
                'id' => $branch->id,
                'name' => $branch->name,
            ],
            'resolver' => $resolver === null ? null : [
                'id' => $resolver->id,
                'name' => $resolver->name,
            ],
            'resolution_journal_entry' => $journalEntry === null ? null : [
                'id' => $journalEntry->id,
                'ulid' => $journalEntry->ulid,
                'entry_number' => $journalEntry->entry_number,
            ],
        ];
    }

    private function pendingPaymentProofsCount(PosOrder $order): int
    {
        if ($order->relationLoaded('payments')) {
            return $order->payments
                ->where('proof_status', PosPayment::PROOF_PENDING_UPLOAD)
                ->count();
        }

        return $order->payments()
            ->where('proof_status', PosPayment::PROOF_PENDING_UPLOAD)
            ->count();
    }
}
