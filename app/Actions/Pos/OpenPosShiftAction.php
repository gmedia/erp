<?php

namespace App\Actions\Pos;

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Pos\Concerns\PosPostingSupport;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\User;
use App\Support\Database\TransactionRetrier;

/**
 * Pembukaan shift kasir POS native (T6C-POS-PR6, #1255).
 *
 * Idempoten atas `(company_id, client_idempotency_key)`; satu terminal hanya boleh memiliki satu
 * shift berstatus `open`/`closing_review`. Modal awal tunai yang disertai akun lawan diposting
 * `Dr 11140 (laci) / Cr akun lawan` pada tanggal posting efektif, dengan seluruh akun di-resolve
 * lintas `CoaVersion` lewat {@see ResolveControlAccountAction::resolveLeafCounterpart()}.
 * Nominal uang selalu string desimal BCMath — tanpa cast float.
 */
class OpenPosShiftAction
{
    use PosPostingSupport;

    public function __construct(
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly CreateJournalEntryAction $createJournalEntry,
    ) {}

    /**
     * @param  array{opening_cash_amount?: string|null, counter_account_id?: int|null, client_idempotency_key: string, notes?: string|null}  $data
     */
    public function execute(PosTerminal $terminal, User $cashier, array $data): PosShift
    {
        $idempotencyKey = (string) $data['client_idempotency_key'];
        $companyId = (int) $terminal->company_id;
        $openingCashAmount = $this->normalizeAmount($data['opening_cash_amount'] ?? '0.00');

        $existing = $this->findByIdempotencyKey($companyId, $idempotencyKey);

        if ($existing !== null) {
            return $this->replayedShift($existing, $terminal);
        }

        $counterAccountId = isset($data['counter_account_id']) ? (int) $data['counter_account_id'] : null;

        return TransactionRetrier::run(function () use ($terminal, $cashier, $data, $idempotencyKey, $companyId, $openingCashAmount, $counterAccountId): PosShift {
            // Serialisasi pembukaan shift per terminal agar dua request paralel tidak sama-sama lolos.
            PosTerminal::query()->whereKey($terminal->id)->lockForUpdate()->first();

            $existing = $this->findByIdempotencyKey($companyId, $idempotencyKey);

            if ($existing !== null) {
                return $this->replayedShift($existing, $terminal);
            }

            $blocking = PosShift::query()
                ->where('company_id', $companyId)
                ->where('pos_terminal_id', $terminal->id)
                ->whereIn('status', [PosShift::STATUS_OPEN, PosShift::STATUS_CLOSING_REVIEW])
                ->lockForUpdate()
                ->exists();

            if ($blocking) {
                throw ApiErrorException::translated(409, 'pos.shift_already_open', 'pos.shift_already_open');
            }

            $shift = PosShift::query()->create([
                'company_id' => $companyId,
                'branch_id' => (int) $terminal->branch_id,
                'warehouse_id' => (int) $terminal->warehouse_id,
                'pos_terminal_id' => (int) $terminal->id,
                'shift_number' => $this->nextShiftNumber($companyId),
                'cashier_user_id' => (int) $cashier->id,
                'opened_at' => now(),
                'opening_cash_amount' => $openingCashAmount,
                'expected_cash_amount' => $openingCashAmount,
                'cash_variance_amount' => '0.00',
                'status' => PosShift::STATUS_OPEN,
                'client_idempotency_key' => $idempotencyKey,
                'notes' => $data['notes'] ?? null,
            ]);

            if (bccomp($openingCashAmount, '0.00', 2) > 0 && $counterAccountId !== null) {
                $this->postOpeningFloat($shift, $terminal, $cashier, $openingCashAmount, $counterAccountId, $idempotencyKey);
            }

            return $shift->fresh();
        });
    }

    private function findByIdempotencyKey(int $companyId, string $idempotencyKey): ?PosShift
    {
        return PosShift::query()
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', $idempotencyKey)
            ->first();
    }

    private function replayedShift(PosShift $existing, PosTerminal $terminal): PosShift
    {
        if ((int) $existing->company_id !== (int) $terminal->company_id
            || (int) $existing->pos_terminal_id !== (int) $terminal->id) {
            throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
        }

        return $existing;
    }

    private function postOpeningFloat(
        PosShift $shift,
        PosTerminal $terminal,
        User $cashier,
        string $amount,
        int $counterAccountId,
        string $idempotencyKey,
    ): void {
        $companyId = (int) $terminal->company_id;
        $effectivePostingDate = $this->effectivePostingDate($companyId);

        $drawer = $this->resolvePostingAccount(
            Account::query()->find((int) $terminal->cash_drawer_account_id),
            $effectivePostingDate,
        );
        $counter = $this->resolvePostingAccount(Account::query()->find($counterAccountId), $effectivePostingDate);

        // Jurnal wash `Dr 11140 / Cr 11140` akan memutus sinkronisasi expected_cash dengan saldo
        // GL laci; akun lawan yang sama dengan akun laci selalu ditolak.
        if ((int) $counter->id === (int) $drawer->id) {
            throw ApiErrorException::translated(422, 'pos.counter_account_equals_drawer', 'pos.counter_account_equals_drawer');
        }

        $movementKey = $this->derivedIdempotencyKey($idempotencyKey, '-opening-float');
        $movementCollision = PosCashMovement::query()
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', $movementKey)
            ->exists();

        if ($movementCollision) {
            throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
        }

        $memo = 'Modal awal kas laci shift ' . $shift->shift_number;

        $journalEntry = $this->createJournalEntry->execute([
            'entry_date' => $effectivePostingDate,
            'reference' => $shift->shift_number,
            'description' => $memo,
            'status' => 'posted',
            'journal_type' => 'system',
            'source_type' => PosShift::class,
            'source_id' => $shift->id,
            'branch_id' => (int) $shift->branch_id,
            'company_id' => $companyId,
            'lines' => [
                ['account_id' => $drawer->id, 'debit' => $amount, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $counter->id, 'debit' => '0.00', 'credit' => $amount, 'memo' => $memo],
            ],
        ]);

        PosCashMovement::query()->create([
            'company_id' => $companyId,
            'branch_id' => (int) $shift->branch_id,
            'pos_shift_id' => (int) $shift->id,
            'movement_type' => PosCashMovement::TYPE_OPENING_FLOAT,
            'amount' => $amount,
            'counter_account_id' => (int) $counter->id,
            'reason' => $memo,
            'created_by' => (int) $cashier->id,
            'journal_entry_id' => (int) $journalEntry->id,
            'client_idempotency_key' => $movementKey,
        ]);
    }

    private function nextShiftNumber(int $companyId): string
    {
        $prefix = 'SFT-' . now()->format('Y') . '-';

        $last = PosShift::query()
            ->where('company_id', $companyId)
            ->where('shift_number', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('shift_number')
            ->value('shift_number');

        $sequence = is_string($last) && str_starts_with($last, $prefix)
            ? (int) substr($last, strlen($prefix)) + 1
            : 1;

        return $prefix . str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
    }
}
