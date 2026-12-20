<?php

namespace App\Services\Operations;

use InvalidArgumentException;
use LogicException;

/**
 * Katalog preset COA industri murni (tanpa akses database dan tanpa jurnal saldo awal).
 *
 * Struktur dasar mengikuti CoaSeeder (kode, tipe, saldo normal) dengan tambahan akun daun
 * industri yang selalu menggantung di bawah akun grup — tidak pernah di bawah akun daun.
 */
final class CoaIndustryPresetCatalog
{
    /** @var list<string> */
    public const SUPPORTED_INDUSTRIES = ['general', 'trading', 'services', 'manufacturing'];

    /** @var list<string> */
    public const GROUP_PARENT_CODES = [
        '10000',
        '11000',
        '12000',
        '20000',
        '21000',
        '22000',
        '30000',
        '40000',
        '50000',
        '51400',
        '70000',
        '80000',
    ];

    /** @var list<string> */
    private const INDUSTRY_PARENT_CODES = [
        '11000',
        '12000',
        '21000',
        '30000',
        '40000',
        '50000',
        '51400',
    ];

    /** @var array<string, string> */
    private const INDUSTRY_LABELS = [
        'general' => 'General',
        'trading' => 'Trading',
        'services' => 'Services',
        'manufacturing' => 'Manufacturing',
    ];

    /**
     * Pohon COA lengkap untuk industri yang diminta (base + tambahan industri).
     *
     * @return list<array<string, mixed>>
     */
    public static function forIndustry(string $industry): array
    {
        $additions = self::industryAdditions($industry);

        return self::attachAdditions(self::baseTree(), $additions);
    }

