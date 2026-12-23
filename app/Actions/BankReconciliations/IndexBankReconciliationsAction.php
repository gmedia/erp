<?php

namespace App\Actions\BankReconciliations;

use App\Actions\Concerns\InteractsWithIndexRequest;
use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Domain\BankReconciliations\BankReconciliationFilterService;
use App\Http\Requests\BankReconciliations\IndexBankReconciliationRequest;
use App\Models\BankReconciliation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class IndexBankReconciliationsAction
{
    use InteractsWithIndexRequest;

    public function __construct(
        private BankReconciliationFilterService $filterService,
        private ReconciliationCompanyResolver $companyResolver,
    ) {}

    public function execute(IndexBankReconciliationRequest $request, ?int $companyId = null): LengthAwarePaginator
    {
        $query = BankReconciliation::query()->with([
            'account',
            'fiscalYear',
            'completedBy',
            'creator',
        ]);

        $this->companyResolver->limitQuery($query, $companyId);

        return $this->handleIndexRequest(
            $request,
            $query,
            $this->filterService,
            ['notes'],
            ['status', 'account_id', 'branch_id', 'fiscal_year_id', 'date_from', 'date_to'],
            'reconciliation_date',
            [
                'account_id',
                'reconciliation_date',
                'period_start',
                'period_end',
                'statement_balance',
                'book_balance',
                'difference',
                'status',
                'created_at',
            ],
        );
    }
}
