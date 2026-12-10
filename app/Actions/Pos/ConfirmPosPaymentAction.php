<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Customer;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Services\PaymentGateway\PaymentGatewayManager;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

/**
 * Pelunasan / split payment pesanan POS native (T6C-POS-PR7, #1256).
 *
 * Mendukung tunai, QRIS dinamis (instruksi via PaymentGatewayManager), QRIS statis, EDC, dan transfer
 * bank. Kasir boleh memecah pembayaran; pesanan selesai saat total pembayaran settled mencapai
 * grand total. Pemotongan stok dan jurnal GL hanya terjadi sekali pada pelunasan penuh, di dalam
 * transaksi yang sama. Bukti bayar non-tunai manual dapat diunggah langsung atau ditunda
 * (`proof_status = pending_upload`) agar jaringan lambat tidak menahan transaksi kasir.
 */
class ConfirmPosPaymentAction
{
    /** Metode non-tunai manual yang wajib bukti saat terminal mengaktifkan `require_payment_proof`. */
    private const MANUAL_PROOF_METHODS = [
        PosPayment::METHOD_QRIS_STATIC,
        PosPayment::METHOD_CARD_EDC,
        PosPayment::METHOD_BANK_TRANSFER,
    ];

    /** Status PaymentIntent yang dianggap benar-benar settled (sama dengan PostPosOrderJournalAction). */
    private const SETTLED_INTENT_STATUSES = [
        PaymentIntent::STATUS_SUCCEEDED,
        PaymentIntent::STATUS_PARTIALLY_PAID,
        PaymentIntent::STATUS_OVERPAID_SETTLED,
    ];

    public function __construct(
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly StockPostingService $stock,
        private readonly PostPosOrderJournalAction $postJournal,
        private readonly PaymentGatewayManager $gatewayManager,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(PosTerminal $terminal, PosOrder $order, array $data, ?User $actor = null): PosOrder
    {
        return DB::transaction(function () use ($terminal, $order, $data, $actor): PosOrder {
            $locked = PosOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === PosOrder::STATUS_COMPLETED) {
                return $locked->load($this->relations());
            }

            if ($locked->status !== PosOrder::STATUS_OPEN_BILL) {
                throw ApiErrorException::translated(409, 'pos.order_not_open_bill', 'pos.order_not_open_bill');
            }

            /** @var list<array<string, mixed>> $payments */
            $payments = array_values($data['payments'] ?? []);
            $initiateOnly = (bool) ($data['initiate_only'] ?? false);
            $paidAt = isset($data['paid_at']) ? Carbon::parse((string) $data['paid_at']) : now();

            // Open bill bisa dilunasi beda periode: tanggal posting di-resolve ulang dari waktu bayar
            // terakhir (atau transacted_at bila lebih baru) sebelum akun, stok, dan jurnal diposting.
            $effectiveDate = $this->resolvePostingDate->execute(
                $paidAt->gt($locked->transacted_at) ? $paidAt : $locked->transacted_at,
                (int) $terminal->company_id,
            );

            if ($effectiveDate === null) {
                throw ApiErrorException::translated(422, 'pos.no_open_posting_period', 'pos.no_open_posting_period');
            }

            $locked->forceFill(['effective_posting_date' => $effectiveDate])->save();

            if ($initiateOnly) {
                return $this->initiateQris($terminal, $locked, $payments, $actor);
            }

            [$priorCash, $priorNonCash] = $this->settledTotals($locked);
            $paidBefore = (string) $locked->paid_total;
            $batchCash = '0.00';
            $batchNonCash = '0.00';

            foreach ($payments as $index => $payment) {
                $method = (string) $payment['method'];
                $amount = $this->money($payment['amount'] ?? null, "payments.{$index}.amount");

                if (bccomp($amount, '0.00', 2) <= 0) {
                    throw ValidationException::withMessages([
                        "payments.{$index}.amount" => __('pos.payment_amount_must_be_positive'),
                    ]);
                }

                // QRIS dinamis hanya boleh lewat jalur initiate agar selalu punya PaymentIntent
                // gateway; tanpa intent ia tidak boleh masuk persistPayments sebagai pembayaran lunas.
                if ($method === PosPayment::METHOD_QRIS_DYNAMIC) {
                    throw ApiErrorException::translated(422, 'pos.qris_dynamic_initiate_single', 'pos.qris_dynamic_initiate_single');
                }

                if ($method === PosPayment::METHOD_CASH) {
                    $batchCash = bcadd($batchCash, $amount, 2);
                } else {
                    $batchNonCash = bcadd($batchNonCash, $amount, 2);
                }
            }

            // Evaluasi non-tunai lebih dulu agar urutan [cash, card] dan [card, cash] setara:
            // tunai boleh melebihi sisa (kembalian), non-tunai tidak pernah melebihi total nota.
            $remainingBeforeBatch = bcsub((string) $locked->grand_total, $paidBefore, 2);

            if (
                bccomp(bcadd($priorNonCash, $batchNonCash, 2), (string) $locked->grand_total, 2) > 0
                || bccomp($batchNonCash, $remainingBeforeBatch, 2) > 0
            ) {
                throw ApiErrorException::translated(422, 'pos.payment_exceeds_remaining', 'pos.payment_exceeds_remaining');
            }

            $this->persistPayments($terminal, $locked, $payments, $paidAt);

            $paidTotal = bcadd(bcadd($paidBefore, $batchCash, 2), $batchNonCash, 2);

            if (bccomp($paidTotal, (string) $locked->grand_total, 2) < 0) {
                $locked->forceFill(['paid_total' => $paidTotal])->save();

                return $locked->refresh()->load($this->relations());
            }

            $totalCash = bcadd($priorCash, $batchCash, 2);
            $change = bcsub($paidTotal, (string) $locked->grand_total, 2);

            if (bccomp($change, $totalCash, 2) > 0) {
                throw new LogicException('POS change amount exceeds cash received.');
            }

            $this->assertOnlineStock($locked);
            $this->stock->postPosSale($locked);

            $locked->refresh()->load('items');
            $cogsTotal = '0.00';

            foreach ($locked->items as $item) {
                $cogsTotal = bcadd(
                    $cogsTotal,
                    bcmul((string) $item->allocated_quantity, (string) $item->unit_cost_snapshot, 2),
                    2,
                );
            }

            $locked->forceFill([
                'status' => PosOrder::STATUS_COMPLETED,
                'stock_reconciliation_status' => PosOrder::STOCK_ALLOCATED,
                'paid_total' => $paidTotal,
                'change_amount' => $change,
                'cogs_total' => $cogsTotal,
            ])->save();

            $this->addExpectedCash($locked, bcsub($totalCash, $change, 2));
            $this->postJournal->execute($locked->refresh());

            return $locked->refresh()->load($this->relations());
        });
    }

