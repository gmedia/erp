<?php

namespace App\Actions\Currency;

use App\Actions\Currency\Concerns\ResolvesFxRevaluationCompany;
use App\Services\Currency\FxRevaluationCalculator;

/**
 * Pratinjau revaluasi kurs periode-akhir tanpa menulis ke DB (T2A-PR5, #1031).
 */
class PreviewFxRevaluationAction
{
    use ResolvesFxRevaluationCompany;

    public function __construct(
        private readonly FxRevaluationCalculator $calculator,
    ) {}

    /**
     * @return array{
     *     revaluation_date: string,
     *     branch_id: int|null,
     *     lines: list<array<string, mixed>>,
     *     total_unrealized_gain: string,
     *     total_unrealized_loss: string,
     *     net_unrealized_fx: string,
     * }
     */
    public function execute(string $revaluationDate, ?int $branchId): array
    {
        $result = $this->calculator->calculate(
            $revaluationDate,
            $branchId,
            $this->companyIdForRevaluation($branchId),
        );

        return [
            'revaluation_date' => $revaluationDate,
            'branch_id' => $branchId,
            ...$result,
        ];
    }
}