    public static function industryLabel(string $industry): string
    {
        if (! array_key_exists($industry, self::INDUSTRY_LABELS)) {
            throw new InvalidArgumentException("Industri tidak didukung: {$industry}.");
        }

        return self::INDUSTRY_LABELS[$industry];
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, list<array<string, mixed>>>  $additions
     * @return list<array<string, mixed>>
     */
    private static function attachAdditions(array $nodes, array $additions): array
    {
        foreach ($nodes as $index => $node) {
            $code = (string) $node['code'];
            $children = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];

            if (isset($additions[$code])) {
                if (! in_array($code, self::INDUSTRY_PARENT_CODES, true)) {
                    throw new LogicException("Akun industri tidak boleh ditempel ke akun non-grup: {$code}.");
                }

                $children = [...$children, ...$additions[$code]];
            }

            if ($children !== []) {
                /** @var list<array<string, mixed>> $children */
                $nodes[$index]['children'] = self::attachAdditions($children, $additions);
            }
        }

        return $nodes;
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private static function industryAdditions(string $industry): array
    {
        if (! in_array($industry, self::SUPPORTED_INDUSTRIES, true)) {
            throw new InvalidArgumentException("Industri tidak didukung: {$industry}.");
        }

        return match ($industry) {
            'trading' => [
                '40000' => [
                    self::leaf('41500', 'Sales Returns & Allowances', 'revenue', 'debit', 2),
                    self::leaf('41510', 'Sales Discounts', 'revenue', 'debit', 2),
                ],
                '50000' => [
                    self::leaf('52400', 'Freight-Out & Distribution Expense', 'expense', 'debit', 2),
                    self::leaf('52410', 'Warehousing & Order Fulfillment Expense', 'expense', 'debit', 2),
                ],
            ],
            'services' => [
                '11000' => [
                    self::leaf('11420', 'Unbilled Service WIP', 'asset', 'debit', 3, 'current_asset', false),
                ],
                '40000' => [
                    self::leaf('41400', 'Consulting & Service Revenue', 'revenue', 'credit', 2),
                    self::leaf('41410', 'Maintenance & Support Revenue', 'revenue', 'credit', 2),
                ],
                '50000' => [
                    self::leaf('52420', 'Subcontractor Direct Cost', 'expense', 'debit', 2),
                ],
            ],
            'manufacturing' => [
                '11000' => [
                    self::leaf('11330', 'Raw Materials Inventory', 'asset', 'debit', 3, 'current_asset'),
                    self::leaf('11340', 'Indirect Materials & Factory Supplies', 'asset', 'debit', 3, 'current_asset'),
                ],
                '50000' => [
                    self::leaf('52140', 'Direct Labor Expense', 'expense', 'debit', 2),
                    self::leaf('52440', 'Factory Utilities & Maintenance Expense', 'expense', 'debit', 2),
                ],
                '51400' => [
                    self::leaf('51440', 'Scrap & Rework Variance', 'expense', 'debit', 3, null, false),
                ],
            ],
            default => [],
        };
    }

    /**
     * @return array{code: string, name: string, type: string, sub_type: ?string, normal_balance: string, level: int, is_cash_flow: bool}
     */
    private static function leaf(
        string $code,
        string $name,
        string $type,
        string $normalBalance,
        int $level,
        ?string $subType = null,
        bool $isCashFlow = false,
    ): array {
        return [
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'sub_type' => $subType,
            'normal_balance' => $normalBalance,
            'level' => $level,
            'is_cash_flow' => $isCashFlow,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function baseTree(): array
    {
        return [
            [
                'code' => '10000',
                'name' => 'Assets',
                'type' => 'asset',
                'normal_balance' => 'debit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '11000',
                        'name' => 'Current Assets',
                        'type' => 'asset',
                        'sub_type' => 'current_asset',
                        'normal_balance' => 'debit',
                        'level' => 2,
                        'children' => [
                            self::leaf('11110', 'Cash in Banks', 'asset', 'debit', 3, 'current_asset', true),
                            self::leaf('11120', 'Petty Cash', 'asset', 'debit', 3, 'current_asset', true),
                            self::leaf('11130', 'Payment Gateway Clearing', 'asset', 'debit', 3, 'current_asset', true),
                            self::leaf('11140', 'Cash on Hand - POS Register', 'asset', 'debit', 3, 'current_asset', true),
                            self::leaf('11150', 'Post-Dated Checks Receivable', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11200', 'Accounts Receivable', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf(code: '11300', name: 'Inventory', type: 'asset', normalBalance: 'debit', level: 3, subType: 'current_asset'),
                            self::leaf('11310', 'Inventory in Transit', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11320', 'Work in Process Inventory', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11350', 'Employee Cash Advance', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11400', 'VAT Input Receivable', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11410', 'Unbilled Project Revenue', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11500', 'Prepaid Income Tax Article 23', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('11900', 'Intercompany Receivable', 'asset', 'debit', 3, 'current_asset'),
                            self::leaf('1999-IBC', 'Inter-Branch Clearing', 'asset', 'debit', 3, 'current_asset'),
                        ],
                    ],
                    [
                        'code' => '12000',
                        'name' => 'Non-Current Assets',
                        'type' => 'asset',
                        'sub_type' => 'non_current_asset',
                        'normal_balance' => 'debit',
                        'level' => 2,
                        'children' => [
                            self::leaf('12100', 'Equipment', 'asset', 'debit', 3, 'non_current_asset'),
                            self::leaf('12200', 'Accumulated Depreciation - Equipment', 'asset', 'credit', 3, 'non_current_asset'),
                            self::leaf('12500', 'Right-of-Use Asset', 'asset', 'debit', 3, 'non_current_asset'),
                            self::leaf('12510', 'Accumulated Depreciation - ROU Asset', 'asset', 'credit', 3, 'non_current_asset'),
                        ],
                    ],
                ],
            ],
            [
                'code' => '20000',
                'name' => 'Liabilities',
                'type' => 'liability',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '21000',
                        'name' => 'Current Liabilities',
                        'type' => 'liability',
                        'sub_type' => 'current_liability',
                        'normal_balance' => 'credit',
                        'level' => 2,
                        'children' => [
                            self::leaf('21100', 'Accounts Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21150', 'Goods Received Not Invoiced (GR/IR)', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21160', 'POS Inventory Shortage Clearing', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21170', 'Post-Dated Checks Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21210', 'Payroll Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21220', 'PPh 21 Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21230', 'BPJS Kesehatan Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21240', 'BPJS Ketenagakerjaan Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf(code: '21250', name: 'Expense Reimbursement Payable', type: 'liability', normalBalance: 'credit', level: 3, subType: 'current_liability'),
                            self::leaf('21300', 'VAT Output Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21310', 'Deferred Subscription Revenue', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21400', 'Income Tax Article 23 Payable', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21450', 'Lease Payment Clearing / Accrued Rent', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21460', 'Lease Restoration Provision', 'liability', 'credit', 3, 'current_liability'),
                            self::leaf('21900', 'Intercompany Payable', 'liability', 'credit', 3, 'current_liability'),
                        ],
                    ],
                    [
                        'code' => '22000',
                        'name' => 'Non-Current Liabilities',
                        'type' => 'liability',
                        'sub_type' => 'non_current_liability',
                        'normal_balance' => 'credit',
                        'level' => 2,
                        'children' => [
                            self::leaf('22500', 'Lease Liability', 'liability', 'credit', 3, 'non_current_liability'),
                        ],
                    ],
                ],
            ],
            [
                'code' => '30000',
                'name' => 'Equity',
                'type' => 'equity',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    self::leaf('31000', 'Owner Capital', 'equity', 'credit', 2),
                    self::leaf('32000', 'Retained Earnings', 'equity', 'credit', 2),
                    self::leaf('33000', 'Translation Reserve (CTA)', 'equity', 'credit', 2),
                    self::leaf('34000', 'Non-Controlling Interest (NCI)', 'equity', 'credit', 2),
                    self::leaf('39900', 'Opening Balance Clearing', 'equity', 'credit', 2),
                ],
            ],
            [
                'code' => '40000',
                'name' => 'Revenue',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    self::leaf('41000', 'Sales Revenue', 'revenue', 'credit', 2),
                    self::leaf('41200', 'Subscription & Recurring Revenue', 'revenue', 'credit', 2),
                    self::leaf('41300', 'Project & Service Revenue', 'revenue', 'credit', 2),
                    self::leaf('41800', 'Gain on Asset Disposal', 'revenue', 'credit', 2),
                    self::leaf('41850', 'POS Cash Overage & Rounding Gain', 'revenue', 'credit', 2),
                    self::leaf('41900', 'Sales Discount', 'revenue', 'debit', 2),
                    self::leaf('41950', 'Intercompany Revenue', 'revenue', 'credit', 2),
                ],
            ],
            [
                'code' => '50000',
                'name' => 'Expense',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 1,
                'children' => [
                    self::leaf('51000', 'Cost of Goods Sold', 'expense', 'debit', 2),
                    self::leaf('51100', 'Manufacturing Overhead Applied', 'expense', 'debit', 2),
                    self::leaf('51200', 'Production Cost Variance', 'expense', 'debit', 2),
                    self::leaf('51300', 'Project Direct Cost', 'expense', 'debit', 2),
                    [
                        'code' => '51400',
                        'name' => 'Production Cost Variance Breakdown',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 2,
                        'children' => [
                            self::leaf('51410', 'Material Cost Variance', 'expense', 'debit', 3),
                            self::leaf('51420', 'Labor Cost Variance', 'expense', 'debit', 3),
                            self::leaf('51430', 'Overhead Cost Variance', 'expense', 'debit', 3),
                        ],
                    ],
                    self::leaf('51900', 'Purchase Discount', 'expense', 'credit', 2),
                    self::leaf('51950', 'Intercompany Expense', 'expense', 'debit', 2),
                    self::leaf('52000', 'General & Admin Expense', 'expense', 'debit', 2),
                    self::leaf('52100', 'Salaries & Wages Expense', 'expense', 'debit', 2),
                    self::leaf('52110', 'Allowances & Overtime Expense', 'expense', 'debit', 2),
                    self::leaf('52120', 'Employer BPJS Expense', 'expense', 'debit', 2),
                    self::leaf('52130', 'THR & Bonus Expense', 'expense', 'debit', 2),
                    self::leaf('52210', 'Payment Gateway & Merchant Fee Expense', 'expense', 'debit', 2),
                    self::leaf('52220', 'POS Cash Shortage & Rounding Loss', 'expense', 'debit', 2),
                    self::leaf('52300', 'Lease Interest Expense', 'expense', 'debit', 2),
                    self::leaf('52310', 'Right-of-Use Depreciation Expense', 'expense', 'debit', 2),
                    self::leaf('52320', 'Lease Rent Expense', 'expense', 'debit', 2),
                    self::leaf('53000', 'Depreciation Expense', 'expense', 'debit', 3),
                    self::leaf('53100', 'Loss on Asset Disposal', 'expense', 'debit', 2),
                ],
            ],
            [
                'code' => '70000',
                'name' => 'Other Income',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    self::leaf('71100', 'Realized Foreign Exchange Gain', 'revenue', 'credit', 2),
                    self::leaf('71200', 'Unrealized Foreign Exchange Gain', 'revenue', 'credit', 2),
                ],
            ],
            [
                'code' => '80000',
                'name' => 'Other Expenses',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 1,
                'children' => [
                    self::leaf('81100', 'Realized Foreign Exchange Loss', 'expense', 'debit', 2),
                    self::leaf('81200', 'Unrealized Foreign Exchange Loss', 'expense', 'debit', 2),
                ],
            ],
        ];
    }
}
