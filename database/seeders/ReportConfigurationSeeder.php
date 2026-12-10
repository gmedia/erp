<?php

namespace Database\Seeders;

use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

class ReportConfigurationSeeder extends Seeder
{
    /**
     * Definisi section bawaan v1.1.1. Dipakai untuk mendeteksi section yang
     * sudah diubah pengguna sebelum upgrade v1.2.1.
     *
     * Format: [name, sort_order, section_type, account_type_filter,
     *          account_sub_type_filter, formula]
     *
     * @var array<string, array<string, array{0: string, 1: int, 2: string, 3: ?string, 4: ?string, 5: ?string}>>
     */
    private const V111_BASELINE = [
        'balance_sheet' => [
            'assets_header' => ['ASET', 10, ReportSection::TYPE_HEADER, null, null, null],
            'current_assets' => ['Aset Lancar', 20, ReportSection::TYPE_DETAIL, 'asset', 'current_asset', null],
            'fixed_assets' => ['Aset Tetap', 30, ReportSection::TYPE_DETAIL, 'asset', 'fixed_asset', null],
            'other_assets' => ['Aset Lainnya', 40, ReportSection::TYPE_DETAIL, 'asset', 'other_asset', null],
            'total_assets' => ['TOTAL ASET', 50, ReportSection::TYPE_TOTAL, 'asset', null, null],
            'liabilities_header' => ['KEWAJIBAN', 60, ReportSection::TYPE_HEADER, null, null, null],
            'current_liabilities' => [
                'Kewajiban Lancar', 70, ReportSection::TYPE_DETAIL, 'liability', 'current_liability', null,
            ],
            'long_term_liabilities' => [
                'Kewajiban Jangka Panjang', 80, ReportSection::TYPE_DETAIL, 'liability', 'long_term_liability', null,
            ],
            'total_liabilities' => ['TOTAL KEWAJIBAN', 90, ReportSection::TYPE_TOTAL, 'liability', null, null],
            'equity_header' => ['EKUITAS', 100, ReportSection::TYPE_HEADER, null, null, null],
            'paid_in_capital' => [
                'Paid-in Capital', 110, ReportSection::TYPE_DETAIL, 'equity', 'paid_in_capital', null,
            ],
            'retained_earnings' => [
                'Laba Ditahan', 120, ReportSection::TYPE_DETAIL, 'equity', 'retained_earnings', null,
            ],
            'current_year_earnings' => [
                'Laba Bersih Tahun Berjalan', 130, ReportSection::TYPE_DETAIL, null, null, '{revenue} - {expense}',
            ],
            'total_equity' => ['TOTAL EKUITAS', 140, ReportSection::TYPE_TOTAL, 'equity', null, null],
            'total_liab_equity' => [
                'TOTAL KEWAJIBAN + EKUITAS', 150, ReportSection::TYPE_TOTAL, null, null,
                '{total_liabilities} + {total_equity}',
            ],
        ],
        'income_statement' => [
            'revenue_header' => ['PENDAPATAN', 10, ReportSection::TYPE_HEADER, null, null, null],
            'operating_revenue' => [
                'Pendapatan Operasional', 20, ReportSection::TYPE_DETAIL, 'revenue', 'operating_revenue', null,
            ],
            'non_operating_revenue' => [
                'Pendapatan Lain-lain', 30, ReportSection::TYPE_DETAIL, 'revenue', 'non_operating_revenue', null,
            ],
            'total_revenue' => ['TOTAL PENDAPATAN', 40, ReportSection::TYPE_SUBTOTAL, 'revenue', null, null],
            'cogs_header' => ['HARGA POKOK PENJUALAN', 50, ReportSection::TYPE_HEADER, null, null, null],
            'cost_of_goods_sold' => [
                'Harga Pokok Penjualan', 60, ReportSection::TYPE_DETAIL, 'expense', 'cost_of_goods_sold', null,
            ],
            'gross_profit' => [
                'LABA KOTOR', 70, ReportSection::TYPE_SUBTOTAL, null, null, '{total_revenue} - {cost_of_goods_sold}',
            ],
            'operating_expense_header' => ['BEBAN OPERASIONAL', 80, ReportSection::TYPE_HEADER, null, null, null],
            'operating_expense' => [
                'Beban Operasional', 90, ReportSection::TYPE_DETAIL, 'expense', 'operating_expense', null,
            ],
            'depreciation_expense' => [
                'Beban Penyusutan', 100, ReportSection::TYPE_DETAIL, 'expense', 'depreciation_expense', null,
            ],
            'operating_income' => [
                'LABA OPERASIONAL', 110, ReportSection::TYPE_SUBTOTAL, null, null,
                '{gross_profit} - {operating_expense} - {depreciation_expense}',
            ],
            'non_operating_expense_header' => ['BEBAN LAIN-LAIN', 120, ReportSection::TYPE_HEADER, null, null, null],
            'non_operating_expense' => [
                'Beban Lain-lain', 130, ReportSection::TYPE_DETAIL, 'expense', 'non_operating_expense', null,
            ],
            'income_before_tax' => [
                'LABA SEBELUM PAJAK', 140, ReportSection::TYPE_SUBTOTAL, null, null,
                '{operating_income} - {non_operating_expense}',
            ],
            'tax_expense' => ['Beban Pajak', 150, ReportSection::TYPE_DETAIL, 'expense', 'tax_expense', null],
            'net_income' => [
                'LABA BERSIH', 160, ReportSection::TYPE_TOTAL, null, null, '{income_before_tax} - {tax_expense}',
            ],
        ],
        'cash_flow' => [
            'operating_header' => ['CASH RECEIPTS AND PAYMENTS', 10, ReportSection::TYPE_HEADER, null, null, null],
            'cash_inflow' => ['Total Cash Inflow', 20, ReportSection::TYPE_SUBTOTAL, null, null, null],
            'cash_outflow' => ['Total Cash Outflow', 30, ReportSection::TYPE_SUBTOTAL, null, null, null],
            'net_change' => [
                'NET INCREASE/DECREASE IN CASH', 40, ReportSection::TYPE_TOTAL, null, null,
                '{cash_inflow} - {cash_outflow}',
            ],
        ],
        'trial_balance' => [
            'all_accounts' => ['Semua Akun', 10, ReportSection::TYPE_DETAIL, null, null, null],
            'total_debit_credit' => ['TOTAL', 20, ReportSection::TYPE_TOTAL, null, null, null],
        ],
    ];

