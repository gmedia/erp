<?php

namespace App\Exports;

use App\Domain\Banking\ReconciliationCompanyResolver;
use App\Exports\Concerns\BaseExport;
use App\Models\BankReconciliation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class BankReconciliationExport extends BaseExport
{
    public function query(): Builder
    {
        $query = BankReconciliation::query()->with(['account', 'fiscalYear', 'completedBy']);

        // Tabel ini tidak punya kolom company_id, jadi filter perusahaan umum tidak boleh menerimanya.
        $companyId = $this->filters['company_id'] ?? null;
        app(ReconciliationCompanyResolver::class)->limitQuery($query, is_numeric($companyId) ? (int) $companyId : null);

        $this->applyConfiguredFilters(
            $query,
            Arr::except($this->filters, ['company_id']),
            ['notes'],
            ['status' => 'status', 'account_id' => 'account_id', 'branch_id' => 'branch_id', 'fiscal_year_id' => 'fiscal_year_id'],
            ['reconciliation_date' => ['from' => 'date_from', 'to' => 'date_to']],
        );

        return $query->orderBy('reconciliation_date', 'desc');
    }

    protected function columns(): array
    {
        return [
            'ID' => fn (BankReconciliation $item): mixed => $item->id,
            'Account' => fn (BankReconciliation $item): mixed => $this->relatedAttribute($item, 'account', 'name'),
            'Fiscal Year' => fn (BankReconciliation $item): mixed => $this->relatedAttribute(
                $item,
                'fiscalYear',
                'name',
            ),
            'Date' => fn (BankReconciliation $item): mixed => $this->formatDateValue(
                $item->reconciliation_date,
                'Y-m-d',
            ),
            'Statement Balance' => fn (BankReconciliation $item): mixed => (float) $item->statement_balance,
            'Book Balance' => fn (BankReconciliation $item): mixed => (float) $item->book_balance,
            'Reconciled Balance' => fn (BankReconciliation $item): mixed => (float) $item->reconciled_balance,
            'Difference' => fn (BankReconciliation $item): mixed => (float) $item->difference,
            'Status' => fn (BankReconciliation $item): mixed => $item->status,
        ];
    }
}
