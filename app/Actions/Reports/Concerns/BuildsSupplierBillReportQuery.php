<?php

namespace App\Actions\Reports\Concerns;

use App\Actions\Concerns\AssertsSingleCurrency;
use App\Actions\Concerns\ResolvesReportCurrencyMode;
use App\Models\SupplierBill;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Http\FormRequest;

trait BuildsSupplierBillReportQuery
{
    use AssertsSingleCurrency;
    use HandlesReportQuery;
    use ResolvesReportCurrencyMode;

    /**
     * @param  int|null  $companyId  perusahaan aktif; null = tanpa batasan
     * @param  array<int, string>  $extraSelectColumns
     * @param  array<string, string>  $extraCasts
     * @param  array<int, mixed>  $extraSelectBindings
     */
    protected function buildBaseSupplierBillQuery(
        ?int $companyId,
        array $extraSelectColumns = [],
        array $extraCasts = [],
        array $extraSelectBindings = [],
        array $statuses = ['confirmed', 'partially_paid', 'overdue'],
        ?string $amountDueSql = null,
        ?string $grandTotalSql = null,
        ?string $amountPaidSql = null,
    ): Builder {
        $baseSelectColumns = [
            'sb.id',
            'sb.bill_number',
            'sb.bill_date',
            'sb.due_date',
            $grandTotalSql !== null ? $grandTotalSql . ' as grand_total' : 'sb.grand_total',
            $amountPaidSql !== null ? $amountPaidSql . ' as amount_paid' : 'sb.amount_paid',
            $amountDueSql !== null ? $amountDueSql . ' as amount_due' : 'sb.amount_due',
            'sb.status',
            'sb.currency',
            's.id as supplier_id',
            's.name as supplier_name',
            'b.id as branch_id',
            'b.name as branch_name',
        ];

        $allSelectColumns = array_merge($baseSelectColumns, $extraSelectColumns);

        $baseCasts = [
            'grand_total' => 'decimal:2',
            'amount_paid' => 'decimal:2',
            'amount_due' => 'decimal:2',
            'bill_date' => 'date',
            'due_date' => 'date',
        ];

        $allCasts = array_merge($baseCasts, $extraCasts);

        $query = SupplierBill::query()
            ->from('supplier_bills as sb')
            ->join('suppliers as s', 'sb.supplier_id', '=', 's.id')
            ->join('branches as b', 'sb.branch_id', '=', 'b.id')
            ->selectRaw(implode(",\n                ", $allSelectColumns), $extraSelectBindings)
            ->whereIn('sb.status', $statuses)
            ->withCasts($allCasts);

        CompanyQueryScope::applyColumn($query, 'sb.company_id', $companyId);

        return $query;
    }

    protected function applySupplierBillFilters(FormRequest $request, Builder $query): void
    {
        $this->applyIntegerFilter($request, $query, 'supplier_id', 'sb.supplier_id');
        $this->applyIntegerFilter($request, $query, 'branch_id', 'sb.branch_id');
        $this->applyStringFilter($request, $query, 'status', 'sb.status');
        $this->applySearchFilter($request, $query, ['sb.bill_number', 's.name', 'b.name']);
    }

    /**
     * @param  int|null  $companyId  perusahaan aktif; null = tanpa batasan
     * @param  bool  $allowBaseMode  hanya true bila report menskalakan seluruh kolom ke base IDR
     */
    protected function guardSupplierBillCurrency(
        FormRequest $request,
        ?int $companyId,
        string $context,
        bool $allowBaseMode = false,
    ): void {
        $query = SupplierBill::query()
            ->getQuery()
            ->from('supplier_bills')
            ->whereIn('status', ['confirmed', 'partially_paid', 'overdue']);

        // Mata uang dokumen perusahaan lain tidak boleh memblokir laporan ini.
        CompanyQueryScope::applyColumn($query, 'supplier_bills.company_id', $companyId);

        if (($supplierId = $request->integer('supplier_id')) > 0) {
            $query->where('supplier_id', $supplierId);
        }

        if (($branchId = $request->integer('branch_id')) > 0) {
            $query->where('branch_id', $branchId);
        }

        if (($status = $request->string('status')->toString()) !== '') {
            $query->where('status', $status);
        }

        // Mode base hanya sah bila report menskalakan semua kolom ke IDR; selain itu tetap dicegah.
        $mode = $allowBaseMode
            ? $this->resolveCurrencyMode($request->input('currency_mode'))
            : self::CURRENCY_MODE_ORIGINAL;

        $this->assertSingleCurrencyUnlessBase($mode, $query, $context);
    }

    /**
     * @param  array<string, string>  $extraSortMap
     */
    protected function applySupplierBillSorting(
        FormRequest $request,
        Builder $query,
        string $defaultSort = 'due_date',
        string $defaultDirection = 'asc',
        array $extraSortMap = []
    ): void {
        $baseSortMap = [
            'supplier_name' => 's.name',
            'branch_name' => 'b.name',
            'bill_number' => 'sb.bill_number',
            'bill_date' => 'sb.bill_date',
            'due_date' => 'sb.due_date',
            'grand_total' => 'sb.grand_total',
            'amount_due' => 'sb.amount_due',
            'status' => 'sb.status',
        ];

        $sortMap = array_merge($baseSortMap, $extraSortMap);

        // Defense-in-depth (#1181): kolom urut hanya dari allowlist eksplisit; nilai asing jatuh ke default.
        // `sort_by` yang lolos FormRequest tetapi tidak dipetakan (mis. alias hitung) diurutkan lewat default.
        $sortBy = $request->string('sort_by', $defaultSort)->toString();
        $resolvedSort = $sortMap[$sortBy] ?? $sortMap[$defaultSort] ?? 'sb.due_date';
        $sortDirection = strtolower($request->string('sort_direction', $defaultDirection)->toString()) === 'desc' ? 'desc' : 'asc';
        $query->orderBy($resolvedSort, $sortDirection);
    }
}