    public function run(): void
    {
        $this->seedBalanceSheet(false);
        $this->seedIncomeStatement(false);
        $this->seedCashFlow(false);
        $this->seedTrialBalance(false);
    }

    /**
     * Jalur upgrade: tidak pernah menghapus section dan tidak menimpa section
     * bawaan yang sudah diubah pengguna. Dipakai oleh migrasi account_codes.
     */
    public function syncForUpgrade(): void
    {
        $this->seedBalanceSheet(true);
        $this->seedIncomeStatement(true);
        $this->seedCashFlow(true);
        $this->seedTrialBalance(true);
    }

    private function seedBalanceSheet(bool $upgrade): void
    {
        $config = $this->upsertConfiguration('balance_sheet', [
            'name' => 'Balance Sheet',
            'description' => 'Posisi keuangan perusahaan pada titik waktu tertentu (Aset = Liabilitas + Ekuitas).',
            'report_type' => ReportConfiguration::TYPE_BALANCE_SHEET,
            'is_active' => true,
        ], $upgrade);

        $sections = [
            ['assets_header', 'ASET', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['current_assets', 'Aset Lancar', ReportSection::TYPE_DETAIL, 'asset', 'current_asset', null, null, null],
            ['fixed_assets', 'Aset Tetap', ReportSection::TYPE_DETAIL, 'asset', 'non_current_asset', null, null, null],
            ['other_assets', 'Aset Lainnya', ReportSection::TYPE_DETAIL, 'asset', 'other_asset', null, null, null],
            ['total_assets', 'TOTAL ASET', ReportSection::TYPE_TOTAL, 'asset', null, null, null, null],

            ['liabilities_header', 'KEWAJIBAN', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['current_liabilities', 'Kewajiban Lancar', ReportSection::TYPE_DETAIL, 'liability', 'current_liability', null, null, null],
            ['long_term_liabilities', 'Kewajiban Jangka Panjang', ReportSection::TYPE_DETAIL, 'liability', 'long_term_liability', null, null, null],
            ['total_liabilities', 'TOTAL KEWAJIBAN', ReportSection::TYPE_TOTAL, 'liability', null, null, null, null],

            ['equity_header', 'EKUITAS', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['paid_in_capital', 'Paid-in Capital', ReportSection::TYPE_DETAIL, 'equity', null, null, null, ['31000']],
            ['retained_earnings', 'Laba Ditahan', ReportSection::TYPE_DETAIL, 'equity', null, null, null, ['32000']],
            ['current_year_earnings', 'Laba Bersih Tahun Berjalan', ReportSection::TYPE_DETAIL, null, null, null, null, null],
            ['total_equity', 'TOTAL EKUITAS', ReportSection::TYPE_TOTAL, 'equity', null, null, null, null],

            ['total_liab_equity', 'TOTAL KEWAJIBAN + EKUITAS', ReportSection::TYPE_TOTAL, null, null, null, '{total_liabilities} + {total_equity}', null],

            // Ekuitas konsolidasi (T4D-PR1, #1069). Elemen ke-9 = sort_order eksplisit agar
            // section yang sudah ada mempertahankan urutannya (sisip di antara 130 dan 140).
            ['translation_reserve', 'Selisih Kurs Penjabaran (CTA)', ReportSection::TYPE_DETAIL, 'equity', null, null, null, ['33000'], 132],
            ['non_controlling_interest', 'Kepentingan Non-Pengendali', ReportSection::TYPE_DETAIL, 'equity', null, null, null, ['34000'], 134],
        ];

        $this->seedSections($config, $sections, 'balance_sheet', $upgrade);
    }

    private function seedIncomeStatement(bool $upgrade): void
    {
        $config = $this->upsertConfiguration('income_statement', [
            'name' => 'Income Statement',
            'description' => 'Kinerja keuangan selama periode tertentu (Pendapatan - Beban = Laba/Rugi).',
            'report_type' => ReportConfiguration::TYPE_INCOME_STATEMENT,
            'is_active' => true,
        ], $upgrade);

        $sections = [
            ['revenue_header', 'PENDAPATAN', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['operating_revenue', 'Pendapatan Operasional', ReportSection::TYPE_DETAIL, 'revenue', null, null, null, ['41000', '41200', '41900', '41950', '41300']],
            ['non_operating_revenue', 'Pendapatan Lain-lain', ReportSection::TYPE_DETAIL, 'revenue', null, null, null, ['41800', '41850']],
            ['total_revenue', 'TOTAL PENDAPATAN', ReportSection::TYPE_SUBTOTAL, 'revenue', null, null, null, null],

            ['cogs_header', 'HARGA POKOK PENJUALAN', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['cost_of_goods_sold', 'Harga Pokok Penjualan', ReportSection::TYPE_DETAIL, 'expense', null, null, null, ['51000', '51100', '51200', '51900', '51950', '51300']],
            ['gross_profit', 'LABA KOTOR', ReportSection::TYPE_SUBTOTAL, null, null, null, '{total_revenue} - {cost_of_goods_sold}', null],

            ['operating_expense_header', 'BEBAN OPERASIONAL', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['operating_expense', 'Beban Operasional', ReportSection::TYPE_DETAIL, 'expense', null, null, null, ['52000', '52100', '52110', '52120', '52130', '52210']],
            ['depreciation_expense', 'Beban Penyusutan', ReportSection::TYPE_DETAIL, 'expense', null, null, null, ['53000']],
            ['operating_income', 'LABA OPERASIONAL', ReportSection::TYPE_SUBTOTAL, null, null, null, '{gross_profit} - {operating_expense} - {depreciation_expense}', null],

            ['non_operating_expense_header', 'BEBAN LAIN-LAIN', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['non_operating_expense', 'Beban Lain-lain', ReportSection::TYPE_DETAIL, 'expense', null, null, null, ['53100', '52220']],
            ['income_before_tax', 'LABA SEBELUM PAJAK', ReportSection::TYPE_SUBTOTAL, null, null, null, '{operating_income} - {non_operating_expense}', null],

            ['tax_expense', 'Beban Pajak', ReportSection::TYPE_DETAIL, null, null, null, null, null],
            ['net_income', 'LABA BERSIH', ReportSection::TYPE_TOTAL, null, null, null, null, null],
        ];

        $this->seedSections($config, $sections, 'income_statement', $upgrade);
    }

    private function seedCashFlow(bool $upgrade): void
    {
        $config = $this->upsertConfiguration('cash_flow', [
            'name' => 'Cash Flow Statement',
            'description' => 'Cash receipts and payments for the period (direct method).',
            'report_type' => ReportConfiguration::TYPE_CASH_FLOW,
            'is_active' => true,
        ], $upgrade);

        $sections = [
            ['operating_header', 'CASH RECEIPTS AND PAYMENTS', ReportSection::TYPE_HEADER, null, null, null, null, null],
            ['cash_inflow', 'Total Cash Inflow', ReportSection::TYPE_SUBTOTAL, null, null, null, null, null],
            ['cash_outflow', 'Total Cash Outflow', ReportSection::TYPE_SUBTOTAL, null, null, null, null, null],
            ['net_change', 'NET INCREASE/DECREASE IN CASH', ReportSection::TYPE_TOTAL, null, null, null, '{cash_inflow} - {cash_outflow}', null],
        ];

        $this->seedSections($config, $sections, 'cash_flow', $upgrade);
    }

    private function seedTrialBalance(bool $upgrade): void
    {
        $config = $this->upsertConfiguration('trial_balance', [
            'name' => 'Trial Balance',
            'description' => 'Saldo semua akun untuk memastikan total debit = total kredit.',
            'report_type' => ReportConfiguration::TYPE_TRIAL_BALANCE,
            'is_active' => true,
        ], $upgrade);

        // Kedua section tanpa filter akun dan tanpa formula mengambil nilai dari
        // total trial balance (debit net) yang dipasok ReportController, dikunci
        // berdasarkan kode section. Tidak ada formula agar tidak tergantung urutan.
        $sections = [
            ['all_accounts', 'Semua Akun', ReportSection::TYPE_DETAIL, null, null, null, null, null],
            ['total_debit_credit', 'TOTAL', ReportSection::TYPE_TOTAL, null, null, null, null, null],
        ];

        $this->seedSections($config, $sections, 'trial_balance', $upgrade);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upsertConfiguration(string $code, array $attributes, bool $upgrade): ReportConfiguration
    {
        if ($upgrade) {
            return ReportConfiguration::firstOrCreate(['code' => $code], $attributes);
        }

        return ReportConfiguration::updateOrCreate(['code' => $code], $attributes);
    }

    /**
     * @param  array<int, array{
     *     0: string, 1: string, 2: string, 3: ?string, 4: ?string, 5: ?string,
     *     6: ?string, 7: ?array<int, string>, 8?: int
     * }>  $sections
     */
    private function seedSections(
        ReportConfiguration $config,
        array $sections,
        string $configCode,
        bool $upgrade
    ): void {
        if (! $upgrade) {
            $codes = array_column($sections, 0);

            ReportSection::query()
                ->where('report_configuration_id', $config->id)
                ->whereNotIn('code', $codes)
                ->delete();
        }

        foreach ($sections as $order => $section) {
            [$code, $name, $type, $accountType, $subType, $sign, $formula, $accountCodes] = $section;

            $attributes = [
                'name' => $name,
                'sort_order' => $section[8] ?? ($order + 1) * 10,
                'section_type' => $type,
                'account_type_filter' => $accountType,
                'account_sub_type_filter' => $subType,
                'account_codes' => $accountCodes,
                'sign_convention' => $sign ?? ReportSection::SIGN_NORMAL,
                'formula' => $formula,
                'is_active' => true,
            ];

            if ($upgrade) {
                $this->upgradeSection($config, $configCode, $code, $attributes);

                continue;
            }

            ReportSection::updateOrCreate(
                [
                    'report_configuration_id' => $config->id,
                    'code' => $code,
                ],
                $attributes
            );
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function upgradeSection(
        ReportConfiguration $config,
        string $configCode,
        string $code,
        array $attributes
    ): void {
        $section = ReportSection::query()
            ->where('report_configuration_id', $config->id)
            ->where('code', $code)
            ->first();

        if ($section === null) {
            ReportSection::create(array_merge([
                'report_configuration_id' => $config->id,
                'code' => $code,
            ], $attributes));

            return;
        }

        $baseline = self::V111_BASELINE[$configCode][$code] ?? null;

        if ($baseline !== null && $this->matchesV111Baseline($section, $baseline)) {
            $section->update($attributes);

            return;
        }

        // Section bawaan sudah diubah pengguna (atau tidak dikenal): jangan timpa.
        if ($section->account_codes === null) {
            $section->account_codes = $attributes['account_codes'];
            $section->save();
        }

        Log::warning(
            "Konfigurasi Laporan [{$configCode}]: section [{$code}] sudah diubah pengguna, "
            . 'definisi bawaan tidak ditimpa. Sesuaikan kartu ringkasan laporan secara manual.'
        );
    }

    /**
     * @param  array{0: string, 1: int, 2: string, 3: ?string, 4: ?string, 5: ?string}  $baseline
     */
    private function matchesV111Baseline(ReportSection $section, array $baseline): bool
    {
        [$name, $sortOrder, $type, $accountType, $subType, $formula] = $baseline;

        return $section->name === $name
            && $section->sort_order === $sortOrder
            && $section->section_type === $type
            && $section->account_type_filter === $accountType
            && $section->account_sub_type_filter === $subType
            && $section->sign_convention === ReportSection::SIGN_NORMAL
            && $section->formula === $formula
            && $section->parent_id === null
            && $section->is_active === true;
    }
}
