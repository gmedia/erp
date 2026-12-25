<?php

namespace App\Services\Operations;

use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\ApprovalFlow;
use App\Models\BpjsRateConfig;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\LeaveType;
use App\Models\OvertimeRateConfig;
use App\Models\PayrollComponent;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Pph21PtkpConfig;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Setting;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SystemHealth\GoLiveReadinessService;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\OvertimeRateConfigSeeder;
use Database\Seeders\PayrollComponentSeeder;
use Database\Seeders\Pph21TerSeeder;
use Database\Seeders\PurchasingPipelineSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Bootstrap perusahaan pertama kali tanpa migrasi tambahan, tanpa data demo, dan tanpa
 * jurnal saldo awal palsu. Seluruh operasi idempoten di dalam satu transaksi database.
 *
 * @phpstan-type BootstrapInput array{
 *     name: string,
 *     tax_id: string,
 *     currency: string,
 *     branch_name: string,
 *     warehouse_name: string,
 *     warehouse_code: string,
 *     industry: string,
 *     fiscal_year: int,
 *     admin_email: string,
 *     admin_name: string,
 *     password: string,
 *     skip_tax_rules: bool
 * }
 * @phpstan-type BootstrapSummary array{
 *     company: array{ulid: string, name: string},
 *     branch: array{ulid: string, name: string},
 *     warehouse: array{ulid: string, code: string, name: string},
 *     fiscal_year: array{ulid: string, name: string, status: string},
 *     coa_version: array{ulid: string, name: string, status: string},
 *     industry: string,
 *     currency: array{code: string, name: string, is_base: bool},
 *     accounting_book: array{code: string, name: string},
 *     account_count: int,
 *     tax_rule_count: int,
 *     admin_email: string,
 *     permission_count: int,
 *     go_live_readiness: array{overall_status: string, score: int, max_score: int}
 * }
 */
final class CompanyBootstrapService
{
    /** @var list<string> */
    private const PLACEHOLDER_COMPANY_NAMES = [
        'company',
        'default company',
        'pt. default company',
        'pt default company',
        'demo company',
        'example company',
        'test company',
        'sample company',
        'perusahaan',
        'perusahaan contoh',
    ];

