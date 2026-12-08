<?php

namespace App\Services\Consolidation;

/**
 * Meratakan satu laporan konsolidasi (trial_balance / income_statement / balance_sheet) menjadi
 * tabel baris-kolom sederhana untuk ekspor CSV, XLSX, dan PDF (T4D-PR5, #1098). Nilai tetap string desimal.
 */
class ConsolidationStatementTable
{
    public const STATEMENTS = ['trial_balance', 'income_statement', 'balance_sheet'];

    /**
     * @param  array<string, mixed>  $report
     * @return array{title: string, headings: list<string>, rows: list<list<string>>}
     */
    public function build(array $report, string $statement): array
    {
        return match ($statement) {
            'income_statement' => $this->incomeStatement($report['income_statement']),
            'balance_sheet' => $this->balanceSheet($report['balance_sheet']),
            default => $this->trialBalance($report['trial_balance']),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{title: string, headings: list<string>, rows: list<list<string>>}
     */
    private function trialBalance(array $data): array
    {
        $rows = [];
        foreach ($data['rows'] as $row) {
            $rows[] = [$row['code'], $row['name'], $row['debit'], $row['credit']];
        }
        $rows[] = ['', 'Total', $data['total_debit'], $data['total_credit']];

        return ['title' => 'Consolidated Trial Balance', 'headings' => ['Code', 'Account', 'Debit', 'Credit'], 'rows' => $rows];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{title: string, headings: list<string>, rows: list<list<string>>}
     */
    private function incomeStatement(array $data): array
    {
        $rows = [['', 'Revenue', '']];
        foreach ($data['revenue'] as $line) {
            $rows[] = [$line['code'], $line['name'], $line['balance']];
        }
        $rows[] = ['', 'Total Revenue', $data['total_revenue']];
        $rows[] = ['', 'Expenses', ''];
        foreach ($data['expenses'] as $line) {
            $rows[] = [$line['code'], $line['name'], $line['balance']];
        }
        $rows[] = ['', 'Total Expenses', $data['total_expenses']];
        $rows[] = ['', 'Consolidated Net Income', $data['consolidated_net_income']];
        $rows[] = ['', 'Net Income Attributable to Owners of Parent', $data['net_income_attributable_to_owners']];
        $rows[] = ['', 'Net Income Attributable to NCI', $data['net_income_attributable_to_nci']];

        return ['title' => 'Consolidated Income Statement', 'headings' => ['Code', 'Account', 'Amount'], 'rows' => $rows];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{title: string, headings: list<string>, rows: list<list<string>>}
     */
    private function balanceSheet(array $data): array
    {
        $rows = [['', 'Assets', '']];
        foreach ($data['assets'] as $line) {
            $rows[] = [$line['code'], $line['name'], $line['balance']];
        }
        $rows[] = ['', 'Total Assets', $data['total_assets']];
        $rows[] = ['', 'Liabilities', ''];
        foreach ($data['liabilities'] as $line) {
            $rows[] = [$line['code'], $line['name'], $line['balance']];
        }
        $rows[] = ['', 'Total Liabilities', $data['total_liabilities']];
        $rows[] = ['', 'Equity', ''];
        foreach ($data['equity'] as $line) {
            $rows[] = [$line['code'], $line['name'], $line['balance']];
        }
        $rows[] = ['', 'Current Year Earnings (Owners of Parent)', $data['controlling_net_income']];
        $rows[] = ['', 'Total Controlling Equity', $data['controlling_equity']];
        $rows[] = [$data['non_controlling_interest']['code'], $data['non_controlling_interest']['name'], $data['non_controlling_interest']['balance']];
        $rows[] = ['', 'Total Equity and NCI', $data['total_equity_and_nci']];
        $rows[] = ['', 'Total Liabilities and Equity', $data['total_liabilities_and_equity']];

        return ['title' => 'Consolidated Balance Sheet', 'headings' => ['Code', 'Account', 'Amount'], 'rows' => $rows];
    }
}
