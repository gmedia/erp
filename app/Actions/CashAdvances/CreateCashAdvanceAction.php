<?php

namespace App\Actions\CashAdvances;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\CashAdvance;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Database\TransactionRetrier;
use App\Support\Treasury\EmployeeBranchScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

/**
 * Buat uang muka karyawan berstatus draft (T3B-PR2, #1049). Nomor `CA-YYYY-000001`.
 *
 * Kurs R1 (kurs pencairan) disimpan sebagai exchange_rate. base_amount dihitung BCMath
 * dari amount * exchange_rate. Cabang diturunkan dari karyawan, bukan input bebas.
 */
class CreateCashAdvanceAction
{
    public const DOCUMENT_TYPE = 'cash_advance';

    public const DOCUMENT_PREFIX = 'CA';

    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
        private readonly DocumentFxCalculator $fx,
    ) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function execute(array $validated): CashAdvance
    {
        return TransactionRetrier::run(function () use ($validated): CashAdvance {
            $employment = EmployeeBranchScope::currentEmploymentOrFail((int) $validated['employee_id']);

            $date = Carbon::parse((string) $validated['request_date']);
            $currency = strtoupper((string) ($validated['currency'] ?? 'IDR'));
            $companyId = EmployeeBranchScope::companyIdOf($employment);
            $rate = $this->fx->resolveCommercialRate(
                $currency,
                $date,
                (int) $employment->branch_id,
                $companyId,
                isset($validated['exchange_rate']) ? (string) $validated['exchange_rate'] : null,
            );
            $amount = (string) $validated['amount'];

            return CashAdvance::query()->create([
                'advance_number' => $this->numbers->execute(
                    documentType: self::DOCUMENT_TYPE,
                    prefix: self::DOCUMENT_PREFIX,
                    branchId: (int) $employment->branch_id,
                    date: $date,
                    companyId: $companyId,
                    existingModel: CashAdvance::class,
                    numberColumn: 'advance_number',
                ),
                'employee_id' => (int) $employment->employee_id,
                'branch_id' => (int) $employment->branch_id,
                'company_id' => $companyId,
                'department_id' => $validated['department_id'] ?? null,
                'request_date' => $date->toDateString(),
                'needed_date' => $validated['needed_date'] ?? null,
                'currency' => $currency,
                'exchange_rate' => $rate,
                'amount' => $amount,
                'base_amount' => $this->fx->toBaseAmount($amount, $rate),
                'settled_amount' => '0.00',
                'returned_amount' => '0.00',
                'purpose' => (string) $validated['purpose'],
                'status' => CashAdvance::STATUS_DRAFT,
                'created_by' => Auth::id(),
            ])->load(CashAdvance::RESOURCE_RELATIONS);
        }, 'concurrency.conflict');
    }
}