    /** @var array<string, array{name: string, symbol: string, decimal_places: int}> */
    private const CURRENCY_DEFAULTS = [
        'IDR' => ['name' => 'Rupiah', 'symbol' => 'Rp', 'decimal_places' => 2],
        'USD' => ['name' => 'US Dollar', 'symbol' => '$', 'decimal_places' => 2],
        'SGD' => ['name' => 'Singapore Dollar', 'symbol' => 'S$', 'decimal_places' => 2],
        'EUR' => ['name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2],
        'JPY' => ['name' => 'Japanese Yen', 'symbol' => '¥', 'decimal_places' => 0],
        'CNY' => ['name' => 'Chinese Yuan', 'symbol' => '¥', 'decimal_places' => 2],
        'AUD' => ['name' => 'Australian Dollar', 'symbol' => 'A$', 'decimal_places' => 2],
        'MYR' => ['name' => 'Malaysian Ringgit', 'symbol' => 'RM', 'decimal_places' => 2],
        'GBP' => ['name' => 'British Pound', 'symbol' => '£', 'decimal_places' => 2],
    ];

    /**
     * Mapping setting akun -> kode akun preset. Diisi hanya bila setting masih kosong.
     *
     * @var array<string, string>
     */
    private const ACCOUNT_SETTING_CODES = [
        'migration_opening_clearing_account_id' => '39900',
        'tax_ppn_output_default_account_id' => '21300',
        'tax_ppn_input_default_account_id' => '11400',
        'tax_pph_payable_default_account_id' => '21400',
        'tax_pph_prepaid_default_account_id' => '11500',
        'fx_realized_gain_account_id' => '71100',
        'fx_unrealized_gain_account_id' => '71200',
        'fx_realized_loss_account_id' => '81100',
        'fx_unrealized_loss_account_id' => '81200',
        'payroll_payable_account_id' => '21210',
        'payroll_pph21_payable_account_id' => '21220',
        'payroll_bpjs_kesehatan_payable_account_id' => '21230',
        'payroll_bpjs_ketenagakerjaan_payable_account_id' => '21240',
        'payroll_salary_expense_account_id' => '52100',
        'payroll_allowance_expense_account_id' => '52110',
        'payroll_bpjs_employer_expense_account_id' => '52120',
        'payroll_thr_expense_account_id' => '52130',
        'asset_disposal_gain_account_id' => '41800',
        'asset_disposal_loss_account_id' => '53100',
        'inventory_in_transit_account_id' => '11310',
        'project_unbilled_revenue_account_id' => '11410',
        'project_revenue_account_id' => '41300',
        'project_direct_cost_account_id' => '51300',
        'project_labor_absorption_account_id' => '52100',
        'subscription_revenue_account_id' => '41200',
        'subscription_deferred_revenue_account_id' => '21310',
        'intercompany_receivable_account_id' => '11900',
        'intercompany_payable_account_id' => '21900',
        'translation_reserve_account_id' => '33000',
        'non_controlling_interest_account_id' => '34000',
        'intercompany_revenue_account_id' => '41950',
        'intercompany_expense_account_id' => '51950',
        'manufacturing_wip_account_id' => '11320',
        'manufacturing_overhead_applied_account_id' => '51100',
        'manufacturing_variance_account_id' => '51200',
        'manufacturing_material_cost_variance_account_id' => '51410',
        'manufacturing_labor_cost_variance_account_id' => '51420',
        'manufacturing_overhead_cost_variance_account_id' => '51430',
        'treasury_petty_cash_default_account_id' => '11120',
        'treasury_employee_advance_account_id' => '11350',
        'treasury_expense_payable_account_id' => '21250',
        'payment_gateway_clearing_account_id' => '11130',
        'payment_gateway_fee_expense_account_id' => '52210',
        'pos_cash_register_default_account_id' => '11140',
        'pos_inventory_shortage_clearing_account_id' => '21160',
        'pos_cash_overage_account_id' => '41850',
        'pos_cash_shortage_account_id' => '52220',
        'giro_receivable_account_id' => '11150',
        'giro_payable_account_id' => '21170',
        'customer_down_payment_account_id' => '21320',
    ];

    /**
     * @var array<string, array{
     *     name: string,
     *     tax_category: string,
     *     description: string,
     *     rules: list<array{
     *         code: string,
     *         name: string,
     *         tax_type: string,
     *         rate_percent: string,
     *         account_code: string,
     *         is_withholding: bool,
     *         is_creditable: bool
     *     }>
     * }>
     */
    private const TAX_GROUPS = [
        'PPN-STD' => [
            'name' => 'PPN Standar',
            'tax_category' => 'vat',
            'description' => 'Pajak Pertambahan Nilai tarif umum atas penyerahan BKP/JKP.',
            'rules' => [
                [
                    'code' => 'PPN-STD-OUT',
                    'name' => 'PPN Keluaran Standar',
                    'tax_type' => 'ppn_output',
                    'rate_percent' => '11.0000',
                    'account_code' => '21300',
                    'is_withholding' => false,
                    'is_creditable' => true,
                ],
                [
                    'code' => 'PPN-STD-IN',
                    'name' => 'PPN Masukan Standar',
                    'tax_type' => 'ppn_input',
                    'rate_percent' => '11.0000',
                    'account_code' => '11400',
                    'is_withholding' => false,
                    'is_creditable' => true,
                ],
            ],
        ],
        'JASA-PPH23-PAYABLE' => [
            'name' => 'Jasa Dipotong PPh 23 (Utang)',
            'tax_category' => 'withholding',
            'description' => 'Utang PPh Pasal 23 atas imbalan jasa yang dipotong dari pembayaran.',
            'rules' => [
                [
                    'code' => 'PPH23-JASA-PAYABLE',
                    'name' => 'Utang PPh 23 Jasa',
                    'tax_type' => 'pph_23',
                    'rate_percent' => '2.0000',
                    'account_code' => '21400',
                    'is_withholding' => true,
                    'is_creditable' => false,
                ],
            ],
        ],
        'JASA-PPH23-PREPAID' => [
            'name' => 'Jasa Dipotong PPh 23 (Kredit Pajak)',
            'tax_category' => 'withholding',
            'description' => 'Kredit pajak PPh Pasal 23 atas imbalan jasa yang dipotong pihak lain.',
            'rules' => [
                [
                    'code' => 'PPH23-JASA-PREPAID',
                    'name' => 'Kredit Pajak PPh 23 Jasa',
                    'tax_type' => 'pph_23',
                    'rate_percent' => '2.0000',
                    'account_code' => '11500',
                    'is_withholding' => true,
                    'is_creditable' => true,
                ],
            ],
        ],
    ];

    /**
     * Tabel dokumen yang menyimpan rujukan ke grup atau aturan pajak.
     *
     * @var array<string, list<string>>
     */
    private const TAX_REFERENCES = [
        'customer_down_payments' => ['tax_group_id', 'tax_rule_id'],
        'pos_order_items' => ['tax_rule_id'],
        'sales_order_items' => ['tax_group_id', 'tax_rule_id'],
        'sales_quotation_items' => ['tax_group_id', 'tax_rule_id'],
        'sales_return_items' => ['tax_group_id'],
        'subscription_plans' => ['tax_group_id'],
        'tax_document_lines' => ['tax_rule_id'],
        'withholding_tax_slips' => ['tax_rule_id'],
    ];

    /**
     * Data acuan tanpa isi demo => tabel yang diisinya. Seeder-nya menimpa baris yang sudah ada, jadi hanya
     * dijalankan selama tabelnya kosong agar penyesuaian perusahaan tetap utuh saat bootstrap diulang.
     *
     * @var array<class-string, class-string>
     */
    private const REFERENCE_SEEDERS = [
        UnitSeeder::class => Unit::class,
        LeaveTypeSeeder::class => LeaveType::class,
        OvertimeRateConfigSeeder::class => OvertimeRateConfig::class,
        PayrollComponentSeeder::class => PayrollComponent::class,
        BpjsRateSeeder::class => BpjsRateConfig::class,
        Pph21TerSeeder::class => Pph21PtkpConfig::class,
    ];

    /**
     * Alur persetujuan bawaan: satu langkah oleh administrator pertama. Kode alur pembelian dirujuk
     * PurchasingPipelineSeeder saat dokumen diajukan.
     *
     * @var array<class-string, array{code: string, name: string, description: string}>
     */
    private const APPROVAL_FLOWS = [
        PurchaseRequest::class => [
            'code' => 'purchase_request_default',
            'name' => 'Persetujuan Default Permintaan Pembelian',
            'description' => 'Alur persetujuan default untuk permintaan pembelian yang diajukan',
        ],
        PurchaseOrder::class => [
            'code' => 'purchase_order_default',
            'name' => 'Persetujuan Default Pesanan Pembelian',
            'description' => 'Alur persetujuan default untuk pesanan pembelian yang diajukan',
        ],
        PayrollRun::class => [
            'code' => 'persetujuan_payroll',
            'name' => 'Persetujuan Payroll',
            'description' => 'Persetujuan satu tahap untuk payroll run bulanan.',
        ],
    ];

    public static function isPlaceholderCompanyName(string $name): bool
    {
        $normalized = strtolower(trim($name));

        if ($normalized === '' || in_array($normalized, self::PLACEHOLDER_COMPANY_NAMES, true)) {
            return true;
        }

        return preg_match(
            '/\b(placeholder|dummy|sample|demo|contoh|default company|example company|test company)\b/i',
            $normalized,
        ) === 1;
    }

    /**
     * @param  BootstrapInput  $input
     * @return BootstrapSummary
     */
    public function bootstrap(array $input): array
    {
        return DB::transaction(function () use ($input): array {
            $currency = $this->ensureCurrency($input['currency']);
            $company = $this->ensureCompany($input, $currency);
            $this->linkCurrencyToCompany($currency, $company);
            $this->ensureCompanyNameSetting($company);
            $branch = $this->ensureBranch($company, $input['branch_name']);
            $warehouse = $this->ensureWarehouse($company, $branch, $input['warehouse_name'], $input['warehouse_code']);
            $accountingBook = AccountingBook::ensureStatutory((int) $company->id);
            $fiscalYear = $this->ensureFiscalYear($input['fiscal_year']);
            $coaVersion = $this->ensureCoaVersion($fiscalYear, $input['fiscal_year'], $input['industry']);
            $accountIds = $this->ensurePresetAccounts($coaVersion, $input['industry']);
            $this->fillAccountSettings($accountIds);

            if (! $input['skip_tax_rules']) {
                $this->ensureTaxRules($company, $fiscalYear->start_date->toDateString(), $accountIds);
            }

            $employee = $this->ensureAdmin($input, $company, $branch);
            $permissionCount = $this->syncPermissions($employee);
            $this->seedReferenceData();
            $this->ensureApprovalFlows((int) $employee->user_id);

            $accountCount = Account::query()->where('coa_version_id', $coaVersion->id)->count();
            $taxRuleCount = TaxRule::query()
                ->where('company_id', $company->id)
                ->where('is_active', true)
                ->count();
            $readiness = GoLiveReadinessService::evaluate((int) $company->id);

            return [
                'company' => [
                    'ulid' => (string) $company->ulid,
                    'name' => (string) $company->name,
                ],
                'branch' => [
                    'ulid' => (string) $branch->ulid,
                    'name' => (string) $branch->name,
                ],
                'warehouse' => [
                    'ulid' => (string) $warehouse->ulid,
                    'code' => (string) $warehouse->code,
                    'name' => (string) $warehouse->name,
                ],
                'fiscal_year' => [
                    'ulid' => (string) $fiscalYear->ulid,
                    'name' => (string) $fiscalYear->name,
                    'status' => (string) $fiscalYear->status,
                ],
                'coa_version' => [
                    'ulid' => (string) $coaVersion->ulid,
                    'name' => (string) $coaVersion->name,
                    'status' => (string) $coaVersion->status,
                ],
                'industry' => $input['industry'],
                'currency' => [
                    'code' => (string) $currency->code,
                    'name' => (string) $currency->name,
                    'is_base' => (bool) $currency->is_base,
                ],
                'accounting_book' => [
                    'code' => (string) $accountingBook->code,
                    'name' => (string) $accountingBook->name,
                ],
                'account_count' => $accountCount,
                'tax_rule_count' => $taxRuleCount,
                'admin_email' => $input['admin_email'],
                'permission_count' => $permissionCount,
                'go_live_readiness' => [
                    'overall_status' => $readiness['overall_status'],
                    'score' => $readiness['score'],
                    'max_score' => $readiness['max_score'],
                ],
            ];
        });
    }

    /**
     * Grup dan aturan pajak bawaan untuk perusahaan yang dibuat di luar bootstrap (#1946). Berlaku sejak awal tahun
     * berjalan, atau sejak tahun fiskal terbuka yang lebih lama. Akun yang belum ada di COA aktif dilewati bersama aturannya.
     */
    public function provisionTaxRules(Company $company): void
    {
        $currentYear = now()->startOfYear();
        $oldestOpenYear = FiscalYear::query()
            ->where('status', 'open')
            ->where('start_date', '<', $currentYear)
            ->orderBy('start_date')
            ->first();

        $this->ensureTaxRules(
            $company,
            ($oldestOpenYear->start_date ?? $currentYear)->toDateString(),
            $this->taxAccountIds(),
        );
    }

    /**
     * Hapus grup pajak bawaan yang belum pernah diubah atau dipakai, supaya perusahaan yang masih kosong tetap bisa
     * dihapus. Grup buatan sendiri, yang sudah disesuaikan, dan yang dirujuk dokumen mana pun dibiarkan.
     */
    public function removeUnusedTaxRules(Company $company): void
    {
        $defaultRuleCodes = collect(self::TAX_GROUPS)->pluck('rules')->flatten(1)->pluck('code')->all();

        $groups = TaxGroup::query()
            ->where('company_id', $company->id)
            ->whereIn('code', array_keys(self::TAX_GROUPS))
            ->whereColumn('updated_at', 'created_at')
            ->whereDoesntHave('taxRules', fn (Builder $query) => $query
                ->whereNotIn('code', $defaultRuleCodes)
                ->orWhereColumn('updated_at', '!=', 'created_at'))
            ->with('taxRules:id,tax_group_id')
            ->get();

        foreach ($groups as $group) {
            if (! $this->isTaxGroupReferenced($group)) {
                $group->taxRules->each->delete();
                $group->delete();
            }
        }
    }

    private function isTaxGroupReferenced(TaxGroup $group): bool
    {
        $ruleIds = $group->taxRules->modelKeys();

        foreach (self::TAX_REFERENCES as $table => $columns) {
            $isReferenced = DB::table($table)
                ->where(function (QueryBuilder $query) use ($columns, $group, $ruleIds): void {
                    foreach ($columns as $column) {
                        $query->orWhereIn($column, $column === 'tax_group_id' ? [$group->id] : $ruleIds);
                    }
                })
                ->exists();

            if ($isReferenced) {
                return true;
            }
        }

        return false;
    }

    /**
     * Akun pajak per kode preset: akun default pajak di Pengaturan lebih dulu, lalu akun berkode sama di COA aktif.
     *
     * @return array<int|string, int>
     */
    private function taxAccountIds(): array
    {
        $codes = collect(self::TAX_GROUPS)->pluck('rules')->flatten(1)->pluck('account_code')->unique();
        $settingKeys = array_flip(self::ACCOUNT_SETTING_CODES);
        $activeAccounts = fn (): Builder => Account::query()
            ->where('is_active', true)
            ->whereHas('coaVersion', fn (Builder $query) => $query->where('status', 'active'))
            ->orderByDesc('coa_version_id');

        return $codes
            ->mapWithKeys(fn (string $code): array => [
                $code => $activeAccounts()->whereKey((int) Setting::get($settingKeys[$code]))->value('id')
                    ?? $activeAccounts()->where('code', $code)->value('id'),
            ])
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function ensureCurrency(string $code): Currency
    {
        $defaults = self::CURRENCY_DEFAULTS[$code] ?? [
            'name' => $code,
            'symbol' => $code,
            'decimal_places' => 2,
        ];

        $hasBaseCurrency = Currency::query()->where('is_base', true)->exists();
        $currency = Currency::query()->where('code', $code)->first();

        if ($currency === null) {
            return Currency::query()->create([
                'company_id' => null,
                'code' => $code,
                'name' => $defaults['name'],
                'symbol' => $defaults['symbol'],
                'decimal_places' => $defaults['decimal_places'],
                'is_base' => ! $hasBaseCurrency,
                'is_active' => true,
            ]);
        }

        $updates = [];

        if (! $currency->is_active) {
            $updates['is_active'] = true;
        }

        if (! $hasBaseCurrency && ! $currency->is_base) {
            $updates['is_base'] = true;
        }

        if ($updates !== []) {
            $currency->update($updates);
        }

        return $currency->refresh();
    }

    /**
     * @param  BootstrapInput  $input
     */
    private function ensureCompany(array $input, Currency $currency): Company
    {
        $name = $input['name'];
        $hasDefaultCompany = Company::query()->where('is_default', true)->exists();
        $company = Company::query()->where('name', $name)->first();

        if ($company === null) {
            $companies = Company::query()->limit(2)->get();

            if ($companies->count() === 1 && self::isPlaceholderCompanyName((string) $companies->first()->name)) {
                $company = $companies->first();
                $company->fill([
                    'name' => $name,
                    'legal_name' => $company->legal_name ?: $name,
                    'tax_id' => $input['tax_id'],
                    'base_currency_id' => $currency->id,
                    'is_active' => true,
                ]);

                if (! $hasDefaultCompany) {
                    $company->is_default = true;
                }

                $company->save();
            } else {
                $company = Company::query()->create([
                    'name' => $name,
                    'legal_name' => $name,
                    'tax_id' => $input['tax_id'],
                    'base_currency_id' => $currency->id,
                    'is_default' => ! $hasDefaultCompany,
                    'is_active' => true,
                ]);
            }
        } else {
            $updates = [];

            if (trim((string) $company->tax_id) === '') {
                $updates['tax_id'] = $input['tax_id'];
            }

            if ($company->base_currency_id === null) {
                $updates['base_currency_id'] = $currency->id;
            }

            if (! $company->is_active) {
                $updates['is_active'] = true;
            }

            if (! $hasDefaultCompany && ! $company->is_default) {
                $updates['is_default'] = true;
            }

            if ($updates !== []) {
                $company->update($updates);
            }
        }

        return $company->refresh();
    }

    private function linkCurrencyToCompany(Currency $currency, Company $company): void
    {
        if ($currency->company_id === null) {
            $currency->update(['company_id' => $company->id]);
        }
    }

    private function ensureCompanyNameSetting(Company $company): void
    {
        $setting = Setting::query()->where('key', 'company_name')->first();
        $current = $setting instanceof Setting ? trim((string) $setting->value) : '';
        $isFrameworkDefault = $current !== '' && $current === trim((string) config('app.name', ''));
        $shouldUpdate = $setting === null
            || $current === ''
            || self::isPlaceholderCompanyName($current)
            || $isFrameworkDefault;

        if (! $shouldUpdate) {
            return;
        }

        Setting::query()->updateOrCreate(
            ['key' => 'company_name'],
            ['group' => 'general', 'value' => (string) $company->name, 'type' => 'string'],
        );
    }

    private function ensureBranch(Company $company, string $name): Branch
    {
        return Branch::query()->firstOrCreate(
            ['company_id' => $company->id, 'name' => $name],
            ['is_pkp' => false],
        );
    }

    private function ensureWarehouse(Company $company, Branch $branch, string $name, string $code): Warehouse
    {
        $warehouse = Warehouse::query()->firstOrCreate(
            ['company_id' => $company->id, 'code' => $code],
            ['branch_id' => $branch->id, 'name' => $name],
        );

        if ($warehouse->branch_id === null) {
            $warehouse->update(['branch_id' => $branch->id]);
        }

        return $warehouse;
    }

    private function ensureFiscalYear(int $year): FiscalYear
    {
        return FiscalYear::query()->firstOrCreate(
            ['name' => (string) $year],
            [
                'start_date' => sprintf('%04d-01-01', $year),
                'end_date' => sprintf('%04d-12-31', $year),
                'status' => 'open',
            ],
        );
    }

    private function ensureCoaVersion(FiscalYear $fiscalYear, int $year, string $industry): CoaVersion
    {
        $label = CoaIndustryPresetCatalog::industryLabel($industry);
        $name = "COA {$year} ({$label})";
        $active = CoaVersion::query()->where('status', 'active')->orderBy('id')->first();

        if ($active !== null) {
            if ($active->fiscal_year_id === null) {
                $active->update(['fiscal_year_id' => $fiscalYear->id]);
            }

            return $active->refresh();
        }

        $version = CoaVersion::query()->where('name', $name)->first();

        if ($version === null) {
            return CoaVersion::query()->create([
                'name' => $name,
                'fiscal_year_id' => $fiscalYear->id,
                'status' => 'active',
            ]);
        }

        $version->update([
            'fiscal_year_id' => $version->fiscal_year_id ?? $fiscalYear->id,
            'status' => 'active',
        ]);

        return $version->refresh();
    }

    /**
     * @return array<string, int>
     */
    private function ensurePresetAccounts(CoaVersion $coaVersion, string $industry): array
    {
        $accountIds = [];
        $this->insertAccountNodes($coaVersion, CoaIndustryPresetCatalog::forIndustry($industry), null, $accountIds);

        return $accountIds;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, int>  $accountIds
     */
    private function insertAccountNodes(CoaVersion $coaVersion, array $nodes, ?int $parentId, array &$accountIds): void
    {
        foreach ($nodes as $node) {
            $code = (string) $node['code'];
            $account = Account::query()->firstOrCreate(
                ['coa_version_id' => $coaVersion->id, 'code' => $code],
                [
                    'parent_id' => $parentId,
                    'name' => (string) $node['name'],
                    'type' => (string) $node['type'],
                    'sub_type' => isset($node['sub_type']) ? (string) $node['sub_type'] : null,
                    'normal_balance' => (string) $node['normal_balance'],
                    'level' => (int) $node['level'],
                    'is_active' => true,
                    'is_cash_flow' => (bool) ($node['is_cash_flow'] ?? false),
                    'description' => isset($node['description']) ? (string) $node['description'] : null,
                ],
            );

            $accountIds[$code] = (int) $account->id;
            $children = $node['children'] ?? [];

            if (is_array($children) && $children !== []) {
                /** @var list<array<string, mixed>> $children */
                $this->insertAccountNodes($coaVersion, $children, (int) $account->id, $accountIds);
            }
        }
    }

    /**
     * @param  array<string, int>  $accountIds
     */
    private function fillAccountSettings(array $accountIds): void
    {
        foreach (self::ACCOUNT_SETTING_CODES as $settingKey => $accountCode) {
            if (! array_key_exists($accountCode, $accountIds)) {
                continue;
            }

            $accountId = $accountIds[$accountCode];
            $current = Setting::query()->where('key', $settingKey)->value('value');

            if ($current !== null && trim((string) $current) !== '') {
                continue;
            }

            Setting::query()->updateOrCreate(
                ['key' => $settingKey],
                ['group' => 'accounting', 'value' => (string) $accountId, 'type' => 'string'],
            );
        }
    }

    /**
     * @param  array<int|string, int>  $accountIds  kode akun angka menjadi kunci integer di PHP
     */
    private function ensureTaxRules(Company $company, string $effectiveFrom, array $accountIds): void
    {
        foreach (self::TAX_GROUPS as $groupCode => $group) {
            $rules = array_filter(
                $group['rules'],
                static fn (array $rule): bool => array_key_exists($rule['account_code'], $accountIds),
            );

            // Grup tanpa aturan tetap bisa dipilih di dokumen, tetapi pajaknya diam-diam nol.
            if ($rules === []) {
                continue;
            }

            $taxGroup = $this->ensureTaxGroup($company, $groupCode, $group);

            foreach ($rules as $rule) {
                TaxRule::query()->firstOrCreate(
                    ['company_id' => $company->id, 'code' => $rule['code']],
                    [
                        'tax_group_id' => $taxGroup->id,
                        'name' => $rule['name'],
                        'tax_type' => $rule['tax_type'],
                        'rate_percent' => $rule['rate_percent'],
                        'dpp_basis_type' => 'full_price',
                        'dpp_multiplier' => '1.00000000',
                        'is_inclusive' => false,
                        'is_withholding' => $rule['is_withholding'],
                        'is_creditable' => $rule['is_creditable'],
                        'account_id' => $accountIds[$rule['account_code']],
                        'effective_from' => $effectiveFrom,
                        'effective_to' => null,
                        'is_active' => true,
                        'consultant_approved_at' => null,
                        'consultant_approved_by_name' => null,
                        'consultant_license_ref' => null,
                    ],
                );
            }
        }
    }

    /**
     * @param  array{
     *     name: string,
     *     tax_category: string,
     *     description: string,
     *     rules: list<array{
     *         code: string,
     *         name: string,
     *         tax_type: string,
     *         rate_percent: string,
     *         account_code: string,
     *         is_withholding: bool,
     *         is_creditable: bool
     *     }>
     * }  $definition
     */
    private function ensureTaxGroup(Company $company, string $baseCode, array $definition): TaxGroup
    {
        // Akhiran `-C{id}` dipakai instalasi lama, saat kode grup pajak masih harus unik di semua perusahaan.
        // Baris tanpa perusahaan milik perusahaan default, jadi tidak boleh diambil perusahaan lain.
        $existing = TaxGroup::query()
            ->whereIn('code', [$baseCode, $baseCode . '-C' . $company->id])
            ->where(fn (Builder $query) => $query
                ->where('company_id', $company->id)
                ->when($company->is_default, fn (Builder $default) => $default->orWhereNull('company_id')))
            ->orderByRaw('company_id IS NULL')
            ->orderByRaw('code = ? DESC', [$baseCode])
            ->first();

        if ($existing !== null) {
            $updates = [];

            if ($existing->company_id === null) {
                $updates['company_id'] = $company->id;
            }

            if (! $existing->is_active) {
                $updates['is_active'] = true;
            }

            if ($updates !== []) {
                $existing->update($updates);
            }

            return $existing->refresh();
        }

        return TaxGroup::query()->create([
            'company_id' => $company->id,
            'code' => $baseCode,
            'name' => $definition['name'],
            'tax_category' => $definition['tax_category'],
            'description' => $definition['description'],
            'is_active' => true,
        ]);
    }

    private function seedReferenceData(): void
    {
        foreach (self::REFERENCE_SEEDERS as $seeder => $model) {
            if (! $model::query()->exists()) {
                app($seeder)->run();
            }
        }

        app(PurchasingPipelineSeeder::class)->run();
    }

    private function ensureApprovalFlows(int $approverUserId): void
    {
        foreach (self::APPROVAL_FLOWS as $approvableType => $definition) {
            $existing = ApprovalFlow::query()->where('code', $definition['code']);

            // Payroll memakai alur aktif terbaru tanpa menyebut kode, jadi alur bawaan akan menggeser buatan perusahaan.
            if ($approvableType === PayrollRun::class) {
                $existing->orWhere('approvable_type', $approvableType);
            }

            if ($existing->exists()) {
                continue;
            }

            $flow = ApprovalFlow::query()->create([
                ...$definition,
                'approvable_type' => $approvableType,
                'is_active' => true,
                'created_by' => $approverUserId,
            ]);

            $flow->steps()->create([
                'step_order' => 1,
                'name' => 'Persetujuan Administrator',
                'approver_type' => 'user',
                'approver_user_id' => $approverUserId,
            ]);
        }
    }

    /**
     * @param  BootstrapInput  $input
     */
    private function ensureAdmin(array $input, Company $company, Branch $branch): Employee
    {
        $user = User::query()->where('email', $input['admin_email'])->first();

        if ($user === null) {
            $user = User::query()->create([
                'name' => $input['admin_name'],
                'email' => $input['admin_email'],
                'password' => $input['password'],
            ]);
            $user->email_verified_at = now();
            $user->save();
        }

        $employee = Employee::query()->where('user_id', $user->id)->first();

        if ($employee === null) {
            $employee = Employee::query()->where('email', $input['admin_email'])->first();
        }

        if ($employee === null) {
            $employee = Employee::query()->create([
                'employee_id' => $this->nextEmployeeCode(),
                'name' => $input['admin_name'],
                'email' => $input['admin_email'],
                'user_id' => $user->id,
            ]);
        } elseif ($employee->user_id === null) {
            $employee->update(['user_id' => $user->id]);
        }

        Employment::query()->firstOrCreate(
            [
                'employee_id' => $employee->id,
                'company_id' => $company->id,
                'branch_id' => $branch->id,
            ],
            [
                'hire_date' => now()->toDateString(),
                'employment_status' => 'active',
                'is_current' => true,
            ],
        );

        return $employee;
    }

    private function nextEmployeeCode(): string
    {
        $next = ((int) Employee::query()->max('id')) + 1;

        do {
            $code = 'EMP-' . str_pad((string) $next, 6, '0', STR_PAD_LEFT);
            $next++;
        } while (Employee::query()->where('employee_id', $code)->exists());

        return $code;
    }

    private function syncPermissions(Employee $employee): int
    {
        $permissionIds = Permission::query()
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $employee->permissions()->sync($permissionIds);

        return count($permissionIds);
    }
}
