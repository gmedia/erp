<?php

namespace App\Actions\Reports\Concerns;

use App\Actions\Concerns\AssertsSingleCurrency;
use App\Actions\Concerns\ResolvesReportCurrencyMode;
use App\Models\CustomerInvoice;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

trait BuildsCustomerInvoiceReportQuery
{
    use AssertsSingleCurrency;
    use ResolvesReportCurrencyMode;

    /**
     * Build base customer invoice report query with common joins and columns.
     *
     * @param  int|null  $companyId  perusahaan aktif; null = tanpa batasan
     * @param  array<int, string>  $additionalColumns
     * @param  array<int, mixed>  $additionalBindings
     */
    protected function buildBaseCustomerInvoiceQuery(
        ?int $companyId,
        array $additionalColumns = [],
        array $additionalBindings = [],
        ?string $amountDueSql = null,
        ?string $amountReceivedSql = null,
        ?string $creditNoteAmountSql = null,
        ?string $grandTotalSql = null,
        ?string $downPaymentAppliedSql = null,
    ): Builder {
        $baseColumns = [
            'ci.id as customer_invoice_id',
            'ci.invoice_number',
            'ci.invoice_date',
            'ci.due_date',
            $grandTotalSql !== null ? $grandTotalSql . ' as grand_total' : 'ci.grand_total',
            $amountReceivedSql !== null ? $amountReceivedSql . ' as amount_received' : 'ci.amount_received',
            $creditNoteAmountSql !== null ? $creditNoteAmountSql . ' as credit_note_amount' : 'ci.credit_note_amount',
            $downPaymentAppliedSql !== null ? $downPaymentAppliedSql . ' as down_payment_applied' : 'ci.down_payment_applied',
            $amountDueSql !== null ? $amountDueSql . ' as amount_due' : 'ci.amount_due',
            'ci.status',
            'c.id as customer_id',
            'c.name as customer_name',
            'b.id as branch_id',
            'b.name as branch_name',
        ];

        $allColumns = array_merge($baseColumns, $additionalColumns);

        $query = CustomerInvoice::query()
            ->from('customer_invoices as ci')
            ->join('customers as c', 'ci.customer_id', '=', 'c.id')
            ->leftJoin('branches as b', 'ci.branch_id', '=', 'b.id')
            ->selectRaw($this->compileSelectColumns($allColumns), $additionalBindings)
            ->withCasts($this->getBaseCasts());

        CompanyQueryScope::applyColumn($query, 'ci.company_id', $companyId);

        return $query;
    }

    /**
     * Get base casts for customer invoice report queries.
     *
     * @return array<string, string>
     */
    protected function getBaseCasts(): array
    {
        return [
            'invoice_date' => 'date',
            'due_date' => 'date',
            'grand_total' => 'decimal:2',
            'amount_received' => 'decimal:2',
            'credit_note_amount' => 'decimal:2',
            'down_payment_applied' => 'decimal:2',
            'amount_due' => 'decimal:2',
        ];
    }

    /**
     * Apply common customer invoice report filters.
     */
    protected function applyBaseCustomerInvoiceFilters(FormRequest $request, Builder $query): void
    {
        $this->applyIntegerFilter($request, $query, 'customer_id', 'ci.customer_id');
        $this->applyIntegerFilter($request, $query, 'branch_id', 'ci.branch_id');
        $this->applyStringFilter($request, $query, 'status', 'ci.status');
        $this->applyDateRangeFilter($request, $query, 'ci.invoice_date');
        $this->applySearchFilter($request, $query, $this->getBaseSearchColumns());
    }

    /**
     * @param  int|null  $companyId  perusahaan aktif; null = tanpa batasan
     * @param  bool  $allowBaseMode  hanya true bila report menskalakan seluruh kolom ke base IDR
     */
    protected function guardCustomerInvoiceCurrency(
        FormRequest $request,
        ?int $companyId,
        string $context,
        bool $allowBaseMode = false,
    ): void {
        $query = CustomerInvoice::query()
            ->getQuery()
            ->from('customer_invoices');

        // Mata uang dokumen perusahaan lain tidak boleh memblokir laporan ini.
        CompanyQueryScope::applyColumn($query, 'customer_invoices.company_id', $companyId);

        if (($customerId = $request->integer('customer_id')) > 0) {
            $query->where('customer_id', $customerId);
        }

        if (($branchId = $request->integer('branch_id')) > 0) {
            $query->where('branch_id', $branchId);
        }

        if (($status = $request->string('status')->toString()) !== '') {
            $query->where('status', $status);
        } else {
            // Draft/cancelled/void tidak ikut laporan, jadi mata uangnya tidak boleh memblokir agregasi.
            $query->whereIn('status', ['sent', 'partially_paid', 'overdue', 'paid']);
        }

        // Mode base hanya sah bila report menskalakan semua kolom ke IDR; selain itu tetap dicegah.
        $mode = $allowBaseMode
            ? $this->resolveCurrencyMode($request->input('currency_mode'))
            : self::CURRENCY_MODE_ORIGINAL;

        $this->assertSingleCurrencyUnlessBase($mode, $query, $context);
    }

    /**
     * Get base search columns for customer invoice reports.
     *
     * @return array<int, string>
     */
    protected function getBaseSearchColumns(): array
    {
        return [
            'ci.invoice_number',
            'c.name',
            'b.name',
        ];
    }

    /**
     * Get base sort aliases for customer invoice reports.
     *
     * @return array<string, string>
     */
    protected function getBaseSortAliases(): array
    {
        return [
            'customer_invoice_invoice_number' => 'invoice_number',
            'customer_invoice_invoice_date' => 'invoice_date',
            'customer_invoice_due_date' => 'due_date',
            'customer_invoice_status' => 'status',
            'customer_name' => 'customer_name',
            'branch_name' => 'branch_name',
        ];
    }

    /**
     * Get base plain sortable columns for customer invoice reports.
     *
     * @return array<int, string>
     */
    protected function getBasePlainSortableColumns(): array
    {
        return [
            'invoice_number',
            'invoice_date',
            'due_date',
            'status',
            'customer_name',
            'branch_name',
            'grand_total',
            'amount_received',
            'credit_note_amount',
            'down_payment_applied',
            'amount_due',
        ];
    }

    /**
     * Compile select columns, removing duplicates by alias.
     *
     * @param  array<int, string>  $columns
     */
    private function compileSelectColumns(array $columns): string
    {
        $seen = [];
        $filtered = [];
        foreach ($columns as $col) {
            if (preg_match('/ as ([a-zA-Z0-9_]+)/', $col, $m)) {
                $alias = $m[1];
                if (isset($seen[$alias])) {
                    continue;
                }
                $seen[$alias] = true;
            }
            $filtered[] = $col;
        }

        return implode(",\n                ", $filtered);
    }
}
