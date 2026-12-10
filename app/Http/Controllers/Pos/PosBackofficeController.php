<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pos;

use App\Actions\Pos\ClosePosShiftAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Http\Resources\Pos\PosShiftResource;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\PaymentGatewayConfig;
use App\Models\PosAuthSession;
use App\Models\PosCashMovement;
use App\Models\PosOrder;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Access\BranchScopeResolver;
use App\Support\Accounting\PostableAccountRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Back-Office POS: master terminal kasir dan audit Z-Report shift (T6C-POS-PR12, #1268).
 *
 * Semua endpoint berada di `/api/pos/*` umum (token kasir `pos:operate` ditolak middleware).
 * Cakupan perusahaan aktif dari {@see ResolvesCompanyScope}; record ULID milik perusahaan lain
 * dijawab uniform 404 SEBELUM validasi (anti-oracle). Cabang di luar cakupan user juga 404 pada
 * record route-bound dan 403 saat meminta `branch_id` lain pada daftar/simpan.
 */
class PosBackofficeController extends Controller
{
    use ResolvesCompanyScope;

    public function __construct(private readonly ClosePosShiftAction $closeShift) {}

    public function terminals(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $user = $request->user();

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'bail'],
            'is_active' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $branchId = $this->resolveBranchScope($request, isset($data['branch_id']) ? (int) $data['branch_id'] : null);

        $query = PosTerminal::query()
            ->where('company_id', $companyId)
            ->with([
                'branch:id,name',
                'warehouse:id,name',
                'cashDrawerAccount:id,code,name',
                'defaultWalkinCustomer:id,name',
                'paymentGatewayConfig:id,display_label',
            ])
            ->when(is_string($data['search'] ?? null) && $data['search'] !== '', function (Builder $query) use ($data): void {
                $search = addcslashes((string) $data['search'], '%_\\');
                $query->where(fn (Builder $inner) => $inner
                    ->where('code', 'like', '%' . $search . '%')
                    ->orWhere('name', 'like', '%' . $search . '%'));
            })
            ->when(
                array_key_exists('is_active', $data) && $data['is_active'] !== null,
                fn (Builder $query) => $query->where(
                    'is_active',
                    filter_var($data['is_active'], FILTER_VALIDATE_BOOLEAN),
                ),
            )
            ->orderBy('code')
            ->orderBy('id');

        $this->applyBranchFilter($query, $branchId, $user, $companyId);

        $terminals = $query->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'data' => $terminals->getCollection()
                ->map(fn (PosTerminal $terminal): array => $this->terminalPayload($terminal))
                ->all(),
            'meta' => [
                'current_page' => $terminals->currentPage(),
                'last_page' => $terminals->lastPage(),
                'per_page' => $terminals->perPage(),
                'total' => $terminals->total(),
                'from' => $terminals->firstItem() ?? 0,
                'to' => $terminals->lastItem() ?? 0,
            ],
        ]);
    }

    public function storeTerminal(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        // Cakupan cabang diperiksa dari nilai skalar SEBELUM Rule::unique/Rule::exists berjalan,
        // agar user terbatas cabang tidak pernah menerima oracle 422 atas cabang yang bukan haknya.
        $this->assertRequestedBranchInScope($request);
        $validated = $this->validateTerminalPayload($request, $companyId, null);

        $terminal = PosTerminal::query()->create([
            'company_id' => $companyId,
            ...$this->terminalAttributes($validated),
        ]);

        return response()->json(['data' => $this->terminalPayload($terminal)], 201);
    }

    public function updateTerminal(Request $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->assertBranchAllowed($request, (int) $posTerminal->branch_id);
        $companyId = $this->activeCompanyId($request);
        $this->assertRequestedBranchInScope($request);
        $validated = $this->validateTerminalPayload($request, $companyId, $posTerminal);

        $this->assertTerminalMutationAllowed($posTerminal, $validated);

        $deactivates = array_key_exists('is_active', $validated)
            && ! (bool) $validated['is_active']
            && (bool) $posTerminal->is_active;

        DB::transaction(function () use ($posTerminal, $validated, $deactivates): void {
            $posTerminal->update($this->terminalAttributes($validated));

            if ($deactivates) {
                $this->revokeTerminalAccess($posTerminal);
            }
        });

        return response()->json(['data' => $this->terminalPayload($posTerminal->refresh())]);
    }

    public function unbindDevice(Request $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->assertBranchAllowed($request, (int) $posTerminal->branch_id);

        DB::transaction(function () use ($posTerminal): void {
            $this->revokeTerminalAccess($posTerminal);
            $posTerminal->forceFill(['device_identity_hash' => null])->save();
        });

        return response()->json(['data' => $this->terminalPayload($posTerminal->refresh())]);
    }

    public function destroyTerminal(Request $request, PosTerminal $posTerminal): JsonResponse
    {
        $this->assertBranchAllowed($request, (int) $posTerminal->branch_id);

        $inUse = PosShift::query()->where('pos_terminal_id', (int) $posTerminal->id)->exists()
            || PosOrder::query()->where('pos_terminal_id', (int) $posTerminal->id)->exists()
            || PersonalAccessToken::query()->where('pos_terminal_id', (int) $posTerminal->id)->exists();

        if ($inUse) {
            throw ApiErrorException::translated(422, 'pos.terminal_in_use', 'pos.terminal_in_use');
        }

        return $this->destroyModel($posTerminal);
    }

    public function shifts(Request $request): JsonResponse
    {
        $companyId = $this->activeCompanyId($request);
        $user = $request->user();

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:open,closing_review,closed'],
            'branch_id' => ['nullable', 'integer', 'min:1', 'bail'],
            'pos_terminal_id' => ['nullable', 'integer', 'min:1', 'bail'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $branchId = $this->resolveBranchScope($request, isset($data['branch_id']) ? (int) $data['branch_id'] : null);

        $query = PosShift::query()
            ->where('company_id', $companyId)
            ->with(['branch:id,name', 'posTerminal:id,code,name', 'cashier:id,name'])
            ->when(is_string($data['search'] ?? null) && $data['search'] !== '', function (Builder $query) use ($data): void {
                $search = addcslashes((string) $data['search'], '%_\\');
                $query->where('shift_number', 'like', '%' . $search . '%');
            })
            ->when(isset($data['status']), fn (Builder $query) => $query->where('status', $data['status']))
            ->when(isset($data['pos_terminal_id']), fn (Builder $query) => $query->where('pos_terminal_id', (int) $data['pos_terminal_id']))
            ->orderByDesc('id');

        $this->applyBranchFilter($query, $branchId, $user, $companyId);

        $shifts = $query->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'data' => $shifts->getCollection()
                ->map(fn (PosShift $shift): array => $this->shiftPayload($shift))
                ->all(),
            'meta' => [
                'current_page' => $shifts->currentPage(),
                'last_page' => $shifts->lastPage(),
                'per_page' => $shifts->perPage(),
                'total' => $shifts->total(),
                'from' => $shifts->firstItem() ?? 0,
                'to' => $shifts->lastItem() ?? 0,
            ],
        ]);
    }

    public function showShift(Request $request, PosShift $posShift): JsonResponse
    {
        $this->assertBranchAllowed($request, (int) $posShift->branch_id);

        return response()->json(['data' => $this->shiftReportPayload($posShift)]);
    }

    public function approveShiftVariance(Request $request, PosShift $posShift): JsonResponse
    {
        $this->assertBranchAllowed($request, (int) $posShift->branch_id);

        $terminal = PosTerminal::query()->find((int) $posShift->pos_terminal_id);

        if (! $terminal instanceof PosTerminal) {
            throw new NotFoundHttpException;
        }

        $shift = $this->closeShift->approveVariance($terminal, $posShift, $request->user());

        return response()->json(['data' => $this->shiftPayload($shift)]);
    }

    /**
     * Kontrak back-office menyembunyikan keberadaan record perusahaan lain (404, bukan 403).
     */
    protected function hidesForeignCompanyRecords(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTerminalPayload(Request $request, int $companyId, ?PosTerminal $terminal): array
    {
        $required = $terminal === null ? ['required'] : ['sometimes', 'required'];
        $optional = ['sometimes', 'nullable'];
        // Baris legacy tanpa company_id hanya milik perusahaan default; perusahaan lain tidak boleh
        // mengikat data bersama tersebut (selaras ResolvesCompanyScope & BranchScopeResolver).
        $includeLegacy = $companyId === app(CompanyScopeResolver::class)->defaultCompanyId();
        $companyOwned = function (string $table) use ($companyId, $includeLegacy): Exists {
            return Rule::exists($table, 'id')->where(function ($query) use ($companyId, $includeLegacy): void {
                $query->where('company_id', $companyId);

                if ($includeLegacy) {
                    $query->orWhereNull('company_id');
                }
            });
        };
        $companyBranches = $companyOwned('branches');
        $companyWarehouses = $companyOwned('warehouses');
        $companyCustomers = $companyOwned('customers');
        $companyGateways = Rule::exists('payment_gateway_configs', 'id')
            ->where('company_id', $companyId);
        $uniqueCode = Rule::unique('pos_terminals', 'code')
            ->where(fn ($query) => $query->where('company_id', $companyId))
            ->ignore($terminal?->id);

        $validated = $request->validate([
            'code' => [...$required, 'bail', 'string', 'max:50', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/D', $uniqueCode],
            'name' => [...$required, 'bail', 'string', 'max:150'],
            'branch_id' => [...$required, 'bail', 'integer', 'min:1', $companyBranches],
            'warehouse_id' => [...$required, 'bail', 'integer', 'min:1', $companyWarehouses],
            'cash_drawer_account_id' => [...$required, 'bail', 'integer', 'min:1', PostableAccountRule::make()],
            'default_walkin_customer_id' => [...$optional, 'bail', 'integer', 'min:1', $companyCustomers],
            'payment_gateway_config_id' => [...$optional, 'bail', 'integer', 'min:1', $companyGateways],
            'require_payment_proof' => ['sometimes', 'bail', 'boolean'],
            'rounding_step' => ['sometimes', 'bail', 'integer', 'min:0', 'max:1000000'],
            'receipt_header' => [...$optional, 'bail', 'string', 'max:1000'],
            'receipt_footer' => [...$optional, 'bail', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'bail', 'boolean'],
        ]);

        $effectiveBranchId = (int) ($validated['branch_id']
            ?? ($terminal instanceof PosTerminal ? $terminal->branch_id : 0));
        $warehouseId = (int) ($validated['warehouse_id']
            ?? ($terminal instanceof PosTerminal ? $terminal->warehouse_id : 0));
        $warehouseBranchId = Warehouse::query()->whereKey($warehouseId)->value('branch_id');

        if ($warehouseBranchId === null || (int) $warehouseBranchId !== $effectiveBranchId) {
            throw ApiErrorException::translated(422, 'pos.warehouse_branch_mismatch', 'pos.warehouse_branch_mismatch');
        }

        return $validated;
    }

    /**
     * Periksa `branch_id` payload skalar sebelum validasi database agar tidak bocor oracle 422.
     */
    private function assertRequestedBranchInScope(Request $request): void
    {
        $requested = $request->input('branch_id');

        if ($requested === null || $requested === '' || ! is_numeric($requested)) {
            return;
        }

        $this->resolveBranchScope($request, (int) $requested);
    }

    /**
     * Terminal yang masih memiliki shift `open`/`closing_review` tidak boleh dipindah cabang/gudang
     * atau diganti akun laci: shift berjalan akan kehilangan konteks kas dan laporan Z.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertTerminalMutationAllowed(PosTerminal $terminal, array $validated): void
    {
        $changesContext = false;

        foreach (['branch_id', 'warehouse_id', 'cash_drawer_account_id'] as $field) {
            if (array_key_exists($field, $validated) && (int) $validated[$field] !== (int) $terminal->{$field}) {
                $changesContext = true;

                break;
            }
        }

        if (! $changesContext) {
            return;
        }

        $hasActiveShift = PosShift::query()
            ->where('pos_terminal_id', (int) $terminal->id)
            ->whereIn('status', [PosShift::STATUS_OPEN, PosShift::STATUS_CLOSING_REVIEW])
            ->exists();

        if ($hasActiveShift) {
            throw ApiErrorException::translated(422, 'pos.terminal_has_active_shift', 'pos.terminal_has_active_shift');
        }
    }

    /**
     * Cabut seluruh akses tablet: token Sanctum `pos:operate` milik terminal dan sesi PKCE yang
     * belum diklaim. Dipanggil saat unbind perangkat maupun deaktivasi terminal.
     */
    private function revokeTerminalAccess(PosTerminal $terminal): void
    {
        PersonalAccessToken::query()->where('pos_terminal_id', (int) $terminal->id)->delete();

        PosAuthSession::query()
            ->where('pos_terminal_id', (int) $terminal->id)
            ->whereNull('claimed_at')
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function terminalAttributes(array $validated): array
    {
        $attributes = [];

        foreach (['code', 'name'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = trim((string) $validated[$field]);
            }
        }

        foreach (['branch_id', 'warehouse_id', 'cash_drawer_account_id', 'rounding_step'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = (int) $validated[$field];
            }
        }

        foreach (['default_walkin_customer_id', 'payment_gateway_config_id'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field] === null ? null : (int) $validated[$field];
            }
        }

        foreach (['require_payment_proof', 'is_active'] as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = (bool) $validated[$field];
            }
        }

        foreach (['receipt_header', 'receipt_footer'] as $field) {
            if (array_key_exists($field, $validated)) {
                $value = is_string($validated[$field]) ? trim($validated[$field]) : null;
                $attributes[$field] = $value === '' ? null : $value;
            }
        }

        return $attributes;
    }

    private function resolveBranchScope(Request $request, ?int $requestedBranchId): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            $request->user(),
            $requestedBranchId,
            strict: true,
            companyId: $this->activeCompanyId($request),
        );
    }

    /**
     * Record route-bound di cabang di luar cakupan user disembunyikan sebagai 404.
     */
    private function assertBranchAllowed(Request $request, int $branchId): void
    {
        $allowed = app(BranchScopeResolver::class)->allowedBranchIds(
            $request->user(),
            $this->activeCompanyId($request),
        );

        if (! in_array($branchId, $allowed, true)) {
            throw new NotFoundHttpException;
        }
    }

    private function applyBranchFilter(Builder $query, ?int $branchId, ?User $user, int $companyId): void
    {
        if ($branchId !== null) {
            $query->where('branch_id', $branchId);

            return;
        }

        $query->whereIn(
            'branch_id',
            app(BranchScopeResolver::class)->allowedBranchIds($user, $companyId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function terminalPayload(PosTerminal $terminal): array
    {
        $terminal->loadMissing([
            'branch:id,name',
            'warehouse:id,name',
            'cashDrawerAccount:id,code,name',
            'defaultWalkinCustomer:id,name',
            'paymentGatewayConfig:id,display_label',
        ]);

        /** @var Branch|null $branch */
        $branch = $terminal->branch;
        /** @var Warehouse|null $warehouse */
        $warehouse = $terminal->warehouse;
        /** @var Account|null $cashDrawerAccount */
        $cashDrawerAccount = $terminal->cashDrawerAccount;
        /** @var Customer|null $walkinCustomer */
        $walkinCustomer = $terminal->defaultWalkinCustomer;
        /** @var PaymentGatewayConfig|null $gatewayConfig */
        $gatewayConfig = $terminal->paymentGatewayConfig;

        return [
            'id' => (int) $terminal->id,
            'ulid' => $terminal->ulid,
            'company_id' => (int) $terminal->company_id,
            'branch_id' => (int) $terminal->branch_id,
            'branch_name' => $branch?->name,
            'warehouse_id' => (int) $terminal->warehouse_id,
            'warehouse_name' => $warehouse?->name,
            'code' => $terminal->code,
            'name' => $terminal->name,
            'device_bound' => $terminal->device_identity_hash !== null,
            'cash_drawer_account_id' => (int) $terminal->cash_drawer_account_id,
            'cash_drawer_account_label' => $cashDrawerAccount === null
                ? null
                : trim($cashDrawerAccount->code . ' — ' . $cashDrawerAccount->name),
            'default_walkin_customer_id' => $terminal->default_walkin_customer_id !== null
                ? (int) $terminal->default_walkin_customer_id
                : null,
            'default_walkin_customer_name' => $walkinCustomer?->name,
            'payment_gateway_config_id' => $terminal->payment_gateway_config_id !== null
                ? (int) $terminal->payment_gateway_config_id
                : null,
            'payment_gateway_config_label' => $gatewayConfig?->display_label,
            'require_payment_proof' => (bool) $terminal->require_payment_proof,
            'rounding_step' => (int) $terminal->rounding_step,
            'receipt_header' => $terminal->receipt_header,
            'receipt_footer' => $terminal->receipt_footer,
            'is_active' => (bool) $terminal->is_active,
            'created_at' => $terminal->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shiftPayload(PosShift $shift): array
    {
        return (new PosShiftResource($shift, withBackofficeRelations: true))->resolve();
    }

    /**
     * Detail Z-Report: payload shift + rincian BCMath + mutasi kas laci.
     *
     * @return array<string, mixed>
     */
    private function shiftReportPayload(PosShift $shift): array
    {
        $breakdown = $this->closeShift->breakdown($shift);

        $movements = PosCashMovement::query()
            ->where('pos_shift_id', (int) $shift->id)
            ->orderBy('id')
            ->get()
            ->map(fn (PosCashMovement $movement): array => [
                'ulid' => $movement->ulid,
                'movement_type' => $movement->movement_type,
                'amount' => bcadd((string) $movement->amount, '0', 2),
                'counter_account_id' => (int) $movement->counter_account_id,
                'journal_entry_id' => $movement->journal_entry_id !== null
                    ? (int) $movement->journal_entry_id
                    : null,
                'reason' => $movement->reason,
                'created_by' => (int) $movement->created_by,
                'created_at' => $movement->created_at?->toIso8601String(),
            ])
            ->all();

        return [
            ...$this->shiftPayload($shift),
            'report_type' => $shift->status === PosShift::STATUS_CLOSED ? 'z_report' : 'x_report',
            ...$breakdown,
            'movements' => $movements,
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
