<?php

namespace App\Actions\Intercompany;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\IntercompanyTransaction;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Buat / ubah transaksi antar perusahaan berstatus draft (T4D-PR4, #1093).
 *
 * Validasi domain (fail-closed, 422 berkode):
 * - perusahaan sumber dan target WAJIB berbeda (transfer antar cabang satu perusahaan memakai `1999-IBC`);
 * - kedua perusahaan aktif;
 * - cabang sumber milik perusahaan sumber, cabang target milik perusahaan target;
 * - mata uang aktif;
 * - loan/transfer wajib membawa akun lawan di kedua entitas.
 * Nomor dokumen `IC-YYYY-NNNNNN` diterbitkan lewat DocumentSequence.
 */
class SaveIntercompanyTransactionAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated): IntercompanyTransaction
    {
        $this->assertDomain($validated);

        return TransactionRetrier::run(function () use ($validated): IntercompanyTransaction {
            $date = Carbon::parse((string) $validated['transaction_date']);

            $transaction = IntercompanyTransaction::query()->create([
                ...$validated,
                'transaction_number' => $this->numbers->execute(
                    documentType: IntercompanyTransaction::DOCUMENT_TYPE,
                    prefix: IntercompanyTransaction::DOCUMENT_PREFIX,
                    branchId: null,
                    date: $date,
                    // Nomor IC bersifat global (unik lintas perusahaan): urutan dipegang perusahaan default.
                    companyId: app(CompanyScopeResolver::class)->defaultCompanyId(),
                    existingModel: IntercompanyTransaction::class,
                    numberColumn: 'transaction_number',
                ),
                'status' => IntercompanyTransaction::STATUS_DRAFT,
                'created_by' => Auth::id(),
            ]);

            return $transaction->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * PUT parsial: atribut yang tidak dikirim memakai nilai dokumen saat ini.
     *
     * @param  array<string, mixed>  $validated
     */
    public function update(IntercompanyTransaction $transaction, array $validated): IntercompanyTransaction
    {
        return TransactionRetrier::run(function () use ($transaction, $validated): IntercompanyTransaction {
            /** @var IntercompanyTransaction $locked */
            $locked = IntercompanyTransaction::query()->lockForUpdate()->findOrFail($transaction->id);

            if ($locked->status !== IntercompanyTransaction::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'intercompany.not_draft', 'intercompany.not_draft');
            }

            $this->assertDomain([...$this->currentAttributes($locked), ...$validated]);

            $locked->update($validated);

            return $locked->refresh()->load(IntercompanyTransaction::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }

    /**
     * @return array<string, mixed>
     */
    private function currentAttributes(IntercompanyTransaction $transaction): array
    {
        return $transaction->only([
            'source_company_id',
            'target_company_id',
            'source_branch_id',
            'target_branch_id',
            'transaction_type',
            'currency_id',
            'source_counterpart_account_id',
            'target_counterpart_account_id',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertDomain(array $attributes): void
    {
        $sourceId = (int) $attributes['source_company_id'];
        $targetId = (int) $attributes['target_company_id'];

        if ($sourceId === $targetId) {
            throw ApiErrorException::translated(422, 'intercompany.same_company_not_allowed', 'intercompany.same_company_not_allowed');
        }

        $activeCount = Company::query()->whereIn('id', [$sourceId, $targetId])->where('is_active', true)->count();

        if ($activeCount !== 2) {
            throw ApiErrorException::translated(422, 'intercompany.company_inactive', 'intercompany.company_inactive');
        }

        $this->assertBranchBelongsTo($attributes['source_branch_id'] ?? null, $sourceId);
        $this->assertBranchBelongsTo($attributes['target_branch_id'] ?? null, $targetId);

        if (! Currency::query()->whereKey((int) $attributes['currency_id'])->where('is_active', true)->exists()) {
            throw ApiErrorException::translated(422, 'intercompany.currency_inactive', 'intercompany.currency_inactive');
        }

        if (
            in_array($attributes['transaction_type'] ?? null, IntercompanyTransaction::COUNTERPART_REQUIRED_TYPES, true)
            && (($attributes['source_counterpart_account_id'] ?? null) === null || ($attributes['target_counterpart_account_id'] ?? null) === null)
        ) {
            throw ApiErrorException::translated(422, 'intercompany.counterpart_account_required', 'intercompany.counterpart_account_required');
        }
    }

    /**
     * Cabang tanpa `company_id` dianggap milik perusahaan default (selaras backfill #1077).
     */
    private function assertBranchBelongsTo(mixed $branchId, int $companyId): void
    {
        if ($branchId === null) {
            return;
        }

        $branch = Branch::query()->whereKey((int) $branchId)->first(['id', 'company_id']);
        $branchCompanyId = $branch?->company_id !== null
            ? (int) $branch->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($branch === null || $branchCompanyId !== $companyId) {
            throw ApiErrorException::translated(422, 'intercompany.branch_company_mismatch', 'intercompany.branch_company_mismatch');
        }
    }
}
