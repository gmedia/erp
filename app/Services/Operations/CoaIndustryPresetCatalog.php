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

    /** @var list<string> */
    private const ASSET_TREE_SPECS = [
        'group|10000||Assets|asset|debit|1',
        'group|11000|10000|Current Assets|asset|debit|2|current_asset',
        'leaf|11110|11000|Cash in Banks|asset|debit|3|current_asset|1',
        'leaf|11120|11000|Petty Cash|asset|debit|3|current_asset|1',
        'leaf|11130|11000|Payment Gateway Clearing|asset|debit|3|current_asset|1',
        'leaf|11140|11000|Cash on Hand - POS Register|asset|debit|3|current_asset|1',
        'leaf|11150|11000|Post-Dated Checks Receivable|asset|debit|3|current_asset|0',
        'leaf|11200|11000|Accounts Receivable|asset|debit|3|current_asset|0',
        'leaf|11300|11000|Inventory|asset|debit|3|current_asset|0',
        'leaf|11310|11000|Inventory in Transit|asset|debit|3|current_asset|0',
        'leaf|11320|11000|Work in Process Inventory|asset|debit|3|current_asset|0',
        'leaf|11350|11000|Employee Cash Advance|asset|debit|3|current_asset|0',
        'leaf|11400|11000|VAT Input Receivable|asset|debit|3|current_asset|0',
        'leaf|11410|11000|Unbilled Project Revenue|asset|debit|3|current_asset|0',
        'leaf|11500|11000|Prepaid Income Tax Article 23|asset|debit|3|current_asset|0',
        'leaf|11900|11000|Intercompany Receivable|asset|debit|3|current_asset|0',
        'leaf|1999-IBC|11000|Inter-Branch Clearing|asset|debit|3|current_asset|0',
        'group|12000|10000|Non-Current Assets|asset|debit|2|non_current_asset',
        'leaf|12100|12000|Equipment|asset|debit|3|non_current_asset|0',
        'leaf|12200|12000|Accumulated Depreciation - Equipment|asset|credit|3|non_current_asset|0',
        'leaf|12500|12000|Right-of-Use Asset|asset|debit|3|non_current_asset|0',
        'leaf|12510|12000|Accumulated Depreciation - ROU Asset|asset|credit|3|non_current_asset|0',
    ];

    /** @var list<string> */
    private const LIABILITY_TREE_SPECS = [
        'group|20000||Liabilities|liability|credit|1',
        'group|21000|20000|Current Liabilities|liability|credit|2|current_liability',
        'leaf|21100|21000|Accounts Payable|liability|credit|3|current_liability|0',
        'leaf|21150|21000|Goods Received Not Invoiced (GR/IR)|liability|credit|3|current_liability|0',
        'leaf|21160|21000|POS Inventory Shortage Clearing|liability|credit|3|current_liability|0',
        'leaf|21170|21000|Post-Dated Checks Payable|liability|credit|3|current_liability|0',
        'leaf|21210|21000|Payroll Payable|liability|credit|3|current_liability|0',
        'leaf|21220|21000|PPh 21 Payable|liability|credit|3|current_liability|0',
        'leaf|21230|21000|BPJS Kesehatan Payable|liability|credit|3|current_liability|0',
        'leaf|21240|21000|BPJS Ketenagakerjaan Payable|liability|credit|3|current_liability|0',
        'leaf|21250|21000|Expense Reimbursement Payable|liability|credit|3|current_liability|0',
        'leaf|21300|21000|VAT Output Payable|liability|credit|3|current_liability|0',
        'leaf|21310|21000|Deferred Subscription Revenue|liability|credit|3|current_liability|0',
        'leaf|21320|21000|Customer Down Payments|liability|credit|3|current_liability|0',
        'leaf|21400|21000|Income Tax Article 23 Payable|liability|credit|3|current_liability|0',
        'leaf|21450|21000|Lease Payment Clearing / Accrued Rent|liability|credit|3|current_liability|0',
        'leaf|21460|21000|Lease Restoration Provision|liability|credit|3|current_liability|0',
        'leaf|21900|21000|Intercompany Payable|liability|credit|3|current_liability|0',
        'group|22000|20000|Non-Current Liabilities|liability|credit|2|non_current_liability',
        'leaf|22500|22000|Lease Liability|liability|credit|3|non_current_liability|0',
    ];

    /** @var list<string> */
    private const EQUITY_TREE_SPECS = [
        'group|30000||Equity|equity|credit|1',
        'leaf|31000|30000|Owner Capital|equity|credit|2||0',
        'leaf|32000|30000|Retained Earnings|equity|credit|2||0',
        'leaf|33000|30000|Translation Reserve (CTA)|equity|credit|2||0',
        'leaf|34000|30000|Non-Controlling Interest (NCI)|equity|credit|2||0',
        'leaf|39900|30000|Opening Balance Clearing|equity|credit|2||0',
    ];

    /** @var list<string> */
    private const REVENUE_TREE_SPECS = [
        'group|40000||Revenue|revenue|credit|1',
        'leaf|41000|40000|Sales Revenue|revenue|credit|2||0',
        'leaf|41200|40000|Subscription & Recurring Revenue|revenue|credit|2||0',
        'leaf|41300|40000|Project & Service Revenue|revenue|credit|2||0',
        'leaf|41800|40000|Gain on Asset Disposal|revenue|credit|2||0',
        'leaf|41850|40000|POS Cash Overage & Rounding Gain|revenue|credit|2||0',
        'leaf|41900|40000|Sales Discount|revenue|debit|2||0',
        'leaf|41950|40000|Intercompany Revenue|revenue|credit|2||0',
    ];

    /** @var list<string> */
    private const EXPENSE_TREE_SPECS = [
        'group|50000||Expense|expense|debit|1',
        'leaf|51000|50000|Cost of Goods Sold|expense|debit|2||0',
        'leaf|51100|50000|Manufacturing Overhead Applied|expense|debit|2||0',
        'leaf|51200|50000|Production Cost Variance|expense|debit|2||0',
        'leaf|51300|50000|Project Direct Cost|expense|debit|2||0',
        'group|51400|50000|Production Cost Variance Breakdown|expense|debit|2',
        'leaf|51410|51400|Material Cost Variance|expense|debit|3||0',
        'leaf|51420|51400|Labor Cost Variance|expense|debit|3||0',
        'leaf|51430|51400|Overhead Cost Variance|expense|debit|3||0',
        'leaf|51900|50000|Purchase Discount|expense|credit|2||0',
        'leaf|51950|50000|Intercompany Expense|expense|debit|2||0',
        'leaf|52000|50000|General & Admin Expense|expense|debit|2||0',
        'leaf|52100|50000|Salaries & Wages Expense|expense|debit|2||0',
        'leaf|52110|50000|Allowances & Overtime Expense|expense|debit|2||0',
        'leaf|52120|50000|Employer BPJS Expense|expense|debit|2||0',
        'leaf|52130|50000|THR & Bonus Expense|expense|debit|2||0',
        'leaf|52210|50000|Payment Gateway & Merchant Fee Expense|expense|debit|2||0',
        'leaf|52220|50000|POS Cash Shortage & Rounding Loss|expense|debit|2||0',
        'leaf|52300|50000|Lease Interest Expense|expense|debit|2||0',
        'leaf|52310|50000|Right-of-Use Depreciation Expense|expense|debit|2||0',
        'leaf|52320|50000|Lease Rent Expense|expense|debit|2||0',
        'leaf|53000|50000|Depreciation Expense|expense|debit|3||0',
        'leaf|53100|50000|Loss on Asset Disposal|expense|debit|2||0',
    ];

    /** @var list<string> */
    private const OTHER_INCOME_TREE_SPECS = [
        'group|70000||Other Income|revenue|credit|1',
        'leaf|71100|70000|Realized Foreign Exchange Gain|revenue|credit|2||0',
        'leaf|71200|70000|Unrealized Foreign Exchange Gain|revenue|credit|2||0',
    ];

    /** @var list<string> */
    private const OTHER_EXPENSE_TREE_SPECS = [
        'group|80000||Other Expenses|expense|debit|1',
        'leaf|81100|80000|Realized Foreign Exchange Loss|expense|debit|2||0',
        'leaf|81200|80000|Unrealized Foreign Exchange Loss|expense|debit|2||0',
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
     * Kode akun daun struktur dasar. Banyak modul memposting jurnal otomatis ke akun-akun ini lewat kodenya, jadi akun
     * ini harus tetap akun daun.
     *
     * @return list<string>
     */
    public static function baseLeafCodes(): array
    {
        $codes = [];

        foreach (self::baseSpecs() as $spec) {
            [$kind, $code] = explode('|', $spec);

            if ($kind === 'leaf') {
                $codes[] = $code;
            }
        }

        return $codes;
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

        $specs = match ($industry) {
            'trading' => [
                'leaf|41500|40000|Sales Returns & Allowances|revenue|debit|2||0',
                'leaf|52400|50000|Freight-Out & Distribution Expense|expense|debit|2||0',
                'leaf|52410|50000|Warehousing & Order Fulfillment Expense|expense|debit|2||0',
            ],
            'services' => [
                'leaf|11420|11000|Unbilled Service WIP|asset|debit|3|current_asset|0',
                'leaf|41400|40000|Consulting & Service Revenue|revenue|credit|2||0',
                'leaf|41410|40000|Maintenance & Support Revenue|revenue|credit|2||0',
                'leaf|52420|50000|Subcontractor Direct Cost|expense|debit|2||0',
            ],
            'manufacturing' => [
                'leaf|11330|11000|Raw Materials Inventory|asset|debit|3|current_asset|0',
                'leaf|11340|11000|Indirect Materials & Factory Supplies|asset|debit|3|current_asset|0',
                'leaf|52140|50000|Direct Labor Expense|expense|debit|2||0',
                'leaf|52440|50000|Factory Utilities & Maintenance Expense|expense|debit|2||0',
                'leaf|51440|51400|Scrap & Rework Variance|expense|debit|3||0',
            ],
            default => [],
        };

        $additions = [];

        foreach ($specs as $spec) {
            $parts = array_pad(explode('|', $spec), 9, '');
            $additions[$parts[2]][] = self::parseLeafSpec($spec);
        }

        return $additions;
    }

    /**
     * @return array{
     *     code: string,
     *     name: string,
     *     type: string,
     *     sub_type: ?string,
     *     normal_balance: string,
     *     level: int,
     *     is_cash_flow: bool
     * }
     */
    private static function parseLeafSpec(string $spec): array
    {
        $parts = array_pad(explode('|', $spec), 9, '');

        return [
            'code' => $parts[1],
            'name' => $parts[3],
            'type' => $parts[4],
            'sub_type' => $parts[7] === '' ? null : $parts[7],
            'normal_balance' => $parts[5],
            'level' => (int) $parts[6],
            'is_cash_flow' => $parts[8] === '1',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseGroupSpec(string $spec): array
    {
        $parts = array_pad(explode('|', $spec), 8, '');
        $node = [
            'code' => $parts[1],
            'name' => $parts[3],
            'type' => $parts[4],
        ];

        if ($parts[7] !== '') {
            $node['sub_type'] = $parts[7];
        }

        $node['normal_balance'] = $parts[5];
        $node['level'] = (int) $parts[6];

        return $node;
    }

    /**
     * @param  list<string>  $specs
     * @return list<array<string, mixed>>
     */
    private static function buildTreeFromSpecs(array $specs): array
    {
        /** @var array<string, array<string, mixed>> $definitions */
        $definitions = [];
        /** @var array<string, list<string>> $childCodes */
        $childCodes = [];
        /** @var list<string> $roots */
        $roots = [];

        foreach ($specs as $spec) {
            $parts = array_pad(explode('|', $spec), 9, '');
            $kind = $parts[0];
            $code = $parts[1];
            $parent = $parts[2];

            if ($kind === 'group') {
                $definitions[$code] = self::parseGroupSpec($spec);
            } elseif ($kind === 'leaf') {
                $definitions[$code] = self::parseLeafSpec($spec);
            } else {
                throw new LogicException("Spesifikasi node COA tidak dikenal: {$spec}.");
            }

            if ($parent === '') {
                $roots[] = $code;
            } else {
                $childCodes[$parent][] = $code;
            }
        }

        $tree = [];

        foreach ($roots as $code) {
            $tree[] = self::materializeNode($code, $definitions, $childCodes);
        }

        return $tree;
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     * @param  array<string, list<string>>  $childCodes
     * @return array<string, mixed>
     */
    private static function materializeNode(string $code, array $definitions, array $childCodes): array
    {
        if (! isset($definitions[$code])) {
            throw new LogicException("Node COA tidak ditemukan: {$code}.");
        }

        $node = $definitions[$code];

        if (! isset($childCodes[$code])) {
            return $node;
        }

        $children = [];

        foreach ($childCodes[$code] as $childCode) {
            $children[] = self::materializeNode($childCode, $definitions, $childCodes);
        }

        $node['children'] = $children;

        return $node;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function baseTree(): array
    {
        return self::buildTreeFromSpecs(self::baseSpecs());
    }

    /**
     * @return list<string>
     */
    private static function baseSpecs(): array
    {
        return [
            ...self::ASSET_TREE_SPECS,
            ...self::LIABILITY_TREE_SPECS,
            ...self::EQUITY_TREE_SPECS,
            ...self::REVENUE_TREE_SPECS,
            ...self::EXPENSE_TREE_SPECS,
            ...self::OTHER_INCOME_TREE_SPECS,
            ...self::OTHER_EXPENSE_TREE_SPECS,
        ];
    }
}
