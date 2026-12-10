<?php

namespace App\Http\Controllers\Pos\V1;

use App\Actions\Pos\RefundPosOrderAction;
use App\Actions\Pos\VoidPosOrderAction;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Pos\V1\Concerns\ResolvesPosResources;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Http\Requests\Pos\V1\CancelPosOrderRequest;
use App\Http\Requests\Pos\V1\RefundPosOrderRequest;
use App\Http\Resources\Pos\V1\PosOrderResource;
use App\Models\PosOrder;
use App\Models\PosRefund;
use App\Models\PosTerminal;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Pembatalan, void, dan refund pesanan POS native (T6C-POS-PR9, #1260).
 *
 * Void pesanan `completed` dan seluruh refund wajib otorisasi supervisor berbeda user yang memegang
 * izin `pos.order.approve_void_refund`. Kredensial diverifikasi dengan `Hash::check` dan pembatas
 * 5 percobaan/60 detik; self-approval ditolak `403` dan dicatat ke `SecurityLog`. Seluruh query
 * pesanan dibatasi perusahaan + cabang terminal (ULID lintas tenant menjadi 404 uniform).
 */
class PosRefundVoidController extends Controller
{
    use ResolvesPosResources;

    private const SECURITY_EVENT_SELF_APPROVAL = 'pos_void_refund_self_approval_forbidden';

    private const SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED = 'pos_void_refund_supervisor_unauthorized';

    private const SUPERVISOR_PERMISSION = 'pos.order.approve_void_refund';

    public function cancelReasons(): JsonResponse
    {
        return response()->json([
            'data' => $this->reasons('pos_cancel_reasons', [
                ['code' => 'customer_request', 'label' => __('pos.cancel_reason_customer_request')],
                ['code' => 'wrong_order', 'label' => __('pos.cancel_reason_wrong_order')],
                ['code' => 'payment_failed', 'label' => __('pos.cancel_reason_payment_failed')],
                ['code' => 'other', 'label' => __('pos.cancel_reason_other')],
            ]),
        ]);
    }

    public function refundReasons(): JsonResponse
    {
        return response()->json([
            'data' => $this->reasons('pos_refund_reasons', [
                ['code' => 'damaged_product', 'label' => __('pos.refund_reason_damaged_product')],
                ['code' => 'wrong_product', 'label' => __('pos.refund_reason_wrong_product')],
                ['code' => 'customer_dissatisfied', 'label' => __('pos.refund_reason_customer_dissatisfied')],
                ['code' => 'other', 'label' => __('pos.refund_reason_other')],
            ]),
        ]);
    }

    public function cancel(CancelPosOrderRequest $request, string $posOrder, VoidPosOrderAction $action): JsonResponse
    {
        $terminal = $this->posTerminal($request);
        $order = $this->posOrder($request, $posOrder);
        $supervisor = $order->status === PosOrder::STATUS_COMPLETED
            ? $this->verifiedSupervisor($request, $terminal, $request->validated(), $order)
            : null;

        $voided = $action->execute($terminal, $order, $request->validated(), $this->actor($request), $supervisor);

        return (new PosOrderResource($voided->load(['items.product', 'payments.paymentIntent', 'posShift'])))
            ->response()
            ->setStatusCode(200);
    }

    public function index(Request $request, string $posOrder): JsonResponse
    {
        $order = $this->posOrder($request, $posOrder);

        $refunds = PosRefund::query()
            ->where('pos_order_id', $order->id)
            ->with('items')
            ->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => $refunds->map(fn (PosRefund $refund): array => $this->refundPayload($refund))->all(),
        ]);
    }

    public function store(RefundPosOrderRequest $request, string $posOrder, RefundPosOrderAction $action): JsonResponse
    {
        $terminal = $this->posTerminal($request);
        $order = $this->posOrder($request, $posOrder);
        $supervisor = $this->verifiedSupervisor($request, $terminal, $request->validated(), $order);

        $refund = $action->execute($terminal, $order, $request->validated(), $this->actor($request), $supervisor);

        return response()->json(
            ['data' => $this->refundPayload($refund)],
            $refund->wasRecentlyCreated ? 201 : 200,
        );
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw ApiErrorException::translated(403, 'pos.terminal_access_denied', 'pos.terminal_access_denied');
        }

        return $actor;
    }

    /**
     * Verifikasi kredensial + izin supervisor (SoD). Self-approval dicek sebelum izin agar kasir
     * yang mencoba menyetujui transaksinya sendiri selalu mendapat kode self-approval yang tegas.
     * Penyetuju juga tidak boleh kasir pemilik pesanan (celah pergantian shift tablet bersama).
     *
     * @param  array<string, mixed>  $data
     */
    private function verifiedSupervisor(Request $request, PosTerminal $terminal, array $data, PosOrder $order): User
    {
        $orderId = (int) $order->id;
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw ApiErrorException::translated(
                403,
                'pos.void_refund_supervisor_unauthorized',
                'pos.void_refund_supervisor_unauthorized',
            );
        }

        $email = Str::lower(trim((string) ($data['supervisor_email'] ?? '')));
        $password = (string) ($data['supervisor_password'] ?? '');
        $throttleKey = 'pos-void-refund:' . $actor->id . '|' . $email . '|' . $request->ip();

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            throw ApiErrorException::translated(
                403,
                'pos.void_refund_supervisor_unauthorized',
                'pos.void_refund_supervisor_unauthorized',
            );
        }

        $supervisor = $email !== ''
            ? User::query()->whereRaw('LOWER(email) = ?', [$email])->first()
            : null;

        // Akun OAuth-only dapat ber-`password = null`: jangan pernah memanggil Hash::check untuknya.
        if (
            ! $supervisor instanceof User
            || ! is_string($supervisor->password)
            || $supervisor->password === ''
            || ! Hash::check($password, $supervisor->password)
        ) {
            RateLimiter::hit($throttleKey, 60);
            $this->recordSecurityEvent(
                self::SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED,
                $supervisor instanceof User ? (int) $supervisor->id : null,
                $email,
                $terminal,
                $orderId,
                $request,
            );

            throw ApiErrorException::translated(
                403,
                'pos.void_refund_supervisor_unauthorized',
                'pos.void_refund_supervisor_unauthorized',
            );
        }

        if ((int) $supervisor->id === (int) $actor->id || (int) $supervisor->id === (int) $order->cashier_user_id) {
            $this->recordSecurityEvent(
                self::SECURITY_EVENT_SELF_APPROVAL,
                (int) $supervisor->id,
                $email,
                $terminal,
                $orderId,
                $request,
            );

            throw ApiErrorException::translated(
                403,
                'pos.void_refund_self_approval_forbidden',
                'pos.void_refund_self_approval_forbidden',
            );
        }

        if (! EnsurePosTerminalContext::userHasTerminalPermission($supervisor, $terminal, self::SUPERVISOR_PERMISSION)) {
            $this->recordSecurityEvent(
                self::SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED,
                (int) $supervisor->id,
                $email,
                $terminal,
                $orderId,
                $request,
            );

            throw ApiErrorException::translated(
                403,
                'pos.void_refund_supervisor_unauthorized',
                'pos.void_refund_supervisor_unauthorized',
            );
        }

        RateLimiter::clear($throttleKey);

        return $supervisor;
    }

    private function recordSecurityEvent(
        string $event,
        ?int $userId,
        string $attemptedEmail,
        PosTerminal $terminal,
        int $orderId,
        Request $request,
    ): void {
        app(RecordSecurityLogAction::class)->execute(
            $event,
            userId: $userId,
            attemptedEmail: $attemptedEmail,
            metadata: [
                'channel' => 'pos',
                'pos_terminal_id' => (int) $terminal->id,
                'pos_order_id' => $orderId,
                'permission' => self::SUPERVISOR_PERMISSION,
            ],
            request: $request,
        );
    }

    /**
     * Master alasan data-driven per perusahaan lewat `Setting`; fallback default terlokalisasi.
     *
     * @param  list<array{code: string, label: string}>  $defaults
     * @return list<array{code: string, label: string}>
     */
    private function reasons(string $settingKey, array $defaults): array
    {
        $raw = Setting::get($settingKey);
        $decoded = is_array($raw)
            ? $raw
            : (is_string($raw) && $raw !== '' ? json_decode($raw, true) : null);

        if (! is_array($decoded) || $decoded === []) {
            return $defaults;
        }

        $reasons = [];

        foreach ($decoded as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $reasons[] = ['code' => $entry, 'label' => Str::headline($entry)];

                continue;
            }

            if (is_array($entry) && isset($entry['code']) && is_string($entry['code']) && trim($entry['code']) !== '') {
                $code = trim($entry['code']);
                $label = isset($entry['label']) && is_string($entry['label']) && trim($entry['label']) !== ''
                    ? trim($entry['label'])
                    : Str::headline($code);
                $reasons[] = ['code' => $code, 'label' => $label];
            }
        }

        return $reasons !== [] ? $reasons : $defaults;
    }

    /**
     * @return array<string, mixed>
     */
    private function refundPayload(PosRefund $refund): array
    {
        return [
            'id' => $refund->id,
            'ulid' => $refund->ulid,
            'refund_number' => $refund->refund_number,
            'client_idempotency_key' => $refund->client_idempotency_key,
            'pos_order_id' => $refund->pos_order_id,
            'pos_shift_id' => $refund->pos_shift_id,
            'warehouse_id' => $refund->warehouse_id,
            'refund_mode' => $refund->refund_mode,
            'refunded_at' => $refund->refunded_at->toIso8601String(),
            'effective_posting_date' => $refund->effective_posting_date->format('Y-m-d'),
            'tax_period_year' => $refund->tax_period_year,
            'tax_period_month' => $refund->tax_period_month,
            'dpp_amount' => (string) $refund->dpp_amount,
            'tax_amount' => (string) $refund->tax_amount,
            'grand_total' => (string) $refund->grand_total,
            'journal_entry_id' => $refund->journal_entry_id,
            'created_by' => $refund->created_by,
            'approved_by_user_id' => $refund->approved_by_user_id,
            'reason' => $refund->reason,
            'notes' => $refund->notes,
            'items' => $refund->items->map(fn ($item): array => [
                'id' => $item->id,
                'pos_order_item_id' => $item->pos_order_item_id,
                'product_id' => $item->product_id,
                'quantity' => (string) $item->quantity,
                'dpp_amount' => (string) $item->dpp_amount,
                'tax_amount' => (string) $item->tax_amount,
                'line_total' => (string) $item->line_total,
                'returned_lot_allocations' => $item->returned_lot_allocations,
            ])->all(),
        ];
    }
}
