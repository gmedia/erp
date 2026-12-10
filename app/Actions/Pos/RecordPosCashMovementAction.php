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
use Illuminate\Validation\ValidationException;

/**
 * Mutasi kas laci POS native (T6C-POS-PR6, #1255): `cash_in`, `cash_drop`, `petty_expense`.
 *
 * Idempoten atas `(company_id, client_idempotency_key)`. Shift wajib milik terminal pemanggil dan
 * berstatus `open`. Setiap mutasi diposting ke jurnal `posted` pada tanggal posting efektif dengan
 * akun laci (`11140`) dan akun lawan yang di-resolve lintas `CoaVersion`; saldo kas diharapkan
 * shift diperbarui atomik (`lockForUpdate` + BCMath).
 */
class RecordPosCashMovementAction
{
    use PosPostingSupport;

    /** @var list<string> */
    public const SUPPORTED_TYPES = [
        PosCashMovement::TYPE_CASH_IN,
        PosCashMovement::TYPE_CASH_DROP,
        PosCashMovement::TYPE_PETTY_EXPENSE,
    ];

    public function __construct(
        private readonly ResolveControlAccountAction $resolveControlAccount,
        private readonly ResolveEffectivePostingDateAction $resolvePostingDate,
        private readonly CreateJournalEntryAction $createJournalEntry,
    ) {}

    /**
     * @param  array{movement_type: string, amount: string, counter_account_id: int, reason?: string|null, client_idempotency_key: string}  $data
     */
    public function execute(PosTerminal $terminal, PosShift $shift, User $actor, array $data): PosCashMovement
    {
        $movementType = (string) $data['movement_type'];
        $amount = $this->normalizeAmount($data['amount']);
        $companyId = (int) $terminal->company_id;
        $idempotencyKey = (string) $data['client_idempotency_key'];

        if (! in_array($movementType, self::SUPPORTED_TYPES, true)) {
            // Pertahanan lapis kedua; controller sudah memvalidasi daftar tipe yang diizinkan.
            throw ValidationException::withMessages(['movement_type' => 'The selected POS cash movement type is invalid.']);
        }

        if (bccomp($amount, '0.00', 2) <= 0) {
            throw ApiErrorException::translated(422, 'pos.amount_invalid', 'pos.amount_invalid');
        }

        $existing = $this->findByIdempotencyKey($companyId, $idempotencyKey);

        if ($existing !== null) {
            return $this->replayedMovement($existing, $shift);
        }

        return TransactionRetrier::run(function () use ($terminal, $shift, $actor, $data, $movementType, $amount, $companyId, $idempotencyKey): PosCashMovement {
            $locked = PosShift::query()->whereKey($shift->id)->lockForUpdate()->first();

            if ($locked === null
                || (int) $locked->company_id !== $companyId
                || (int) $locked->pos_terminal_id !== (int) $terminal->id) {
                abort(404);
            }

            $existing = $this->findByIdempotencyKey($companyId, $idempotencyKey);

            if ($existing !== null) {
                return $this->replayedMovement($existing, $locked);
            }

            if ($locked->status !== PosShift::STATUS_OPEN) {
                throw ApiErrorException::translated(409, 'pos.shift_not_open', 'pos.shift_not_open');
            }

            $effectivePostingDate = $this->effectivePostingDate($companyId);
            $drawer = $this->resolvePostingAccount(
                Account::query()->find((int) $terminal->cash_drawer_account_id),
                $effectivePostingDate,
            );
            $counter = $this->resolvePostingAccount(
                Account::query()->find((int) $data['counter_account_id']),
                $effectivePostingDate,
            );

            // Mutasi kas ke akun laci sendiri menghasilkan jurnal wash yang tidak mengubah GL
            // tetapi menggeser expected_cash; tolak agar keduanya tetap sinkron.
            if ((int) $counter->id === (int) $drawer->id) {
                throw ApiErrorException::translated(422, 'pos.counter_account_equals_drawer', 'pos.counter_account_equals_drawer');
            }

            $journalEntry = $this->createJournalEntry->execute([
                'entry_date' => $effectivePostingDate,
                'reference' => $locked->shift_number,
                'description' => $this->journalDescription($movementType, $locked),
                'status' => 'posted',
                'journal_type' => 'system',
                'source_type' => PosCashMovement::class,
                'source_id' => null,
                'branch_id' => (int) $locked->branch_id,
                'company_id' => $companyId,
                'lines' => $this->journalLines($movementType, $amount, $drawer->id, $counter->id, $locked),
            ]);

            $movement = PosCashMovement::query()->create([
                'company_id' => $companyId,
                'branch_id' => (int) $locked->branch_id,
                'pos_shift_id' => (int) $locked->id,
                'movement_type' => $movementType,
                'amount' => $amount,
                'counter_account_id' => (int) $counter->id,
                'reason' => $data['reason'] ?? null,
                'created_by' => (int) $actor->id,
                'journal_entry_id' => (int) $journalEntry->id,
                'client_idempotency_key' => $idempotencyKey,
            ]);

            // Sumber journal entry baru diketahui setelah insert; tautkan source_id ke mutasi.
            $journalEntry->forceFill(['source_id' => $movement->id])->save();

            $this->applyExpectedCash($locked, $movementType, $amount);

            return $movement->fresh();
        });
    }

    private function findByIdempotencyKey(int $companyId, string $idempotencyKey): ?PosCashMovement
    {
        return PosCashMovement::query()
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', $idempotencyKey)
            ->first();
    }

    private function replayedMovement(PosCashMovement $existing, PosShift $shift): PosCashMovement
    {
        if ((int) $existing->pos_shift_id !== (int) $shift->id) {
            throw ApiErrorException::translated(409, 'pos.idempotency_key_conflict', 'pos.idempotency_key_conflict');
        }

        return $existing;
    }

    /**
     * @return list<array{account_id: int, debit: string, credit: string, memo: string}>
     */
    private function journalLines(string $movementType, string $amount, int $drawerId, int $counterId, PosShift $shift): array
    {
        $memo = $this->journalDescription($movementType, $shift);

        if ($movementType === PosCashMovement::TYPE_CASH_IN) {
            return [
                ['account_id' => $drawerId, 'debit' => $amount, 'credit' => '0.00', 'memo' => $memo],
                ['account_id' => $counterId, 'debit' => '0.00', 'credit' => $amount, 'memo' => $memo],
            ];
        }

        return [
            ['account_id' => $counterId, 'debit' => $amount, 'credit' => '0.00', 'memo' => $memo],
            ['account_id' => $drawerId, 'debit' => '0.00', 'credit' => $amount, 'memo' => $memo],
        ];
    }

    private function journalDescription(string $movementType, PosShift $shift): string
    {
        $label = match ($movementType) {
            PosCashMovement::TYPE_CASH_IN => 'Kas masuk laci',
            PosCashMovement::TYPE_CASH_DROP => 'Setor kas laci',
            default => 'Kas kecil laci',
        };

        return $label . ' shift ' . $shift->shift_number;
    }

    private function applyExpectedCash(PosShift $shift, string $movementType, string $amount): void
    {
        $expected = (string) $shift->expected_cash_amount;

        $updated = $movementType === PosCashMovement::TYPE_CASH_IN
            ? bcadd($expected, $amount, 2)
            : bcsub($expected, $amount, 2);

        $shift->forceFill(['expected_cash_amount' => $updated])->save();
    }
}
