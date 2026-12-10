<?php

namespace App\Actions\Pos;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Pos\Concerns\CalculatesPosOrderLines;
use App\Actions\Pos\Concerns\WritesPosOrderItems;
use App\Exceptions\ApiErrorException;
use App\Models\PosOrder;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pembuatan pesanan POS native / checkout online / open bill (T6C-POS-PR7, #1256).
 *
 * Idempoten penuh atas `(company_id, client_idempotency_key)`: pengiriman ulang mengembalikan pesanan
 * eksisting beserta relasinya tanpa membuat stok, pembayaran, atau jurnal kedua. Wajib ada shift kasir
 * `open` pada terminal. Mode `open_bill` tidak memotong stok dan tidak menjurnal apa pun; mode
 * `checkout` mendelegasikan pelunasan, pemotongan stok, dan jurnal ke ConfirmPosPaymentAction di dalam
 * transaksi yang sama.
 */
class CreatePosOrderAction
{
    use CalculatesPosOrderLines, WritesPosOrderItems;

    public function __construct(
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly ConfirmPosPaymentAction $confirmPayment,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosTerminal $terminal, array $data, ?User $cashier = null): PosOrder
    {
        return DB::transaction(function () use ($terminal, $data, $cashier): PosOrder {
            $existing = PosOrder::query()
                ->where('company_id', $terminal->company_id)
                ->where('client_idempotency_key', (string) $data['client_idempotency_key'])
                ->first();

            if ($existing !== null) {
                return $existing->load($this->posOrderRelations());
            }

            $shift = PosShift::query()
                ->where('pos_terminal_id', $terminal->id)
                ->where('status', PosShift::STATUS_OPEN)
                ->lockForUpdate()
                ->first();

            if ($shift === null) {
                throw ApiErrorException::translated(409, 'pos.shift_not_open', 'pos.shift_not_open');
            }

            $mode = (string) ($data['mode'] ?? 'checkout');
            $payments = array_values($data['payments'] ?? []);

            if ($mode === 'open_bill' && $payments !== []) {
                throw ValidationException::withMessages([
                    'payments' => __('pos.payments_not_allowed_for_open_bill'),
                ]);
            }

            if ($mode !== 'open_bill' && $payments === []) {
                throw ValidationException::withMessages([
                    'payments' => __('pos.payments_required_for_checkout'),
                ]);
            }

            $transactedAt = isset($data['transacted_at'])
                ? Carbon::createFromFormat('Y-m-d H:i:s', (string) $data['transacted_at'])
                : now();

            $postingDate = $this->resolvePostingDate->execute($transactedAt, (int) $terminal->company_id);

            if ($postingDate === null) {
                throw ApiErrorException::translated(422, 'pos.no_open_posting_period', 'pos.no_open_posting_period');
            }

            $totals = $this->calculatePosOrderLines(
                array_values($data['items']),
                $data['discount_amount'] ?? '0',
                $transactedAt,
                (int) $terminal->company_id,
                (int) $terminal->rounding_step,
            );

            $cashierId = $cashier instanceof User ? $cashier->id : $shift->cashier_user_id;

            try {
                $order = PosOrder::query()->create([
                    'company_id' => $terminal->company_id,
                    'branch_id' => $terminal->branch_id,
                    'warehouse_id' => $terminal->warehouse_id,
                    'pos_terminal_id' => $terminal->id,
                    'pos_shift_id' => $shift->id,
                    'order_number' => $this->numbers->execute(
                        'pos_order',
                        'POS',
                        (int) $terminal->branch_id,
                        $transactedAt,
                        (int) $terminal->company_id,
                    ),
                    'client_ref_id' => $data['client_ref_id'] ?? null,
                    'client_idempotency_key' => (string) $data['client_idempotency_key'],
                    'cashier_user_id' => $cashierId,
                    'customer_id' => $this->resolvePosCustomerId($terminal, $data['customer_id'] ?? null),
                    'tax_treatment' => (string) ($data['tax_treatment'] ?? PosOrder::TAX_TREATMENT_DIGUNGGUNG),
                    'counterparty_name' => $data['counterparty_name'] ?? null,
                    'counterparty_npwp_16' => $data['counterparty_npwp_16'] ?? null,
                    'counterparty_nik' => $data['counterparty_nik'] ?? null,
                    'counterparty_nitku_22' => $data['counterparty_nitku_22'] ?? null,
                    'counterparty_address' => $data['counterparty_address'] ?? null,
                    'transacted_at' => $transactedAt,
                    'effective_posting_date' => $postingDate,
                    'tax_period_year' => (int) $transactedAt->year,
                    'tax_period_month' => (int) $transactedAt->month,
                    'status' => PosOrder::STATUS_OPEN_BILL,
                    'subtotal' => $totals['subtotal'],
                    'discount_amount' => $totals['discount_amount'],
                    'dpp_amount' => $totals['dpp_amount'],
                    'tax_amount' => $totals['tax_amount'],
                    'rounding_amount' => $totals['rounding_amount'],
                    'grand_total' => $totals['grand_total'],
                    'notes' => $data['notes'] ?? null,
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                // Balapan dua retry dengan kunci idempoten sama: pembaca pemenang memakai locking
                // read agar melihat baris yang baru di-commit transaksi lain.
                $winner = PosOrder::query()
                    ->where('company_id', $terminal->company_id)
                    ->where('client_idempotency_key', (string) $data['client_idempotency_key'])
                    ->lockForUpdate()
                    ->first();

                if ($winner !== null) {
                    return $winner->load($this->posOrderRelations());
                }

                throw $exception;
            }

            $this->replacePosOrderItems($order, $totals['lines']);

            if ($mode !== 'open_bill') {
                $this->confirmPayment->execute($terminal, $order, [
                    'payments' => $payments,
                    'initiate_only' => (bool) ($data['initiate_only'] ?? false),
                ], $cashier);
            }

            return $order->refresh()->load($this->posOrderRelations());
        });
    }
}