    /**
     * @param  list<array<string, mixed>>  $payments
     */
    private function persistPayments(
        PosTerminal $terminal,
        PosOrder $order,
        array $payments,
        Carbon $paidAt,
    ): void {
        foreach ($payments as $index => $payment) {
            $method = (string) $payment['method'];
            $amount = $this->money($payment['amount'] ?? null, "payments.{$index}.amount");
            $mdr = $this->money($payment['mdr_fee_amount'] ?? '0', "payments.{$index}.mdr_fee_amount");

            if ($method === PosPayment::METHOD_CASH && bccomp($mdr, '0.00', 2) > 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.mdr_fee_amount" => __('pos.cash_mdr_not_allowed'),
                ]);
            }

            if (bccomp($mdr, $amount, 2) > 0) {
                throw ValidationException::withMessages([
                    "payments.{$index}.mdr_fee_amount" => __('pos.mdr_exceeds_amount'),
                ]);
            }

            [$proofStatus, $proofPath] = $this->proofState($terminal, $payment, $index);

            PosPayment::query()->create([
                'company_id' => $terminal->company_id,
                'branch_id' => $terminal->branch_id,
                'pos_order_id' => $order->id,
                'payment_method' => $method,
                'amount' => $amount,
                'mdr_fee_amount' => $mdr,
                'net_amount' => bcsub($amount, $mdr, 2),
                'target_account_id' => $this->resolveTargetAccount($terminal, $method, $order)->id,
                'payment_intent_id' => null,
                'external_reference' => $payment['external_reference'] ?? null,
                'proof_status' => $proofStatus,
                'proof_upload_path' => $proofPath,
                'paid_at' => $paidAt,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payment
     * @return array{0: string, 1: string|null}
     */
    private function proofState(PosTerminal $terminal, array $payment, int $index): array
    {
        $method = (string) $payment['method'];

        if (! $terminal->require_payment_proof || ! in_array($method, self::MANUAL_PROOF_METHODS, true)) {
            return [PosPayment::PROOF_NOT_REQUIRED, null];
        }

        if (isset($payment['upload_id']) && $payment['upload_id'] !== '') {
            $path = app(PromoteChunkedUploadAction::class)->execute((string) $payment['upload_id'], 'pos_payment_proof');

            return [PosPayment::PROOF_UPLOADED, $path];
        }

        if ((bool) ($payment['defer_proof_upload'] ?? false)) {
            return [PosPayment::PROOF_PENDING_UPLOAD, null];
        }

        throw ApiErrorException::translated(422, 'pos.payment_proof_required', 'pos.payment_proof_required');
    }

    /**
     * Instruksi QRIS dinamis belum lunas: simpan PaymentIntent + PosPayment tertaut, kembalikan
     * presentasi QR agar kasir menampilkan instruksi. Pesanan tetap `open_bill` sampai settled.
     *
     * @param  list<array<string, mixed>>  $payments
     */
    private function initiateQris(PosTerminal $terminal, PosOrder $order, array $payments, ?User $actor): PosOrder
    {
        if (count($payments) !== 1 || (string) ($payments[0]['method'] ?? '') !== PosPayment::METHOD_QRIS_DYNAMIC) {
            throw ValidationException::withMessages([
                'payments' => __('pos.qris_dynamic_initiate_single'),
            ]);
        }

        $config = $terminal->payment_gateway_config_id !== null
            ? PaymentGatewayConfig::query()
                ->whereKey($terminal->payment_gateway_config_id)
                ->where('company_id', $terminal->company_id)
                ->first()
            : null;

        if ($config === null || ! $config->is_active) {
            throw ApiErrorException::translated(422, 'pos.payment_gateway_not_configured', 'pos.payment_gateway_not_configured');
        }

        $customerId = $order->customer_id ?? $terminal->default_walkin_customer_id;

        if ($customerId === null) {
            throw ApiErrorException::translated(422, 'pos.customer_required_for_qris', 'pos.customer_required_for_qris');
        }

        $amount = $this->money($payments[0]['amount'] ?? null, 'payments.0.amount');
        $remaining = bcsub((string) $order->grand_total, (string) $order->paid_total, 2);

        if (bccomp($amount, '0.00', 2) <= 0 || bccomp($amount, $remaining, 2) > 0) {
            throw ApiErrorException::translated(422, 'pos.payment_exceeds_remaining', 'pos.payment_exceeds_remaining');
        }

        $intent = PaymentIntent::query()->create([
            'company_id' => $terminal->company_id,
            'branch_id' => $order->branch_id,
            'payment_gateway_config_id' => $config->id,
            'customer_id' => $customerId,
            'pos_order_id' => $order->id,
            'merchant_reference' => 'PI-' . strtoupper((string) Str::ulid()),
            'idempotency_key' => 'pos-' . (string) Str::ulid(),
            'channel_category' => 'qris',
            'channel_code' => (string) ($payments[0]['channel_code'] ?? 'QRIS'),
            'currency' => (string) $order->currency,
            'exchange_rate' => '1.000000',
            'requested_amount' => $amount,
            'status' => PaymentIntent::STATUS_CREATED,
            'expires_at' => now()->addMinutes((int) config('payment-gateways.default_intent_ttl_minutes', 1440)),
            'created_by' => $actor?->id,
        ]);

        try {
            $result = $this->gatewayManager->forConfig($config)->createIntent($config, new CreatePaymentIntentInput(
                merchantReference: (string) $intent->merchant_reference,
                amount: $amount,
                currency: (string) $intent->currency,
                channelCategory: 'qris',
                channelCode: (string) $intent->channel_code,
                expiresAt: $intent->expires_at,
                description: 'POS ' . $order->order_number,
                customerName: (string) (Customer::query()->whereKey($customerId)->value('name') ?? ''),
            ));
        } catch (Throwable $exception) {
            PaymentIntent::query()->whereKey($intent->id)->update(['status' => PaymentIntent::STATUS_FAILED]);

            throw new ApiErrorException(
                502,
                'payment_gateway.provider_request_failed',
                __('payment_gateway_api.provider_request_failed'),
                $exception,
            );
        }

        $intent->forceFill([
            'provider_intent_id' => $result->providerIntentId,
            'presentation_payload' => $result->presentation,
            'status' => PaymentIntent::STATUS_AWAITING_PAYMENT,
            'expires_at' => $result->expiresAt ?? $intent->expires_at,
        ])->save();

        PosPayment::query()->create([
            'company_id' => $terminal->company_id,
            'branch_id' => $terminal->branch_id,
            'pos_order_id' => $order->id,
            'payment_method' => PosPayment::METHOD_QRIS_DYNAMIC,
            'amount' => $amount,
            'mdr_fee_amount' => '0.00',
            'net_amount' => $amount,
            'target_account_id' => $this->resolveTargetAccount($terminal, PosPayment::METHOD_QRIS_DYNAMIC, $order)->id,
            'payment_intent_id' => $intent->id,
            'external_reference' => null,
            'proof_status' => PosPayment::PROOF_NOT_REQUIRED,
            'proof_upload_path' => null,
            'paid_at' => now(),
        ]);

        return $order->refresh()->load($this->relations());
    }

    private function resolveTargetAccount(PosTerminal $terminal, string $method, PosOrder $order): Account
    {
        $entryDate = $order->effective_posting_date->format('Y-m-d');

        if ($method === PosPayment::METHOD_CASH) {
            $resolved = $this->resolveControlAccount->resolveLeafCounterpart($terminal->cashDrawerAccount, $entryDate);
        } elseif ($method === PosPayment::METHOD_QRIS_DYNAMIC) {
            // QRIS dinamis milik gateway terminal: utamakan akun kliring konfigurasi gateway yang
            // aktif (sumber kebenaran settlement), baru fallback ke setting global.
            $config = $terminal->payment_gateway_config_id !== null
                ? PaymentGatewayConfig::query()
                    ->whereKey($terminal->payment_gateway_config_id)
                    ->where('company_id', $terminal->company_id)
                    ->first()
                : null;

            $clearingAccount = $config?->clearingAccount;

            $resolved = $config !== null && $config->is_active && $clearingAccount instanceof Account
                ? $this->resolveControlAccount->resolveLeafCounterpart($clearingAccount, $entryDate)
                : null;

            $resolved ??= $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'payment_gateway_clearing_account_id',
                $entryDate,
                'accounting.gl_setting_not_configured',
            );
        } else {
            $resolved = $this->resolveControlAccount->resolveEntryDateSettingAccount(
                'payment_gateway_clearing_account_id',
                $entryDate,
                'accounting.gl_setting_not_configured',
            );
        }

        if ($resolved === null) {
            throw ApiErrorException::translated(422, 'accounting.gl_setting_not_configured', 'accounting.gl_setting_not_configured', [
                'setting' => 'pos_terminals.cash_drawer_account_id',
            ]);
        }

        return $resolved;
    }

    private function assertOnlineStock(PosOrder $order): void
    {
        $order->loadMissing('items');

        $outflows = [];

        foreach ($order->items as $item) {
            $quantity = bcadd((string) $item->quantity, '0', 2);

            if (bccomp($quantity, '0.00', 2) > 0) {
                $outflows[] = [(int) $item->product_id, (int) $order->warehouse_id, $quantity];
            }
        }

        try {
            $this->stock->assertNoNegativeStock($outflows);
        } catch (ValidationException $exception) {
            throw ApiErrorException::translated(422, 'pos.insufficient_online_stock', 'pos.insufficient_online_stock');
        }
    }

    /**
     * Total pembayaran settled sebelumnya: manual (`payment_intent_id` null) atau intent gateway
     * yang sudah settled. QRIS dinamis yang masih menunggu provider tidak dihitung.
     *
     * @return array{0: string, 1: string} [tunai, non-tunai]
     */
    private function settledTotals(PosOrder $order): array
    {
        $order->loadMissing('payments.paymentIntent');
        $cash = '0.00';
        $nonCash = '0.00';

        foreach ($order->payments as $payment) {
            if (
                $payment->payment_intent_id !== null
                && ! in_array($payment->paymentIntent?->status, self::SETTLED_INTENT_STATUSES, true)
            ) {
                continue;
            }

            if ($payment->payment_method === PosPayment::METHOD_CASH) {
                $cash = bcadd($cash, (string) $payment->amount, 2);
            } else {
                $nonCash = bcadd($nonCash, (string) $payment->amount, 2);
            }
        }

        return [$cash, $nonCash];
    }

    private function addExpectedCash(PosOrder $order, string $cashNet): void
    {
        $shift = PosShift::query()->whereKey($order->pos_shift_id)->lockForUpdate()->first();

        if ($shift === null) {
            return;
        }

        $shift->forceFill([
            'expected_cash_amount' => bcadd((string) $shift->expected_cash_amount, $cashNet, 2),
        ])->save();
    }

    private function money(mixed $value, string $attribute): string
    {
        if (is_int($value)) {
            return bcadd((string) $value, '0', 2);
        }

        if (is_string($value) && preg_match('/\A\d{1,13}(\.\d{1,4})?\z/', trim($value)) === 1) {
            return BcMath::round(trim($value), 2);
        }

        throw ValidationException::withMessages([
            $attribute => __('pos.invalid_decimal_amount', ['attribute' => $attribute]),
        ]);
    }

    /**
     * @return list<string>
     */
    private function relations(): array
    {
        return ['items.product', 'payments.paymentIntent', 'paymentIntents', 'posShift', 'customer'];
    }
}
