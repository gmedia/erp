<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Pos\Concerns\PosPostingSupport;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Http\Middleware\EnsurePosTerminalContext;
use App\Models\Account;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Penutupan shift kasir POS native / Z-Report (T6C-POS-PR6, #1255).
 *
 * `expected_cash = opening + net_cash_sales - cash_refunds + cash_in - (cash_drop + petty_expense)`
 * dihitung deterministik dengan BCMath dari mutasi kas dan (bila tabelnya sudah ada) penjualan
 * tunai bersih serta refund tunai shift. Selisih kas di atas ambang Setting menahan shift di
 * `closing_review` sampai supervisor berbeda user berizin `pos.shift.approve_variance` menyetujui
 * (SoD). Otorisasi supervisor memakai pemeriksaan ketat {@see EnsurePosTerminalContext::userHasTerminalPermission()}
 * — tanpa fallback perusahaan default — dan kegagalan SoD/kredensial dicatat ke SecurityLog di luar
 * transaksi yang digulung agar jejak audit tetap tersimpan.
 */
class ClosePosShiftAction
{
    use PosPostingSupport;

    private const SECURITY_EVENT_SELF_APPROVAL = 'pos_variance_self_approval_forbidden';

    private const SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED = 'pos_variance_supervisor_unauthorized';

    /**
     * Status pesanan POS yang pembayarannya dihitung sebagai penjualan tunai shift. Pesanan yang
     * sudah direfund tetap dihitung bruto agar refund tunai di `pos_refunds` tidak memotong kas
     * dua kali.
     */
    private const STATUSES_FOR_SALES = ['completed', 'late_period_review', 'refunded', 'partially_refunded'];

    private const SUPERVISOR_MAX_ATTEMPTS = 5;

    private const SUPERVISOR_DECAY_SECONDS = 60;

    public function __construct(
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly RecordSecurityLogAction $securityLog,
    ) {}

    /**
     * @param  array{counted_cash_amount: string, client_idempotency_key: string, supervisor_email?: string|null, supervisor_password?: string|null, closing_transfer_amount?: string|null, closing_transfer_account_id?: int|null, closing_transfer_client_idempotency_key?: string|null}  $data
     */
    public function execute(PosTerminal $terminal, PosShift $shift, User $actor, array $data): PosShift
    {
        $countedCashAmount = $this->normalizeAmount($data['counted_cash_amount']);
        $closingKey = (string) $data['client_idempotency_key'];
        $companyId = (int) $terminal->company_id;
        $threshold = $this->varianceThreshold();

        /** @var array{event: string, attempted_email: string, metadata: array<string, mixed>}|null $securityEvent */
        $securityEvent = null;

        try {
            return TransactionRetrier::run(function () use ($terminal, $shift, $actor, $data, $countedCashAmount, $closingKey, $companyId, $threshold, &$securityEvent): PosShift {
                $locked = PosShift::query()->whereKey($shift->id)->lockForUpdate()->first();

                if ($locked === null
                    || (int) $locked->company_id !== $companyId
                    || (int) $locked->pos_terminal_id !== (int) $terminal->id) {
                    abort(404);
                }

                // Idempotensi diperiksa lebih dulu pada baris terkunci: replay request tutup yang
                // sama tidak boleh menghitung ulang varians dari data yang sudah berubah.
                if ($locked->status === PosShift::STATUS_CLOSED) {
                    if ($locked->closing_client_idempotency_key !== null
                        && hash_equals((string) $locked->closing_client_idempotency_key, $closingKey)) {
                        return $locked;
                    }

                    throw ApiErrorException::translated(409, 'pos.shift_already_closed', 'pos.shift_already_closed');
                }

                $this->assertClosingKeyAvailable($companyId, $closingKey, (int) $locked->id);

                // Varians otoritatif dihitung setelah baris shift dikunci agar tidak ada split-brain
                // antara nilai preview pra-lock dan nilai yang diposting.
                $breakdown = $this->breakdown($locked);
                $expectedCashAmount = $breakdown['expected_cash_amount'];
                $variance = bcsub($countedCashAmount, $expectedCashAmount, 2);
                $absVariance = ltrim($variance, '-');
                $requiresSupervisor = bccomp($absVariance, $threshold, 2) > 0;
                $supervisor = null;
                $approvedVarianceByUserId = null;

                if ($requiresSupervisor) {
                    $supervisor = $this->resolveVarianceSupervisor($actor, $terminal, $locked, $data, $securityEvent);

                    if ($supervisor === null) {
                        // Tablet bersama: simpan aktor yang menghitung kas agar approver berikutnya
                        // tidak bisa menjadi orang yang sama (SoD pada approveVariance).
                        $locked->forceFill([
                            'status' => PosShift::STATUS_CLOSING_REVIEW,
                            'closed_by_user_id' => (int) $actor->id,
                            'expected_cash_amount' => $expectedCashAmount,
                            'counted_cash_amount' => $countedCashAmount,
                            'cash_variance_amount' => $variance,
                        ])->save();

                        return $locked->fresh();
                    }

                    $approvedVarianceByUserId = (int) $supervisor->id;
                }

                $effectivePostingDate = $this->effectivePostingDate($companyId);
                $drawer = $this->resolvePostingAccount(
                    Account::query()->find((int) $terminal->cash_drawer_account_id),
                    $effectivePostingDate,
                );

                $closingJournalEntryId = $this->postVarianceJournal($locked, $variance, $absVariance, $drawer, $effectivePostingDate, $companyId);
                $transferJournalEntryId = $this->postClosingTransfer($locked, $actor, $data, $drawer, $effectivePostingDate, $companyId, $closingKey);

                $locked->forceFill([
                    'status' => PosShift::STATUS_CLOSED,
                    'closed_at' => now(),
                    'closed_by_user_id' => (int) $actor->id,
                    'approved_variance_by_user_id' => $approvedVarianceByUserId,
                    'expected_cash_amount' => $expectedCashAmount,
                    'counted_cash_amount' => $countedCashAmount,
                    'cash_variance_amount' => $variance,
                    'closing_journal_entry_id' => $closingJournalEntryId ?? $transferJournalEntryId,
                    'closing_client_idempotency_key' => $closingKey,
                ])->save();

                return $locked->fresh();
            });
        } catch (Throwable $exception) {
            // SecurityLog ditulis setelah transaksi digulung: audit percobaan SoD/kredensial gagal
            // tidak boleh ikut ter-rollback bersama perubahan shift.
            if ($securityEvent !== null) {
                $this->securityLog->execute(
                    $securityEvent['event'],
                    (int) $actor->id,
                    $securityEvent['attempted_email'],
                    $securityEvent['metadata'],
                );
            }

            throw $exception;
        }
    }

    /**
     * Persetujuan supervisor Back-Office atas shift yang tertahan di `closing_review`
     * (T6C-POS-PR12, #1268).
     *
     * Nominal varians otoritatif dibaca dari baris shift yang sudah dihitung saat penutupan
     * (bukan dihitung ulang dari data yang mungkin berubah), lalu jurnal selisih kas
     * `52220`/`41850` diposting atomik bersama status `closed`. Aturan SoD keras:
     * approver tidak boleh kasir shift itu sendiri (`403 pos.variance_self_approval_forbidden`).
     * Penutupan berulang pada shift yang sudah `closed` bersifat idempoten.
     */
    public function approveVariance(PosTerminal $terminal, PosShift $shift, User $approver): PosShift
    {
        $companyId = (int) $terminal->company_id;

        /** @var array{event: string, attempted_email: string, metadata: array<string, mixed>}|null $securityEvent */
        $securityEvent = null;

        try {
            return TransactionRetrier::run(function () use ($terminal, $shift, $approver, $companyId, &$securityEvent): PosShift {
                $locked = PosShift::query()->whereKey($shift->id)->lockForUpdate()->first();

                if ($locked === null
                    || (int) $locked->company_id !== $companyId
                    || (int) $locked->pos_terminal_id !== (int) $terminal->id) {
                    abort(404);
                }

                // Idempoten: replay pada shift yang sudah `closed` tidak mengubah state apa pun,
                // termasuk tidak memicu pemeriksaan SoD atas aksi yang sudah selesai.
                if ($locked->status === PosShift::STATUS_CLOSED) {
                    return $locked;
                }

                $closedByUserId = $locked->closed_by_user_id !== null ? (int) $locked->closed_by_user_id : null;

                // SoD tablet bersama: approver tidak boleh kasir shift maupun orang yang menutup
                // hitungan kas (closed_by_user_id) — termasuk saat approver adalah user yang sama.
                if ((int) $locked->cashier_user_id === (int) $approver->id
                    || ($closedByUserId !== null && $closedByUserId === (int) $approver->id)) {
                    $securityEvent = [
                        'event' => self::SECURITY_EVENT_SELF_APPROVAL,
                        'attempted_email' => (string) $approver->email,
                        'metadata' => [
                            'pos_shift_id' => (int) $locked->id,
                            'pos_terminal_id' => (int) $terminal->id,
                            'cashier_user_id' => (int) $locked->cashier_user_id,
                            'closed_by_user_id' => $closedByUserId,
                            'attempted_supervisor_user_id' => (int) $approver->id,
                            'actor_user_id' => (int) $approver->id,
                            'source' => 'back_office',
                        ],
                    ];

                    throw ApiErrorException::translated(403, 'pos.variance_self_approval_forbidden', 'pos.variance_self_approval_forbidden');
                }

                if ($locked->status !== PosShift::STATUS_CLOSING_REVIEW) {
                    throw ApiErrorException::translated(409, 'pos.shift_not_closing_review', 'pos.shift_not_closing_review');
                }

                // Fail-closed terhadap pegawai nonaktif/terminasi atau di luar perusahaan/cabang terminal.
                if (! EnsurePosTerminalContext::userHasTerminalPermission($approver, $terminal, 'pos.shift.approve_variance')) {
                    $securityEvent = [
                        'event' => self::SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED,
                        'attempted_email' => (string) $approver->email,
                        'metadata' => [
                            'pos_shift_id' => (int) $locked->id,
                            'pos_terminal_id' => (int) $terminal->id,
                            'attempted_supervisor_user_id' => (int) $approver->id,
                            'actor_user_id' => (int) $approver->id,
                            'reason' => 'employment_or_permission_denied',
                            'source' => 'back_office',
                        ],
                    ];

                    throw ApiErrorException::translated(403, 'pos.variance_supervisor_unauthorized', 'pos.variance_supervisor_unauthorized');
                }

                $variance = bcadd((string) $locked->cash_variance_amount, '0', 2);
                $absVariance = ltrim($variance, '-');
                $effectivePostingDate = $this->effectivePostingDate($companyId);
                $drawer = $this->resolvePostingAccount(
                    Account::query()->find((int) $terminal->cash_drawer_account_id),
                    $effectivePostingDate,
                );
                $closingJournalEntryId = $this->postVarianceJournal(
                    $locked,
                    $variance,
                    $absVariance,
                    $drawer,
                    $effectivePostingDate,
                    $companyId,
                );

                $locked->forceFill([
                    'status' => PosShift::STATUS_CLOSED,
                    'closed_at' => now(),
                    'closed_by_user_id' => $closedByUserId ?? (int) $approver->id,
                    'approved_variance_by_user_id' => (int) $approver->id,
                    'closing_journal_entry_id' => $closingJournalEntryId,
                ])->save();

                return $locked->fresh();
            });
        } catch (Throwable $exception) {
            if ($securityEvent !== null) {
                $this->securityLog->execute(
                    $securityEvent['event'],
                    (int) $approver->id,
                    $securityEvent['attempted_email'],
                    $securityEvent['metadata'],
                );
            }

            throw $exception;
        }
    }

    /**
     * Rincian X-Report/Z-Report dalam string desimal BCMath (tanpa float).
     *
     * @return array{opening_cash_amount: string, cash_sales_amount: string, cash_refunds_amount: string, cash_in_amount: string, cash_drop_amount: string, petty_expense_amount: string, expected_cash_amount: string}
     */
    public function breakdown(PosShift $shift): array
    {
        $opening = bcadd((string) $shift->opening_cash_amount, '0', 2);
        $cashIn = $this->movementTotal((int) $shift->id, PosCashMovement::TYPE_CASH_IN);
        $cashDrop = $this->movementTotal((int) $shift->id, PosCashMovement::TYPE_CASH_DROP);
        $pettyExpense = $this->movementTotal((int) $shift->id, PosCashMovement::TYPE_PETTY_EXPENSE);
        $cashSales = $this->cashSalesAmount((int) $shift->id);
        $cashRefunds = $this->cashRefundsAmount((int) $shift->id);

        $expected = bcadd($opening, $cashSales, 2);
        $expected = bcsub($expected, $cashRefunds, 2);
        $expected = bcadd($expected, $cashIn, 2);
        $expected = bcsub($expected, bcadd($cashDrop, $pettyExpense, 2), 2);

        return [
            'opening_cash_amount' => $opening,
            'cash_sales_amount' => $cashSales,
            'cash_refunds_amount' => $cashRefunds,
            'cash_in_amount' => $cashIn,
            'cash_drop_amount' => $cashDrop,
            'petty_expense_amount' => $pettyExpense,
            'expected_cash_amount' => $expected,
        ];
    }

    /**
     * Penjualan tunai bersih shift (bruto tunai - kembalian tunai). Aman sebelum PR2/PR3 merge:
     * tabel yang belum ada dianggap nol.
     */
    private function cashSalesAmount(int $shiftId): string
    {
        if (! Schema::hasTable('pos_payments') || ! Schema::hasTable('pos_orders')) {
            return '0.00';
        }

        $cashPaid = DB::table('pos_payments as payments')
            ->join('pos_orders as orders', 'orders.id', '=', 'payments.pos_order_id')
            ->where('orders.pos_shift_id', $shiftId)
            ->whereIn('orders.status', self::STATUSES_FOR_SALES)
            ->where('payments.payment_method', 'cash')
            ->selectRaw('COALESCE(SUM(payments.amount), 0) as total')
            ->value('total');

        // Kembalian hanya dikurangkan untuk pesanan yang memang memiliki pembayaran tunai;
        // tanpa batasan ini pesanan non-tunai (atau refunded) bisa terpotong dua kali.
        $change = DB::table('pos_orders as orders')
            ->where('orders.pos_shift_id', $shiftId)
            ->whereIn('orders.status', self::STATUSES_FOR_SALES)
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('pos_payments as cash_payments')
                    ->whereColumn('cash_payments.pos_order_id', 'orders.id')
                    ->where('cash_payments.payment_method', 'cash');
            })
            ->selectRaw('COALESCE(SUM(orders.change_amount), 0) as total')
            ->value('total');

        $net = bcsub(is_scalar($cashPaid) ? (string) $cashPaid : '0', is_scalar($change) ? (string) $change : '0', 2);

        return bccomp($net, '0.00', 2) < 0 ? '0.00' : $net;
    }

    private function cashRefundsAmount(int $shiftId): string
    {
        if (! Schema::hasTable('pos_refunds')) {
            return '0.00';
        }

        $total = DB::table('pos_refunds')
            ->where('pos_shift_id', $shiftId)
            ->where('refund_mode', 'cash')
            ->selectRaw('COALESCE(SUM(grand_total), 0) as total')
            ->value('total');

        return is_scalar($total) ? bcadd((string) $total, '0', 2) : '0.00';
    }

    /**
     * Otorisasi supervisor kedua untuk varians di atas ambang (SoD).
     *
     * Tanpa `supervisor_email` + `supervisor_password` lengkap, hasilnya selalu `null` sehingga
     * shift berhenti di `closing_review` — aktor tidak pernah menyetujui hitungannya sendiri.
     * Kegagalan SoD/kredensial dicatat lewat `$securityEvent` dan baru ditulis ke SecurityLog
     * setelah transaksi digulung.
     *
     * @param  array<string, mixed>  $data
     * @param  array{event: string, attempted_email: string, metadata: array<string, mixed>}|null  $securityEvent
     */
    private function resolveVarianceSupervisor(
        User $actor,
        PosTerminal $terminal,
        PosShift $shift,
        array $data,
        ?array &$securityEvent,
    ): ?User {
        $email = Str::lower(trim((string) ($data['supervisor_email'] ?? '')));
        $password = (string) ($data['supervisor_password'] ?? '');

        if ($email === '' || $password === '') {
            return null;
        }

        $rateKey = 'pos-variance-supervisor:' . hash('sha256', $email . '|' . (int) $terminal->id . '|' . (int) $actor->id);

        if (RateLimiter::tooManyAttempts($rateKey, self::SUPERVISOR_MAX_ATTEMPTS)) {
            throw ApiErrorException::translated(429, 'pos.variance_supervisor_throttled', 'pos.variance_supervisor_throttled');
        }

        RateLimiter::hit($rateKey, self::SUPERVISOR_DECAY_SECONDS);

        $supervisor = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $supervisor instanceof User
            || ! is_string($supervisor->password)
            || $supervisor->password === ''
            || ! Hash::check($password, $supervisor->password)) {
            $securityEvent = [
                'event' => self::SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED,
                'attempted_email' => $email,
                'metadata' => [
                    'pos_shift_id' => (int) $shift->id,
                    'pos_terminal_id' => (int) $terminal->id,
                    'reason' => 'invalid_credentials',
                ],
            ];

            throw ApiErrorException::translated(403, 'pos.variance_supervisor_unauthorized', 'pos.variance_supervisor_unauthorized');
        }

        if ((int) $supervisor->id === (int) $shift->cashier_user_id
            || (int) $supervisor->id === (int) $actor->id) {
            $securityEvent = [
                'event' => self::SECURITY_EVENT_SELF_APPROVAL,
                'attempted_email' => $email,
                'metadata' => [
                    'pos_shift_id' => (int) $shift->id,
                    'cashier_user_id' => (int) $shift->cashier_user_id,
                    'attempted_supervisor_user_id' => (int) $supervisor->id,
                    'actor_user_id' => (int) $actor->id,
                ],
            ];

            throw ApiErrorException::translated(403, 'pos.variance_self_approval_forbidden', 'pos.variance_self_approval_forbidden');
        }

        // Pemeriksaan ketat (fail-closed): employment aktif, belum diterminasi, perusahaan aktif
        // yang cocok tanpa fallback default, dan `view_all_branches` atau cabang terminal yang sama.
        if (! EnsurePosTerminalContext::userHasTerminalPermission($supervisor, $terminal, 'pos.shift.approve_variance')) {
            $securityEvent = [
                'event' => self::SECURITY_EVENT_SUPERVISOR_UNAUTHORIZED,
                'attempted_email' => $email,
                'metadata' => [
                    'pos_shift_id' => (int) $shift->id,
                    'pos_terminal_id' => (int) $terminal->id,
                    'attempted_supervisor_user_id' => (int) $supervisor->id,
                    'reason' => 'employment_or_permission_denied',
                ],
            ];

            throw ApiErrorException::translated(403, 'pos.variance_supervisor_unauthorized', 'pos.variance_supervisor_unauthorized');
        }

        return $supervisor;
    }

    /**
     * Kunci penutupan unik per perusahaan: tabrakan dengan shift lain dijawab 409, bukan 500.
     */
    private function assertClosingKeyAvailable(int $companyId, string $closingKey, int $shiftId): void
    {
        $collision = PosShift::query()
            ->where('company_id', $companyId)
            ->where('closing_client_idempotency_key', $closingKey)
            ->whereKeyNot($shiftId)
            ->exists();

        if ($collision) {
            throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
        }
    }

    private function postVarianceJournal(
        PosShift $shift,
        string $variance,
        string $absVariance,
        Account $drawer,
        string $effectivePostingDate,
        int $companyId,
    ): ?int {
        if (bccomp($variance, '0.00', 2) === 0) {
            return null;
        }

        $isShort = bccomp($variance, '0.00', 2) < 0;

        $counterAccount = $this->resolveControlAccount->resolveEntryDateSettingAccount(
            $isShort ? 'pos_cash_shortage_account_id' : 'pos_cash_overage_account_id',
            $effectivePostingDate,
            'pos.account_mapping_missing',
        );

        $memo = ($isShort ? 'Selisih kurang kas' : 'Selisih lebih kas') . ' shift ' . $shift->shift_number;

        $lines = $isShort
            ? [
                ['account_id' => $counterAccount->id, 'debit' => $absVariance, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $drawer->id, 'debit' => '0.00', 'credit' => $absVariance, 'memo' => $memo],
            ]
            : [
                ['account_id' => $drawer->id, 'debit' => $absVariance, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $counterAccount->id, 'debit' => '0.00', 'credit' => $absVariance, 'memo' => $memo],
            ];

        return $this->postSystemJournal($shift, $memo, $companyId, $effectivePostingDate, $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     */
    private function postSystemJournal(
        PosShift $shift,
        string $memo,
        int $companyId,
        string $effectivePostingDate,
        array $lines,
    ): int {
        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $effectivePostingDate,
            'reference' => $shift->shift_number,
            'description' => $memo,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => PosShift::class,
            'source_id' => (int) $shift->id,
            'branch_id' => (int) $shift->branch_id,
            'company_id' => $companyId,
            'lines' => $lines,
        ]);

        return (int) $journalEntry->id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function postClosingTransfer(
        PosShift $shift,
        User $actor,
        array $data,
        Account $drawer,
        string $effectivePostingDate,
        int $companyId,
        string $closingKey,
    ): ?int {
        $amountRaw = $data['closing_transfer_amount'] ?? null;
        $targetAccountId = $data['closing_transfer_account_id'] ?? null;

        if ($amountRaw === null || $amountRaw === '' || $targetAccountId === null) {
            return null;
        }

        $amount = $this->normalizeAmount($amountRaw);

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw ApiErrorException::translated(422, 'pos.amount_invalid', 'pos.amount_invalid');
        }

        $target = $this->resolvePostingAccount(Account::query()->find((int) $targetAccountId), $effectivePostingDate);

        // Jurnal wash `Dr 11140 / Cr 11140` akan memutus sinkronisasi expected_cash dengan saldo
        // GL laci; transfer ke akun laci sendiri selalu ditolak.
        if ((int) $target->id === (int) $drawer->id) {
            throw ApiErrorException::translated(422, 'pos.counter_account_equals_drawer', 'pos.counter_account_equals_drawer');
        }

        $movementKey = isset($data['closing_transfer_client_idempotency_key']) && is_string($data['closing_transfer_client_idempotency_key'])
            ? $data['closing_transfer_client_idempotency_key']
            : $this->derivedIdempotencyKey($closingKey, '-closing-transfer');

        $movementCollision = PosCashMovement::query()
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', $movementKey)
            ->exists();

        if ($movementCollision) {
            throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
        }

        $memo = 'Setor kas laci shift ' . $shift->shift_number;

        $journalEntryId = $this->postSystemJournal($shift, $memo, $companyId, $effectivePostingDate, [
            ['account_id' => $target->id, 'debit' => $amount, 'credit' => '0.00', 'memo' => $memo],
            ['account_id' => $drawer->id, 'debit' => '0.00', 'credit' => $amount, 'memo' => $memo],
        ]);

        PosCashMovement::query()->create([
            'company_id' => $companyId,
            'branch_id' => (int) $shift->branch_id,
            'pos_shift_id' => (int) $shift->id,
            'movement_type' => PosCashMovement::TYPE_CLOSING_TRANSFER,
            'amount' => $amount,
            'counter_account_id' => (int) $target->id,
            'reason' => $memo,
            'created_by' => (int) $actor->id,
            'journal_entry_id' => $journalEntryId,
            'client_idempotency_key' => $movementKey,
        ]);

        return $journalEntryId;
    }
}
