<?php

namespace App\Http\Controllers\Pos\V1;

use App\Actions\Pos\ClosePosShiftAction;
use App\Actions\Pos\OpenPosShiftAction;
use App\Actions\Pos\RecordPosCashMovementAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\PosTerminal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Shift kasir, mutasi kas laci, dan X-Report/Z-Report POS native (T6C-POS-PR6, #1255).
 *
 * Konteks perusahaan/cabang/gudang selalu berasal dari {@see EnsurePosTerminalContext} (token
 * terminal), bukan payload klien. Setiap shift/mutasi diverifikasi milik terminal pemanggil;
 * milik perusahaan/terminal lain dijawab uniform 404 (anti-IDOR).
 */
class PosShiftController extends Controller
{
    private const IDEMPOTENCY_PATTERN = '/\A[A-Za-z0-9._:-]{8,100}\z/D';

    public function __construct(
        private readonly OpenPosShiftAction $openShift,
        private readonly RecordPosCashMovementAction $recordMovement,
        private readonly ClosePosShiftAction $closeShift,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $terminal = $this->terminal($request);

        $data = $request->validate([
            'status' => ['nullable', 'string', 'in:open,closing_review,closed'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $shifts = PosShift::query()
            ->where('company_id', (int) $terminal->company_id)
            ->where('pos_terminal_id', (int) $terminal->id)
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'data' => $shifts->getCollection()->map(fn (PosShift $shift): array => $this->shiftPayload($shift))->all(),
            'meta' => [
                'current_page' => $shifts->currentPage(),
                'last_page' => $shifts->lastPage(),
                'per_page' => $shifts->perPage(),
                'total' => $shifts->total(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $terminal = $this->terminal($request);
        $user = $request->user();

        $data = $request->validate([
            'client_idempotency_key' => ['required', 'string', 'bail', 'regex:' . self::IDEMPOTENCY_PATTERN],
            'opening_cash_amount' => ['required', 'string', 'bail', 'regex:' . OpenPosShiftAction::AMOUNT_PATTERN],
            'counter_account_id' => ['nullable', 'integer', 'min:1', 'bail', 'exists:accounts,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $shift = $this->openShift->execute($terminal, $user, $data);

        return response()->json(['data' => $this->shiftPayload($shift)], 201);
    }

    public function show(Request $request, PosShift $posShift): JsonResponse
    {
        $this->assertShiftBelongsToTerminal($posShift, $this->terminal($request));

        return response()->json(['data' => $this->shiftPayload($posShift)]);
    }

    public function update(Request $request, PosShift $posShift): JsonResponse
    {
        $terminal = $this->terminal($request);
        $this->assertShiftBelongsToTerminal($posShift, $terminal);

        $data = $request->validate([
            'client_idempotency_key' => ['required', 'string', 'bail', 'regex:' . self::IDEMPOTENCY_PATTERN],
            'counted_cash_amount' => ['required', 'string', 'bail', 'regex:' . OpenPosShiftAction::AMOUNT_PATTERN],
            'supervisor_email' => ['nullable', 'string', 'bail', 'email', 'max:255'],
            'supervisor_password' => ['nullable', 'string', 'max:255'],
            'closing_transfer_amount' => ['nullable', 'string', 'bail', 'regex:' . OpenPosShiftAction::AMOUNT_PATTERN],
            'closing_transfer_account_id' => ['nullable', 'integer', 'min:1', 'bail', 'required_with:closing_transfer_amount', 'exists:accounts,id'],
            'closing_transfer_client_idempotency_key' => ['nullable', 'string', 'bail', 'regex:' . self::IDEMPOTENCY_PATTERN],
        ]);

        $shift = $this->closeShift->execute($terminal, $posShift, $request->user(), $data);

        return response()->json(['data' => $this->shiftPayload($shift)]);
    }

    /**
     * X-Report (shift masih berjalan) / Z-Report (shift tertutup) dengan rincian BCMath.
     */
    public function summary(Request $request, PosShift $posShift): JsonResponse
    {
        $this->assertShiftBelongsToTerminal($posShift, $this->terminal($request));

        $report = $this->closeShift->breakdown($posShift);

        $movements = PosCashMovement::query()
            ->where('pos_shift_id', (int) $posShift->id)
            ->orderBy('id')
            ->get()
            ->map(fn (PosCashMovement $movement): array => [
                'ulid' => $movement->ulid,
                'movement_type' => $movement->movement_type,
                'amount' => bcadd((string) $movement->amount, '0', 2),
                'counter_account_id' => (int) $movement->counter_account_id,
                'journal_entry_id' => $movement->journal_entry_id !== null ? (int) $movement->journal_entry_id : null,
                'reason' => $movement->reason,
                'created_by' => (int) $movement->created_by,
                'created_at' => $movement->created_at?->toIso8601String(),
            ])
            ->all();

        return response()->json([
            'data' => [
                'shift' => $this->shiftPayload($posShift),
                'report_type' => $posShift->status === PosShift::STATUS_CLOSED ? 'z_report' : 'x_report',
                ...$report,
                'counted_cash_amount' => $posShift->counted_cash_amount !== null
                    ? bcadd((string) $posShift->counted_cash_amount, '0', 2)
                    : null,
                'cash_variance_amount' => bcadd((string) $posShift->cash_variance_amount, '0', 2),
                'movements' => $movements,
                'generated_at' => now()->toIso8601String(),
            ],
        ]);
    }

    public function cashMovements(Request $request): JsonResponse
    {
        $terminal = $this->terminal($request);

        $data = $request->validate([
            'pos_shift_id' => ['nullable', 'string', 'bail', 'size:26'],
            'movement_type' => ['nullable', 'string', 'in:opening_float,cash_in,cash_drop,petty_expense,closing_transfer'],
        ]);

        $shiftIds = PosShift::query()
            ->where('company_id', (int) $terminal->company_id)
            ->where('pos_terminal_id', (int) $terminal->id)
            ->when(isset($data['pos_shift_id']), function ($query) use ($data, $terminal): void {
                $shift = PosShift::query()->where('ulid', $data['pos_shift_id'])->first();

                if ($shift === null
                    || (int) $shift->company_id !== (int) $terminal->company_id
                    || (int) $shift->pos_terminal_id !== (int) $terminal->id) {
                    abort(404);
                }

                $query->whereKey($shift->id);
            })
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $movements = PosCashMovement::query()
            ->whereIn('pos_shift_id', $shiftIds)
            ->when(isset($data['movement_type']), fn ($query) => $query->where('movement_type', $data['movement_type']))
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(fn (PosCashMovement $movement): array => [
                'ulid' => $movement->ulid,
                'pos_shift_id' => (int) $movement->pos_shift_id,
                'movement_type' => $movement->movement_type,
                'amount' => bcadd((string) $movement->amount, '0', 2),
                'counter_account_id' => (int) $movement->counter_account_id,
                'journal_entry_id' => $movement->journal_entry_id !== null ? (int) $movement->journal_entry_id : null,
                'reason' => $movement->reason,
                'created_by' => (int) $movement->created_by,
                'created_at' => $movement->created_at?->toIso8601String(),
            ])
            ->all();

        return response()->json(['data' => $movements]);
    }

    public function storeCashMovement(Request $request): JsonResponse
    {
        $terminal = $this->terminal($request);

        $data = $request->validate([
            'pos_shift_id' => ['required', 'string', 'bail', 'size:26'],
            'movement_type' => ['required', 'string', 'in:cash_in,cash_drop,petty_expense'],
            'amount' => ['required', 'string', 'bail', 'regex:' . OpenPosShiftAction::AMOUNT_PATTERN],
            'counter_account_id' => ['required', 'integer', 'min:1', 'bail', 'exists:accounts,id'],
            'reason' => ['nullable', 'string', 'max:255'],
            'client_idempotency_key' => ['required', 'string', 'bail', 'regex:' . self::IDEMPOTENCY_PATTERN],
        ]);

        $shift = $this->findShiftOrFail($terminal, $data['pos_shift_id']);

        $movement = $this->recordMovement->execute($terminal, $shift, $request->user(), $data);

        return response()->json([
            'data' => [
                'ulid' => $movement->ulid,
                'pos_shift_id' => (int) $movement->pos_shift_id,
                'movement_type' => $movement->movement_type,
                'amount' => bcadd((string) $movement->amount, '0', 2),
                'counter_account_id' => (int) $movement->counter_account_id,
                'journal_entry_id' => $movement->journal_entry_id !== null ? (int) $movement->journal_entry_id : null,
                'reason' => $movement->reason,
                'expected_cash_amount' => bcadd((string) $shift->refresh()->expected_cash_amount, '0', 2),
            ],
        ], 201);
    }

    private function terminal(Request $request): PosTerminal
    {
        $terminal = $request->attributes->get(EnsurePosTerminalContext::ATTRIBUTE);

        if (! $terminal instanceof PosTerminal) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        return $terminal;
    }

    private function findShiftOrFail(PosTerminal $terminal, string $ulid): PosShift
    {
        $shift = PosShift::query()->where('ulid', $ulid)->first();

        $this->assertShiftBelongsToTerminal($shift, $terminal);

        return $shift;
    }

    private function assertShiftBelongsToTerminal(?PosShift $shift, PosTerminal $terminal): void
    {
        if ($shift === null
            || (int) $shift->company_id !== (int) $terminal->company_id
            || (int) $shift->pos_terminal_id !== (int) $terminal->id) {
            abort(404);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function shiftPayload(PosShift $shift): array
    {
        return [
            'id' => (int) $shift->id,
            'ulid' => $shift->ulid,
            'company_id' => (int) $shift->company_id,
            'branch_id' => (int) $shift->branch_id,
            'warehouse_id' => (int) $shift->warehouse_id,
            'pos_terminal_id' => (int) $shift->pos_terminal_id,
            'shift_number' => $shift->shift_number,
            'cashier_user_id' => (int) $shift->cashier_user_id,
            'closed_by_user_id' => $shift->closed_by_user_id !== null ? (int) $shift->closed_by_user_id : null,
            'approved_variance_by_user_id' => $shift->approved_variance_by_user_id !== null
                ? (int) $shift->approved_variance_by_user_id
                : null,
            'status' => $shift->status,
            'opened_at' => $shift->opened_at->toIso8601String(),
            'closed_at' => $shift->closed_at?->toIso8601String(),
            'opening_cash_amount' => bcadd((string) $shift->opening_cash_amount, '0', 2),
            'expected_cash_amount' => bcadd((string) $shift->expected_cash_amount, '0', 2),
            'counted_cash_amount' => $shift->counted_cash_amount !== null
                ? bcadd((string) $shift->counted_cash_amount, '0', 2)
                : null,
            'cash_variance_amount' => bcadd((string) $shift->cash_variance_amount, '0', 2),
            'closing_journal_entry_id' => $shift->closing_journal_entry_id !== null
                ? (int) $shift->closing_journal_entry_id
                : null,
            'notes' => $shift->notes,
        ];
    }
}
