<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Pos\Concerns\PosPostingSupport;
use App\Actions\SecurityLogs\RecordSecurityLogAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Support\Access\BranchScopeResolver;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Penutupan shift kasir POS native / Z-Report (T6C-POS-PR6, #1255).
 *
 * `expected_cash = opening + net_cash_sales - cash_refunds + cash_in - (cash_drop + petty_expense)`
 * dihitung deterministik dengan BCMath dari mutasi kas dan (bila tabelnya sudah ada) penjualan
 * tunai bersih serta refund tunai shift. Selisih kas di atas ambang Setting menahan shift di
 * `closing_review` sampai supervisor berbeda user berizin `pos.shift.approve_variance` menyetujui
 * (SoD). Selisih kurang/lebih diposting ke `52220`/`41850` dengan akun di-resolve lintas `CoaVersion`.
 */
class ClosePosShiftAction
{
    use PosPostingSupport;

    private const SECURITY_EVENT_SELF_APPROVAL = 'pos_variance_self_approval_forbidden';

    private const STATUSES_FOR_SALES = ['completed', 'late_period_review'];

    public function __construct(
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly CreateJournalEntryAction $createJournalEntry,
        private readonly BranchScopeResolver $branchScope,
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

        // Otorisasi SoD diselesaikan di luar transaksi: percobaan self-approval harus tercatat di
        // SecurityLog walau transaksi penutupan digulung. Varians otoritatif tetap dihitung ulang
        // di dalam transaksi dengan baris shift terkunci.
        $previewVariance = bcsub($countedCashAmount, $this->breakdown($shift)['expected_cash_amount'], 2);
        $supervisor = bccomp(ltrim($previewVariance, '-'), $threshold, 2) > 0
            ? $this->resolveVarianceSupervisor($actor, $shift, $data)
            : null;

        return TransactionRetrier::run(function () use ($terminal, $shift, $actor, $data, $countedCashAmount, $closingKey, $companyId, $threshold, $supervisor): PosShift {
            $locked = PosShift::query()->whereKey($shift->id)->lockForUpdate()->first();

            if ($locked === null
                || (int) $locked->company_id !== $companyId
                || (int) $locked->pos_terminal_id !== (int) $terminal->id) {
                abort(404);
            }

            if ($locked->status === PosShift::STATUS_CLOSED) {
                if ($locked->closing_client_idempotency_key !== null
                    && hash_equals((string) $locked->closing_client_idempotency_key, $closingKey)) {
                    return $locked;
                }

                throw ApiErrorException::translated(409, 'pos.shift_already_closed', 'pos.shift_already_closed');
            }

            $breakdown = $this->breakdown($locked);
            $expectedCashAmount = $breakdown['expected_cash_amount'];
            $variance = bcsub($countedCashAmount, $expectedCashAmount, 2);
            $absVariance = ltrim($variance, '-');

            if (bccomp($absVariance, $threshold, 2) > 0) {
                if ($supervisor === null) {
                    $locked->forceFill([
                        'status' => PosShift::STATUS_CLOSING_REVIEW,
                        'expected_cash_amount' => $expectedCashAmount,
                        'counted_cash_amount' => $countedCashAmount,
                        'cash_variance_amount' => $variance,
                    ])->save();

                    return $locked->fresh();
                }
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
                'approved_variance_by_user_id' => bccomp($absVariance, $threshold, 2) > 0 ? $supervisor?->id : null,
                'expected_cash_amount' => $expectedCashAmount,
                'counted_cash_amount' => $countedCashAmount,
                'cash_variance_amount' => $variance,
                'closing_journal_entry_id' => $closingJournalEntryId ?? $transferJournalEntryId,
                'closing_client_idempotency_key' => $closingKey,
            ])->save();

            return $locked->fresh();
        });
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
     * Penjualan tunai bersih shift (bruto tunai - kembalian). Aman sebelum PR2/PR3 merge:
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

        $change = DB::table('pos_orders')
            ->where('pos_shift_id', $shiftId)
            ->whereIn('status', self::STATUSES_FOR_SALES)
            ->selectRaw('COALESCE(SUM(change_amount), 0) as total')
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
     * @param  array<string, mixed>  $data
     */
    private function resolveVarianceSupervisor(User $actor, PosShift $shift, array $data): ?User
    {
        $email = Str::lower(trim((string) ($data['supervisor_email'] ?? '')));
        $password = (string) ($data['supervisor_password'] ?? '');

        if ($email === '' || $password === '') {
            // Tanpa kredensial: hanya aktor lain yang berizin boleh menyetujui selisih kas.
            if ((int) $actor->id === (int) $shift->cashier_user_id) {
                return null;
            }

            return $this->isAuthorizedSupervisor($actor, $shift) ? $actor : null;
        }

        $supervisor = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();

        if (! $supervisor instanceof User || ! Hash::check($password, $supervisor->password)) {
            throw ApiErrorException::translated(403, 'pos.variance_supervisor_unauthorized', 'pos.variance_supervisor_unauthorized');
        }

        if ((int) $supervisor->id === (int) $shift->cashier_user_id) {
            $this->securityLog->execute(self::SECURITY_EVENT_SELF_APPROVAL, (int) $actor->id, null, [
                'pos_shift_id' => (int) $shift->id,
                'cashier_user_id' => (int) $shift->cashier_user_id,
                'attempted_supervisor_user_id' => (int) $supervisor->id,
            ]);

            throw ApiErrorException::translated(403, 'pos.variance_self_approval_forbidden', 'pos.variance_self_approval_forbidden');
        }

        if (! $this->isAuthorizedSupervisor($supervisor, $shift)) {
            throw ApiErrorException::translated(403, 'pos.variance_supervisor_unauthorized', 'pos.variance_supervisor_unauthorized');
        }

        return $supervisor;
    }

    private function isAuthorizedSupervisor(User $user, PosShift $shift): bool
    {
        $employee = $user->employee;

        if ($employee === null || ! $employee->hasPermission('pos.shift.approve_variance')) {
            return false;
        }

        return in_array(
            (int) $shift->branch_id,
            $this->branchScope->allowedBranchIds($user, (int) $shift->company_id),
            true,
        );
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

        $memo = 'Setor kas laci shift ' . $shift->shift_number;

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
            'lines' => [
                ['account_id' => $target->id, 'debit' => $amount, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $drawer->id, 'debit' => '0.00', 'credit' => $amount, 'memo' => $memo],
            ],
        ]);

        $movementKey = isset($data['closing_transfer_client_idempotency_key']) && is_string($data['closing_transfer_client_idempotency_key'])
            ? $data['closing_transfer_client_idempotency_key']
            : $this->derivedIdempotencyKey($closingKey, '-closing-transfer');

        PosCashMovement::query()->create([
            'company_id' => $companyId,
            'branch_id' => (int) $shift->branch_id,
            'pos_shift_id' => (int) $shift->id,
            'movement_type' => PosCashMovement::TYPE_CLOSING_TRANSFER,
            'amount' => $amount,
            'counter_account_id' => (int) $target->id,
            'reason' => $memo,
            'created_by' => (int) $actor->id,
            'journal_entry_id' => (int) $journalEntry->id,
            'client_idempotency_key' => $movementKey,
        ]);

        return (int) $journalEntry->id;
    }
}
