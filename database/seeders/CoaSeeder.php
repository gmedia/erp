<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\PostOpeningCapitalJournalAction;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\Setting;
use Illuminate\Database\Seeder;

class CoaSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $currentYear = (int) now()->year;

        // ==========================================
        // 2025 Data (Tahun historis awal - dibuat open untuk OPEN-CAP-2025, ditutup DemoPeriodClosingSeeder)
        // ==========================================
        // FY tahun lalu dibuat open agar transaksi demo bisa diposting lewat validasi
        // yang ada. Penutupannya dilakukan sekali di akhir seed oleh alur penutupan periode
        // aplikasi (ClosePeriodAction), bukan dengan membuka-tutup FY per seeder (#571).
        // Idempoten (#357): db:seed kedua tidak menambah FY/COA/akun, dan COA
        // buatan pengguna dengan nama lain tidak tersentuh.
        $fiscalYear2025 = FiscalYear::firstOrCreate(
            ['name' => '2025'],
            [
                'start_date' => '2025-01-01',
                'end_date' => '2025-12-31',
                'status' => 'open',
            ],
        );

        // COA 2025 dibuat active untuk posting opening capital 2025-01-01, lalu diarsipkan
        // bila jendela demo sudah melewati tahun berikutnya (atau oleh DemoPeriodClosingSeeder).
        $coaVersion2025 = CoaVersion::firstOrCreate(
            ['name' => 'COA 2025 Standard'],
            [
                'fiscal_year_id' => $fiscalYear2025->id,
                'status' => 'active',
            ],
        );

        if (! Account::where('coa_version_id', $coaVersion2025->id)->exists()) {
            $accounts2025 = $this->getAccounts2025();
            $this->seedAccountsRecursive($accounts2025, $coaVersion2025->id);
        }

        // ==========================================
        // 2026 Data
        // ==========================================
        $fiscalYear2026 = FiscalYear::firstOrCreate(
            ['name' => '2026'],
            [
                'start_date' => '2026-01-01',
                'end_date' => '2026-12-31',
                'status' => 'open',
            ],
        );

        $coaVersion2026 = CoaVersion::firstOrCreate(
            ['name' => 'COA 2026 Enhanced'],
            [
                'fiscal_year_id' => $fiscalYear2026->id,
                'status' => 'active',
            ],
        );

        // 2026 structure with changes:
        // 1. "Cash" (11100) split into "Cash in Bank" (11110) and "Petty Cash" (11120)
        // 2. Renamed "Operating Expense" (52000) to "General & Admin Expense" (52000)
        if (! Account::where('coa_version_id', $coaVersion2026->id)->exists()) {
            $accounts2026 = $this->getAccounts2026();
            $this->seedAccountsRecursive($accounts2026, $coaVersion2026->id);
        }

        $this->ensureModernAccounts($coaVersion2026->id, seedSettings: true);

        // Fetch account maps from database for reliability
        $accountMap2025 = Account::where('coa_version_id', $coaVersion2025->id)
            ->pluck('id', 'code')
            ->toArray();
        $accountMap2026 = Account::where('coa_version_id', $coaVersion2026->id)
            ->pluck('id', 'code')
            ->toArray();

        // ==========================================
        // Account Mappings (untuk laporan komparatif)
        // ==========================================
        if (! AccountMapping::query()->whereIn('target_account_id', array_values($accountMap2026))->exists()) {
            $this->createAccountMappings($accountMap2025, $accountMap2026);
        }

        // ==========================================
        // Saldo awal modal (nilai tetap, diposting lewat action aplikasi).
        // Transaksi dokumen demo diposting oleh seeder dokumen masing-masing.
        //
        // Modal FY lalu menutup perolehan aset tunai dan beban awal tahun, sehingga saldo
        // kas bank tidak negatif. Saldo tersebut terbawa ke FY berjalan sebagai saldo awal
        // lewat jurnal OPENING-FY (DemoPeriodClosingSeeder), bukan sebagai arus kas tahun
        // berjalan (#603 review host 2026-11-28). Karena itu FY berjalan tidak lagi
        // menerima setoran modal baru.
        // ==========================================
        $this->seedOpeningCapital($fiscalYear2025, 1000000000);

        // Rollover tahun berjalan (>= 2027): siapkan FY + COA aktif hingga tahun berjalan dan
        // tutup/arsipkan FY + COA di luar jendela 2 tahun (tahun lalu + tahun berjalan) agar
        // ResolveControlAccountAction dan PostAssetAcquisitionJournalAction konsisten.
        if ($currentYear > 2026) {
            $cutoffDate = ($currentYear - 1) . '-01-01';

            CoaVersion::query()
                ->where('status', 'active')
                ->whereHas('fiscalYear', fn ($query) => $query->where('end_date', '<', $cutoffDate))
                ->update(['status' => 'archived']);

            FiscalYear::query()
                ->where('status', 'open')
                ->where('end_date', '<', $cutoffDate)
                ->update(['status' => 'closed']);

            for ($year = 2027; $year <= $currentYear; $year++) {
                $fiscalYear = FiscalYear::firstOrCreate(
                    ['name' => (string) $year],
                    [
                        'start_date' => "{$year}-01-01",
                        'end_date' => "{$year}-12-31",
                        'status' => 'open',
                    ],
                );

                $coaStatus = $year < $currentYear - 1 ? 'archived' : 'active';
                $coaVersion = CoaVersion::firstOrCreate(
                    ['name' => "COA {$year} Enhanced"],
                    [
                        'fiscal_year_id' => $fiscalYear->id,
                        'status' => $coaStatus,
                    ],
                );

                if (! Account::where('coa_version_id', $coaVersion->id)->exists()) {
                    $this->seedAccountsRecursive($this->getAccounts2026(), $coaVersion->id);
                }

                $this->ensureModernAccounts($coaVersion->id, seedSettings: false);
            }
        }
    }

    /**
     * Memastikan seluruh akun fitur modern (aset, pajak, FX, payroll, proyek, POS, konsolidasi, dll.)
     * tersedia pada versi COA terkait; setting GL hanya diisi untuk COA 2026 Enhanced bila kosong
     * (jurnal tahun berikutnya memetakan setting ke kode yang sama lewat ResolveControlAccountAction).
     */
    private function ensureModernAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        // Akun laba/rugi pelepasan aset (#442).
        $this->ensureAssetDisposalAccounts($coaVersionId, $seedSettings);

        // Akun persediaan dalam perjalanan (#495).
        $this->ensureInventoryInTransitAccount($coaVersionId, $seedSettings);

        // Akun selisih kurs (T2A-PR4, #1020).
        $this->ensureFxGainLossAccounts($coaVersionId, $seedSettings);

        // Akun payroll (T3A-PR1, #1035).
        $this->ensurePayrollAccounts($coaVersionId, $seedSettings);

        // Akun Treasury: uang muka karyawan (11350) dan utang klaim beban (21250) (T3B-PR1, #1036).
        $this->ensureTreasuryAccounts($coaVersionId, $seedSettings);

        // Akun Proyek: 11410 (contract asset), 41300 (pendapatan), 51300 (biaya langsung) (T4C-PR1, #1073).
        $this->ensureProjectAccounts($coaVersionId, $seedSettings);

        // Akun langganan berulang: pendapatan (41200) dan pendapatan diterima di muka (21310) (T4A-PR1, #1075).
        $this->ensureSubscriptionAccounts($coaVersionId, $seedSettings);

        // Akun pajak PPN/PPh 23 untuk TaxRuleSeeder (#1159).
        $this->ensureTaxAccounts($coaVersionId, $seedSettings);

        // Akun konsolidasi & antar perusahaan (T4D-PR1, #1069).
        $this->ensureConsolidationAccounts($coaVersionId, $seedSettings);

        // Akun Manufaktur: WIP (11320), overhead dibebankan (51100), selisih biaya produksi (51200) (T4B-PR1, #1071).
        $this->ensureManufacturingAccounts($coaVersionId, $seedSettings);

        // Rincian varians biaya produksi standar-vs-aktual (T6B-PR7, #1345).
        $this->ensureProductionCostVarianceAccounts($coaVersionId, $seedSettings);

        // Akun Payment Gateway: kliring (11130) dan beban biaya merchant (52210) (T5B-PG-PR1, #1195).
        $this->ensurePaymentGatewayAccounts($coaVersionId, $seedSettings);

        // Akun POS native: kas laci (11140), kliring selisih stok (21160), selisih lebih (41850) dan kurang (52220) kas (T6C-POS-PR1, #1244).
        $this->ensurePosAccounts($coaVersionId, $seedSettings);

        // Akun kliring saldo awal cutover migrasi data (T7A-PR1, #1577).
        $this->ensureMigrationOpeningClearingAccount($coaVersionId, $seedSettings);

        // Akun Giro Mundur: piutang giro (11150) dan utang giro (21170), non-kas (T7B1-PR4, #1585).
        $this->ensurePostDatedCheckAccounts($coaVersionId, $seedSettings);

        // Akun uang muka pelanggan (21320), liabilitas kontrak PSAK 115 (#2096).
        $this->ensureCustomerDownPaymentAccount($coaVersionId, $seedSettings);

        // Akun sewa PSAK 73 / IFRS 16: aset hak-guna, akumulasi penyusutan, dan liabilitas sewa.
        $this->ensureLeaseAccounts($coaVersionId);
    }

    /**
     * Seed accounts recursively and return a map of code => account id
     */
    private function seedAccountsRecursive(array $accounts, int $coaVersionId, ?int $parentId = null): void
    {
        foreach ($accounts as $accountData) {
            $children = $accountData['children'] ?? [];
            unset($accountData['children']);

            $accountData['coa_version_id'] = $coaVersionId;
            $accountData['parent_id'] = $parentId;

            $account = Account::create($accountData);
            if (! empty($children)) {
                $this->seedAccountsRecursive($children, $coaVersionId, $account->id);
            }
        }
    }

    /**
     * Create account mappings between versions
     */
    private function createAccountMappings(array $map2025, array $map2026): void
    {
        // Mapping 1: Split - Cash (11100) split into Cash in Bank (11110) and Petty Cash (11120)
        if (isset($map2025['11100']) && isset($map2026['11110'])) {
            AccountMapping::create([
                'source_account_id' => $map2025['11100'],
                'target_account_id' => $map2026['11110'],
                'type' => 'split',
                'notes' => 'Cash split into Cash in Bank (primary)',
            ]);
        }

        if (isset($map2025['11100']) && isset($map2026['11120'])) {
            AccountMapping::create([
                'source_account_id' => $map2025['11100'],
                'target_account_id' => $map2026['11120'],
                'type' => 'split',
                'notes' => 'Cash split into Petty Cash (secondary)',
            ]);
        }

        // Mapping 2: Rename - Operating Expense (52000) to General & Admin Expense (52000)
        if (isset($map2025['52000']) && isset($map2026['52000'])) {
            AccountMapping::create([
                'source_account_id' => $map2025['52000'],
                'target_account_id' => $map2026['52000'],
                'type' => 'rename',
                'notes' => 'Operating Expense renamed to General & Admin Expense',
            ]);
        }
    }

    /**
     * Akun laba dan rugi pelepasan aset (#442), dipasang sebagai anak grup
     * Revenue (laba, kredit) dan Expense (rugi, debit) lalu diset ke Setting.
     */
    private function ensureAssetDisposalAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'asset_disposal_gain_account_id' => ['40000', ['code' => '41800', 'name' => 'Gain on Asset Disposal', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 2]],
            'asset_disposal_loss_account_id' => ['50000', ['code' => '53100', 'name' => 'Loss on Asset Disposal', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun persediaan dalam perjalanan (#495), dipasang sebagai anak grup
     * Current Assets (11000) di sebelah Inventory (11300) lalu diset ke Setting.
     */
    private function ensureInventoryInTransitAccount(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'inventory_in_transit_account_id' => ['11000', ['code' => '11310', 'name' => 'Inventory in Transit', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun selisih kurs terealisasi & belum terealisasi (T2A-PR4, #1020). Idempoten.
     * Setting FX diisi hanya bila belum ada atau kosong, agar konfigurasi admin tidak tertimpa.
     */
    private function ensureFxGainLossAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'fx_realized_gain_account_id' => ['40000', ['code' => '71100', 'name' => 'Realized Foreign Exchange Gain', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 2]],
            'fx_unrealized_gain_account_id' => ['40000', ['code' => '71200', 'name' => 'Unrealized Foreign Exchange Gain', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 2]],
            'fx_realized_loss_account_id' => ['50000', ['code' => '81100', 'name' => 'Realized Foreign Exchange Loss', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
            'fx_unrealized_loss_account_id' => ['50000', ['code' => '81200', 'name' => 'Unrealized Foreign Exchange Loss', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun kewajiban & beban payroll (T3A-PR1, #1035). Idempoten: akun dibuat lewat
     * firstOrCreate dan setting hanya diisi bila masih kosong, agar mapping admin tidak tertimpa.
     */
    private function ensurePayrollAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'payroll_payable_account_id' => ['21000', ['code' => '21210', 'name' => 'Payroll Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3]],
            'payroll_pph21_payable_account_id' => ['21000', ['code' => '21220', 'name' => 'PPh 21 Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3]],
            'payroll_bpjs_kesehatan_payable_account_id' => ['21000', ['code' => '21230', 'name' => 'BPJS Kesehatan Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3]],
            'payroll_bpjs_ketenagakerjaan_payable_account_id' => ['21000', ['code' => '21240', 'name' => 'BPJS Ketenagakerjaan Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3]],
            // Parent '50000' (group) — BUKAN '52000' (leaf aktif yang menerima posting).
            'payroll_salary_expense_account_id' => ['50000', ['code' => '52100', 'name' => 'Salaries & Wages Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
            'payroll_allowance_expense_account_id' => ['50000', ['code' => '52110', 'name' => 'Allowances & Overtime Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
            'payroll_bpjs_employer_expense_account_id' => ['50000', ['code' => '52120', 'name' => 'Employer BPJS Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
            'payroll_thr_expense_account_id' => ['50000', ['code' => '52130', 'name' => 'THR & Bonus Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun Proyek (T4C-PR1, #1073): 11410 aset kontrak PSAK 115 (di bawah 11000), 41300 pendapatan jasa proyek
     * (di bawah 40000), 51300 biaya langsung proyek (di bawah 50000). Bukan di bawah akun leaf (41000/51000/52000).
     * Idempoten. Setting `project_*` hanya diisi bila masih kosong, agar konfigurasi admin tidak tertimpa.
     */
    private function ensureProjectAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $unbilled = $this->firstOrCreateAccount($coaVersionId, '11000', [
            'code' => '11410',
            'name' => 'Unbilled Project Revenue',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $revenue = $this->firstOrCreateAccount($coaVersionId, '40000', [
            'code' => '41300',
            'name' => 'Project & Service Revenue',
            'type' => 'revenue',
            'normal_balance' => 'credit',
            'level' => 2,
            'is_cash_flow' => false,
        ]);

        $directCost = $this->firstOrCreateAccount($coaVersionId, '50000', [
            'code' => '51300',
            'name' => 'Project Direct Cost',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_cash_flow' => false,
        ]);

        $settings = [
            'project_unbilled_revenue_account_id' => $unbilled->id,
            'project_revenue_account_id' => $revenue->id,
            'project_direct_cost_account_id' => $directCost->id,
            'project_labor_absorption_account_id' => Account::query()
                ->where('coa_version_id', $coaVersionId)
                ->where('code', '52100')
                ->value('id'),
        ];

        if ($seedSettings) {
            foreach ($settings as $settingKey => $accountId) {
                $current = Setting::query()->where('key', $settingKey)->value('value');

                if ($accountId !== null && ($current === null || trim((string) $current) === '')) {
                    Setting::updateOrCreate(
                        ['key' => $settingKey],
                        ['group' => 'accounting', 'value' => (string) $accountId, 'type' => 'string'],
                    );
                }
            }
        }
    }

    /**
     * Akun Treasury (T3B-PR1, #1036): uang muka karyawan (11350) dan utang klaim beban (21250).
     * Idempoten. Setting `treasury_*` hanya diisi bila masih kosong, agar konfigurasi admin tidak tertimpa.
     */
    private function ensureTreasuryAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $advance = $this->firstOrCreateAccount($coaVersionId, '11000', [
            'code' => '11350',
            'name' => 'Employee Cash Advance',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $payable = $this->firstOrCreateAccount($coaVersionId, '21000', [
            'code' => '21250',
            'name' => 'Expense Reimbursement Payable',
            'type' => 'liability',
            'sub_type' => 'current_liability',
            'normal_balance' => 'credit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $settings = [
            'treasury_petty_cash_default_account_id' => Account::query()
                ->where('coa_version_id', $coaVersionId)
                ->where('code', '11120')
                ->value('id'),
            'treasury_employee_advance_account_id' => $advance->id,
            'treasury_expense_payable_account_id' => $payable->id,
        ];

        if ($seedSettings) {
            foreach ($settings as $settingKey => $accountId) {
                $current = Setting::query()->where('key', $settingKey)->value('value');

                if ($accountId !== null && ($current === null || trim((string) $current) === '')) {
                    Setting::updateOrCreate(
                        ['key' => $settingKey],
                        ['group' => 'accounting', 'value' => (string) $accountId, 'type' => 'string'],
                    );
                }
            }
        }
    }

    /**
     * Akun antar perusahaan & konsolidasi (T4D-PR1, #1069). Idempoten; setting GL hanya diisi bila
     * masih kosong, dan hanya dari COA tahun berjalan. Parent selalu akun grup (11000/21000/30000/
     * 40000/50000), BUKAN akun daun aktif seperti 11110, 41000, atau 52000.
     */
    private function ensureConsolidationAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'intercompany_receivable_account_id' => ['11000', ['code' => '11900', 'name' => 'Intercompany Receivable', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3]],
            'intercompany_payable_account_id' => ['21000', ['code' => '21900', 'name' => 'Intercompany Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3]],
            'translation_reserve_account_id' => ['30000', ['code' => '33000', 'name' => 'Translation Reserve (CTA)', 'type' => 'equity', 'normal_balance' => 'credit', 'level' => 2]],
            'non_controlling_interest_account_id' => ['30000', ['code' => '34000', 'name' => 'Non-Controlling Interest (NCI)', 'type' => 'equity', 'normal_balance' => 'credit', 'level' => 2]],
            'intercompany_revenue_account_id' => ['40000', ['code' => '41950', 'name' => 'Intercompany Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 2]],
            'intercompany_expense_account_id' => ['50000', ['code' => '51950', 'name' => 'Intercompany Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun Manufaktur (T4B-PR1, #1071): WIP (11320) di bawah Current Assets (11000), serta overhead
     * dibebankan (51100) dan selisih biaya produksi (51200) di bawah grup beban (50000) — BUKAN di
     * bawah daun aktif seperti 51000/52000. Idempoten; setting hanya diisi bila masih kosong.
     */
    private function ensureManufacturingAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'manufacturing_wip_account_id' => ['11000', ['code' => '11320', 'name' => 'Work in Process Inventory', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3]],
            'manufacturing_overhead_applied_account_id' => ['50000', ['code' => '51100', 'name' => 'Manufacturing Overhead Applied', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
            'manufacturing_variance_account_id' => ['50000', ['code' => '51200', 'name' => 'Production Cost Variance', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Rincian varians biaya produksi standar-vs-aktual (T6B-PR7, #1345): grup "Production Cost Variance
     * Breakdown" (51400) di bawah grup beban (50000), lalu daun material/labor/overhead varians
     * (51410/51420/51430) di bawah grup tersebut — BUKAN di bawah daun aktif 51000/52000/51200.
     * Idempoten; setting hanya diisi bila masih kosong.
     */
    private function ensureProductionCostVarianceAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $this->firstOrCreateAccount($coaVersionId, '50000', [
            'code' => '51400',
            'name' => 'Production Cost Variance Breakdown',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_cash_flow' => false,
        ]);

        $accounts = [
            'manufacturing_material_cost_variance_account_id' => ['51400', ['code' => '51410', 'name' => 'Material Cost Variance', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => false]],
            'manufacturing_labor_cost_variance_account_id' => ['51400', ['code' => '51420', 'name' => 'Labor Cost Variance', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => false]],
            'manufacturing_overhead_cost_variance_account_id' => ['51400', ['code' => '51430', 'name' => 'Overhead Cost Variance', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun Payment Gateway (T5B-PG-PR1, #1195): kliring (11130) di bawah Current Assets (11000) dan
     * beban biaya merchant (52210) di bawah grup beban (50000) — BUKAN di bawah daun aktif 52000.
     * Idempoten; setting hanya diisi bila masih kosong.
     */
    private function ensurePaymentGatewayAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'payment_gateway_clearing_account_id' => ['11000', ['code' => '11130', 'name' => 'Payment Gateway Clearing', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => true]],
            'payment_gateway_fee_expense_account_id' => ['50000', ['code' => '52210', 'name' => 'Payment Gateway & Merchant Fee Expense', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun POS native (T6C-POS-PR1, #1244): kas laci (11140) di bawah Current Assets (11000), kliring
     * selisih stok (21160) di bawah Current Liabilities (21000), selisih lebih kas (41850) di bawah grup
     * pendapatan (40000), dan selisih kurang kas (52220) di bawah grup beban (50000) — BUKAN di bawah
     * daun aktif 41000/52000. Idempoten; setting GL hanya diisi bila masih kosong, dan ambang persetujuan
     * selisih shift hanya dibuat bila belum ada.
     */
    private function ensurePosAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'pos_cash_register_default_account_id' => ['11000', ['code' => '11140', 'name' => 'Cash on Hand - POS Register', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => true]],
            'pos_inventory_shortage_clearing_account_id' => ['21000', ['code' => '21160', 'name' => 'POS Inventory Shortage Clearing', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false]],
            'pos_cash_overage_account_id' => ['40000', ['code' => '41850', 'name' => 'POS Cash Overage & Rounding Gain', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 2, 'is_cash_flow' => false]],
            'pos_cash_shortage_account_id' => ['50000', ['code' => '52220', 'name' => 'POS Cash Shortage & Rounding Loss', 'type' => 'expense', 'normal_balance' => 'debit', 'level' => 2, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);

        Setting::query()->firstOrCreate(
            ['key' => 'pos_shift_variance_approval_threshold'],
            ['group' => 'accounting', 'value' => '50000.00', 'type' => 'string'],
        );
    }

    /**
     * Akun kliring saldo awal cutover migrasi data (T7A-PR1, #1577): leaf equity 39900
     * (*Opening Balance Clearing*) di bawah grup Equity (30000), bukan di bawah akun leaf
     * 31000/32000. Idempoten; setting `migration_opening_clearing_account_id` hanya diisi
     * bila masih kosong agar konfigurasi admin tidak tertimpa.
     */
    private function ensureMigrationOpeningClearingAccount(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'migration_opening_clearing_account_id' => ['30000', [
                'code' => '39900',
                'name' => 'Opening Balance Clearing',
                'type' => 'equity',
                'normal_balance' => 'credit',
                'level' => 2,
                'is_cash_flow' => false,
            ]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun Giro Mundur (T7B1-PR4, #1585): piutang giro mundur (11150) di bawah Current Assets (11000)
     * dan utang giro mundur (21170) di bawah Current Liabilities (21000). Keduanya non-kas
     * (is_cash_flow = false) karena penerimaan/penerbitan giro adalah reklasifikasi AR/AP (PSAK 2);
     * arus kas baru timbul saat giro cair ke bank. Idempoten; setting GL hanya diisi bila masih kosong.
     */
    private function ensurePostDatedCheckAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'giro_receivable_account_id' => ['11000', ['code' => '11150', 'name' => 'Post-Dated Checks Receivable', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => false]],
            'giro_payable_account_id' => ['21000', ['code' => '21170', 'name' => 'Post-Dated Checks Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun uang muka pelanggan (#2096): liabilitas kontrak (21320) di bawah Current Liabilities (21000).
     * Non-kas: kasnya tercatat di akun bank. Idempoten; setting GL hanya diisi bila masih kosong.
     */
    private function ensureCustomerDownPaymentAccount(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'customer_down_payment_account_id' => ['21000', ['code' => '21320', 'name' => 'Customer Down Payments', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun sewa PSAK 116 / IFRS 16 lengkap (8 akun) agar COA setiap versi siap dipakai
     * jurnal sewa tanpa menunggu seeder demo: aset hak-guna (12500) dan akumulasi
     * penyusutannya (12510), liabilitas sewa (22500), kliring pembayaran/utang sewa
     * (21450), provisi restorasi (21460), beban bunga (52300), beban penyusutan (52310),
     * dan beban sewa fiskal (52320). Semua non-kas (is_cash_flow = false). Idempoten.
     */
    private function ensureLeaseAccounts(int $coaVersionId): void
    {
        $this->firstOrCreateAccount($coaVersionId, '12000', [
            'code' => '12500',
            'name' => 'Right-of-Use Asset',
            'type' => 'asset',
            'sub_type' => 'non_current_asset',
            'normal_balance' => 'debit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '12000', [
            'code' => '12510',
            'name' => 'Accumulated Depreciation - ROU Asset',
            'type' => 'asset',
            'sub_type' => 'non_current_asset',
            'normal_balance' => 'credit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '21000', [
            'code' => '22500',
            'name' => 'Lease Liability',
            'type' => 'liability',
            'sub_type' => 'current_liability',
            'normal_balance' => 'credit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '21000', [
            'code' => '21450',
            'name' => 'Lease Payment Clearing / Accrued Rent',
            'type' => 'liability',
            'sub_type' => 'current_liability',
            'normal_balance' => 'credit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '21000', [
            'code' => '21460',
            'name' => 'Lease Restoration Provision',
            'type' => 'liability',
            'sub_type' => 'current_liability',
            'normal_balance' => 'credit',
            'level' => 3,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '50000', [
            'code' => '52300',
            'name' => 'Lease Interest Expense',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '50000', [
            'code' => '52310',
            'name' => 'Right-of-Use Depreciation Expense',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_cash_flow' => false,
        ]);

        $this->firstOrCreateAccount($coaVersionId, '50000', [
            'code' => '52320',
            'name' => 'Lease Rent Expense',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'level' => 2,
            'is_cash_flow' => false,
        ]);
    }

    /**
     * Akun langganan berulang (T4A-PR1, #1075): pendapatan langganan (41200) dan pendapatan
     * diterima di muka (21310). Idempoten. Setting hanya diisi bila masih kosong; kedua akun
     * dipasang di bawah induk grup (40000 / 21000), bukan di bawah akun leaf (41000 / 21100).
     */
    private function ensureSubscriptionAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'subscription_revenue_account_id' => ['40000', ['code' => '41200', 'name' => 'Subscription & Recurring Revenue', 'type' => 'revenue', 'normal_balance' => 'credit', 'level' => 2]],
            'subscription_deferred_revenue_account_id' => ['21000', ['code' => '21310', 'name' => 'Deferred Subscription Revenue', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Akun pajak Track 1A (PPN keluaran/masukan dan PPh 23) yang dirujuk TaxRuleSeeder. Idempoten.
     * Dipasang di bawah grup 11000/21000 (bukan akun leaf aktif); setting default pajak hanya
     * diisi bila masih kosong, agar konfigurasi admin tidak tertimpa.
     */
    private function ensureTaxAccounts(int $coaVersionId, bool $seedSettings = true): void
    {
        $accounts = [
            'tax_ppn_output_default_account_id' => ['21000', ['code' => '21300', 'name' => 'VAT Output Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false]],
            'tax_ppn_input_default_account_id' => ['11000', ['code' => '11400', 'name' => 'VAT Input Receivable', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => false]],
            'tax_pph_payable_default_account_id' => ['21000', ['code' => '21400', 'name' => 'Income Tax Article 23 Payable', 'type' => 'liability', 'sub_type' => 'current_liability', 'normal_balance' => 'credit', 'level' => 3, 'is_cash_flow' => false]],
            'tax_pph_prepaid_default_account_id' => ['11000', ['code' => '11500', 'name' => 'Prepaid Income Tax Article 23', 'type' => 'asset', 'sub_type' => 'current_asset', 'normal_balance' => 'debit', 'level' => 3, 'is_cash_flow' => false]],
        ];

        $this->ensureAccountsWithSettings($coaVersionId, $accounts, $seedSettings);
    }

    /**
     * Buat akun (idempoten) lalu isi setting GL-nya hanya bila masih kosong, agar mapping admin tidak tertimpa.
     *
     * @param  array<string, array{0: string, 1: array<string, mixed>}>  $accounts  setting key => [kode parent, atribut akun]
     */
    private function ensureAccountsWithSettings(int $coaVersionId, array $accounts, bool $seedSettings = true): void
    {
        foreach ($accounts as $settingKey => [$parentCode, $attributes]) {
            $account = $this->firstOrCreateAccount($coaVersionId, $parentCode, $attributes);

            if (! $seedSettings) {
                continue;
            }

            $current = Setting::query()->where('key', $settingKey)->value('value');

            if ($current === null || trim((string) $current) === '') {
                Setting::updateOrCreate(
                    ['key' => $settingKey],
                    ['group' => 'accounting', 'value' => (string) $account->id, 'type' => 'string'],
                );
            }
        }
    }

    private function firstOrCreateAccount(int $coaVersionId, string $parentCode, array $attributes): Account
    {
        $parent = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $parentCode)
            ->firstOrFail();

        return Account::firstOrCreate(
            ['coa_version_id' => $coaVersionId, 'code' => $attributes['code']],
            [...$attributes, 'coa_version_id' => $coaVersionId, 'parent_id' => $parent->id],
        );
    }

    /**
     * Saldo awal modal disetor ke bank (nilai tetap per tahun fiskal).
     * Idempoten lewat PostOpeningCapitalJournalAction (referensi OPEN-CAP-{tahun}).
     */
    private function seedOpeningCapital(FiscalYear $fiscalYear, float $amount): void
    {
        app(PostOpeningCapitalJournalAction::class)->execute(
            $fiscalYear->start_date->format('Y-m-d'),
            $amount,
            'OPEN-CAP-' . $fiscalYear->name,
            'Saldo awal modal disetor pemilik',
        );
    }

    private function getAccounts2025(): array
    {
        return [
            // Assets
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
                            [
                                'code' => '11100',
                                'name' => 'Cash',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                                'is_cash_flow' => true,
                            ],
                            [
                                'code' => '11200',
                                'name' => 'Accounts Receivable',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                            ],
                            [
                                'code' => '11300',
                                'name' => 'Inventory',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                            ],
                            [
                                'code' => '1999-IBC',
                                'name' => 'Inter-Branch Clearing',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                                'is_cash_flow' => false,
                            ],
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
                            [
                                'code' => '12100',
                                'name' => 'Equipment',
                                'type' => 'asset',
                                'sub_type' => 'non_current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                            ],
                            [
                                'code' => '12200',
                                'name' => 'Accumulated Depreciation - Equipment',
                                'type' => 'asset',
                                'sub_type' => 'non_current_asset',
                                'normal_balance' => 'credit',
                                'level' => 3,
                            ],
                        ],
                    ],
                ],
            ],
            // Liabilities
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
                            [
                                'code' => '21100',
                                'name' => 'Accounts Payable',
                                'type' => 'liability',
                                'sub_type' => 'current_liability',
                                'normal_balance' => 'credit',
                                'level' => 3,
                            ],
                            [
                                'code' => '21150',
                                'name' => 'Goods Received Not Invoiced (GR/IR)',
                                'type' => 'liability',
                                'sub_type' => 'current_liability',
                                'normal_balance' => 'credit',
                                'level' => 3,
                            ],
                        ],
                    ],
                ],
            ],
            // Equity
            [
                'code' => '30000',
                'name' => 'Equity',
                'type' => 'equity',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '31000',
                        'name' => 'Owner Capital',
                        'type' => 'equity',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                    [
                        'code' => '32000',
                        'name' => 'Retained Earnings',
                        'type' => 'equity',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                ],
            ],
            // Revenue
            [
                'code' => '40000',
                'name' => 'Revenue',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '41000',
                        'name' => 'Sales Revenue',
                        'type' => 'revenue',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                    [
                        'code' => '41900',
                        'name' => 'Sales Discount',
                        'type' => 'revenue',
                        'normal_balance' => 'debit',
                        'level' => 2,
                    ],
                ],
            ],
            // Expense
            [
                'code' => '50000',
                'name' => 'Expense',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '51000',
                        'name' => 'Cost of Goods Sold',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 2,
                    ],
                    [
                        'code' => '51900',
                        'name' => 'Purchase Discount',
                        'type' => 'expense',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                    [
                        'code' => '52000',
                        'name' => 'Operating Expense',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 2,
                    ],
                    [
                        'code' => '53000',
                        'name' => 'Depreciation Expense',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 3,
                    ],
                ],
            ],
        ];
    }

    private function getAccounts2026(): array
    {
        return [
            // Assets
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
                            // CHANGE 1: Split Cash into Cash in Bank and Petty Cash
                            [
                                'code' => '11110',
                                'name' => 'Cash in Banks',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                                'is_cash_flow' => true,
                            ],
                            [
                                'code' => '11120',
                                'name' => 'Petty Cash',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                                'is_cash_flow' => true,
                            ],
                            [
                                'code' => '11200',
                                'name' => 'Accounts Receivable',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                            ],
                            [
                                'code' => '11300',
                                'name' => 'Inventory',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                            ],
                            [
                                'code' => '1999-IBC',
                                'name' => 'Inter-Branch Clearing',
                                'type' => 'asset',
                                'sub_type' => 'current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                                'is_cash_flow' => false,
                            ],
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
                            [
                                'code' => '12100',
                                'name' => 'Equipment',
                                'type' => 'asset',
                                'sub_type' => 'non_current_asset',
                                'normal_balance' => 'debit',
                                'level' => 3,
                            ],
                            [
                                'code' => '12200',
                                'name' => 'Accumulated Depreciation - Equipment',
                                'type' => 'asset',
                                'sub_type' => 'non_current_asset',
                                'normal_balance' => 'credit',
                                'level' => 3,
                            ],
                        ],
                    ],
                ],
            ],
            // Liabilities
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
                            [
                                'code' => '21100',
                                'name' => 'Accounts Payable',
                                'type' => 'liability',
                                'sub_type' => 'current_liability',
                                'normal_balance' => 'credit',
                                'level' => 3,
                            ],
                            [
                                'code' => '21150',
                                'name' => 'Goods Received Not Invoiced (GR/IR)',
                                'type' => 'liability',
                                'sub_type' => 'current_liability',
                                'normal_balance' => 'credit',
                                'level' => 3,
                            ],
                        ],
                    ],
                ],
            ],
            // Equity
            [
                'code' => '30000',
                'name' => 'Equity',
                'type' => 'equity',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '31000',
                        'name' => 'Owner Capital',
                        'type' => 'equity',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                    [
                        'code' => '32000',
                        'name' => 'Retained Earnings',
                        'type' => 'equity',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                ],
            ],
            // Revenue
            [
                'code' => '40000',
                'name' => 'Revenue',
                'type' => 'revenue',
                'normal_balance' => 'credit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '41000',
                        'name' => 'Sales Revenue',
                        'type' => 'revenue',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                    [
                        'code' => '41900',
                        'name' => 'Sales Discount',
                        'type' => 'revenue',
                        'normal_balance' => 'debit',
                        'level' => 2,
                    ],
                ],
            ],
            // Expense
            [
                'code' => '50000',
                'name' => 'Expense',
                'type' => 'expense',
                'normal_balance' => 'debit',
                'level' => 1,
                'children' => [
                    [
                        'code' => '51000',
                        'name' => 'Cost of Goods Sold',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 2,
                    ],
                    [
                        'code' => '51900',
                        'name' => 'Purchase Discount',
                        'type' => 'expense',
                        'normal_balance' => 'credit',
                        'level' => 2,
                    ],
                    // CHANGE 2: Renamed Operating Expense to General & Admin Expense
                    [
                        'code' => '52000',
                        'name' => 'General & Admin Expense',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 2,
                    ],
                    [
                        'code' => '53000',
                        'name' => 'Depreciation Expense',
                        'type' => 'expense',
                        'normal_balance' => 'debit',
                        'level' => 3,
                    ],
                ],
            ],
        ];
    }
}
