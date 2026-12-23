<?php

use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Setiap perusahaan punya grup dan aturan pajak sendiri (#1946), karena dokumen tidak lagi boleh memakai pajak perusahaan
 * lain. Instalasi dengan satu perusahaan tidak berubah.
 *
 * 1. Grup yang dulu dibuat perusahaan lain lewat layar tersimpan atas nama perusahaan 1 (nilai bawaan kolom). Grup itu
 *    dipindah ke perusahaan pembuatnya hanya bila log audit membuktikannya; lihat creatorCompanies() dan canMove().
 *    Selain itu dibiarkan, tidak ditebak.
 * 2. Perusahaan yang belum punya grup bawaan dibuatkan. Definisinya dibekukan di sini dan sama dengan
 *    CompanyBootstrapService. Dokumen lama tidak diubah.
 *
 * Kasir memakai grup PPN aktif perusahaannya secara otomatis. Supaya harga di kasir tidak berubah karena upgrade, grup PPN
 * baru untuk perusahaan yang punya terminal kasir dibuat nonaktif, dan grup PPN lama tidak dipindah ke perusahaan itu.
 *
 * Rollback menghapus grup bawaan yang belum diubah atau dipakai, supaya kode grup kembali unik dan migrasi 2027_05_21
 * bisa ikut dibatalkan. Pemindahan pada langkah 1 tidak dikembalikan.
 */
return new class extends Migration
{
    /** Nilai bawaan kolom `company_id` pada kedua tabel pajak. */
    private const COLUMN_DEFAULT_COMPANY_ID = 1;

    /** @var array<int|string, string> kode akun preset => setting akun default */
    private const ACCOUNTS = [
        '21300' => 'tax_ppn_output_default_account_id',
        '11400' => 'tax_ppn_input_default_account_id',
        '21400' => 'tax_pph_payable_default_account_id',
        '11500' => 'tax_pph_prepaid_default_account_id',
    ];

    /** @var array<string, array{name: string, tax_category: string, description: string, rules: list<array{string, string, string, string, string, bool, bool}>}> */
    private const GROUPS = [
        'PPN-STD' => [
            'name' => 'PPN Standar',
            'tax_category' => 'vat',
            'description' => 'Pajak Pertambahan Nilai tarif umum atas penyerahan BKP/JKP.',
            // kode, nama, jenis, tarif, kode akun, pemotongan, dapat dikreditkan
            'rules' => [
                ['PPN-STD-OUT', 'PPN Keluaran Standar', 'ppn_output', '11.0000', '21300', false, true],
                ['PPN-STD-IN', 'PPN Masukan Standar', 'ppn_input', '11.0000', '11400', false, true],
            ],
        ],
        'JASA-PPH23-PAYABLE' => [
            'name' => 'Jasa Dipotong PPh 23 (Utang)',
            'tax_category' => 'withholding',
            'description' => 'Utang PPh Pasal 23 atas imbalan jasa yang dipotong dari pembayaran.',
            'rules' => [
                ['PPH23-JASA-PAYABLE', 'Utang PPh 23 Jasa', 'pph_23', '2.0000', '21400', true, false],
            ],
        ],
        'JASA-PPH23-PREPAID' => [
            'name' => 'Jasa Dipotong PPh 23 (Kredit Pajak)',
            'tax_category' => 'withholding',
            'description' => 'Kredit pajak PPh Pasal 23 atas imbalan jasa yang dipotong pihak lain.',
            'rules' => [
                ['PPH23-JASA-PREPAID', 'Kredit Pajak PPh 23 Jasa', 'pph_23', '2.0000', '11500', true, true],
            ],
        ],
    ];

    /** @var array<string, array{list<string>, string|null, string|null}> tabel => [kolom rujukan, tabel induk, FK ke induk] */
    private const REFERENCES = [
        'pos_order_items' => [['tax_rule_id'], 'pos_orders', 'pos_order_id'],
        'sales_order_items' => [['tax_group_id', 'tax_rule_id'], 'sales_orders', 'sales_order_id'],
        'sales_quotation_items' => [['tax_group_id', 'tax_rule_id'], 'sales_quotations', 'sales_quotation_id'],
        'sales_return_items' => [['tax_group_id'], 'sales_returns', 'sales_return_id'],
        'subscription_plans' => [['tax_group_id'], null, null],
        'tax_document_lines' => [['tax_rule_id'], null, null],
        'withholding_tax_slips' => [['tax_rule_id'], null, null],
    ];

    public function up(): void
    {
        $companyIds = DB::table('companies')->orderBy('id')->pluck('id');

        if ($companyIds->count() < 2) {
            return;
        }

        DB::transaction(function () use ($companyIds): void {
            $this->moveGroupsToCreatorCompany();
            $this->createMissingGroups($companyIds);
        });
    }

    public function down(): void
    {
        $defaultRuleCodes = collect(self::GROUPS)->pluck('rules')->flatten(1)->pluck(0)->all();
        // Yang paling lama adalah milik perusahaan pertama, sudah ada sebelum migrasi ini.
        $originalIds = DB::table('tax_groups')->whereIn('code', array_keys(self::GROUPS))->groupBy('code')->selectRaw('MIN(id) as id')->pluck('id');

        $groupIds = DB::table('tax_groups')
            ->whereIn('code', array_keys(self::GROUPS))
            ->whereNotIn('id', $originalIds)
            ->whereColumn('updated_at', 'created_at')
            ->whereNotExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from('tax_rules')
                ->whereColumn('tax_rules.tax_group_id', 'tax_groups.id')
                ->where(fn (Builder $changed) => $changed
                    ->whereNotIn('tax_rules.code', $defaultRuleCodes)
                    ->orWhereColumn('tax_rules.updated_at', '!=', 'tax_rules.created_at')))
            ->pluck('id')
            ->filter(fn (int $groupId): bool => $this->referencingCompanyIds($groupId)->isEmpty());

        DB::transaction(function () use ($groupIds): void {
            DB::table('tax_rules')->whereIn('tax_group_id', $groupIds)->delete();
            DB::table('tax_groups')->whereIn('id', $groupIds)->delete();
        });
    }

    private function moveGroupsToCreatorCompany(): void
    {
        $ruleCreators = $this->creatorCompanies(TaxRule::class);

        foreach ($this->creatorCompanies(TaxGroup::class) as $groupId => $companyId) {
            $group = DB::table('tax_groups')->where('id', $groupId)->first();

            if ($group === null || $this->ownerId($group->company_id) === $companyId || ! $this->canMove($group, $companyId, $ruleCreators)) {
                continue;
            }

            DB::table('tax_groups')->where('id', $groupId)->update(['company_id' => $companyId]);
            DB::table('tax_rules')->where('tax_group_id', $groupId)->update(['company_id' => $companyId]);
        }
    }

    /**
     * Perusahaan pembuat menurut log audit. Hanya baris yang bisa dipastikan: tercatat di perusahaan 1 (nilai bawaan kolom),
     * dan pembuatnya hanya pernah bekerja di satu perusahaan tanpa izin berpindah perusahaan. Izin yang sudah dicabut tidak
     * bisa diketahui dari log.
     *
     * @return array<int, int> id baris => id perusahaan
     */
    private function creatorCompanies(string $model): array
    {
        return DB::table('activity_log')
            ->join('employees', 'employees.user_id', '=', 'activity_log.causer_id')
            ->join('employments', 'employments.employee_id', '=', 'employees.id')
            ->where('activity_log.subject_type', $model)
            ->where('activity_log.event', 'created')
            ->where('activity_log.causer_type', User::class)
            ->where(fn (Builder $query) => $query
                ->whereNull('activity_log.attribute_changes->attributes->company_id')
                ->orWhere('activity_log.attribute_changes->attributes->company_id', self::COLUMN_DEFAULT_COMPANY_ID))
            ->whereNotExists(fn (Builder $query) => $query
                ->selectRaw('1')
                ->from('employee_permission')
                ->join('permissions', 'permissions.id', '=', 'employee_permission.permission_id')
                ->whereColumn('employee_permission.employee_id', 'employees.id')
                ->where('permissions.name', 'view_all_companies'))
            ->groupBy('activity_log.subject_id')
            ->havingRaw('COUNT(DISTINCT employments.company_id) = 1')
            ->selectRaw('activity_log.subject_id, MIN(employments.company_id) as company_id')
            ->pluck('company_id', 'subject_id')
            ->map(fn (mixed $companyId): int => (int) $companyId)
            ->all();
    }

    /**
     * Grup hanya dipindah bersama semua aturannya, dan hanya bila tidak ada perusahaan lain yang memakainya.
     *
     * @param  array<int, int>  $ruleCreators
     */
    private function canMove(stdClass $group, int $companyId, array $ruleCreators): bool
    {
        $rules = DB::table('tax_rules')->where('tax_group_id', $group->id)->pluck('code', 'id');

        return $rules->keys()->every(fn (int $ruleId): bool => ($ruleCreators[$ruleId] ?? null) === $companyId)
            && $this->referencingCompanyIds((int) $group->id)->diff([$companyId])->isEmpty()
            && ! ($group->tax_category === 'vat' && $this->hasPosTerminal($companyId))
            && DB::table('tax_groups')->where('company_id', $companyId)->where('code', $group->code)->doesntExist()
            && DB::table('tax_rules')->where('company_id', $companyId)->whereIn('code', $rules->values())->doesntExist();
    }

    /**
     * Perusahaan yang punya grup bawaan dianggap sudah lengkap, supaya grup yang sengaja dihapus tidak muncul lagi.
     *
     * @param  Collection<int, int>  $companyIds
     */
    private function createMissingGroups(Collection $companyIds): void
    {
        $accountIds = $this->accountIds();
        $currentYear = now()->startOfYear()->toDateString();
        $effectiveFrom = DB::table('fiscal_years')->where('status', 'open')->where('start_date', '<', $currentYear)->min('start_date') ?? $currentYear;

        foreach ($companyIds as $companyId) {
            $owned = DB::table('tax_groups')->get(['company_id', 'code', 'tax_category'])
                ->filter(fn (stdClass $group): bool => $this->ownerId($group->company_id) === $companyId);
            $defaultCodes = collect(self::GROUPS)->keys()->flatMap(fn (string $code): array => [$code, "{$code}-C{$companyId}"]);

            if ($owned->pluck('code')->intersect($defaultCodes)->isNotEmpty()) {
                continue;
            }

            foreach (self::GROUPS as $code => $group) {
                $isVat = $group['tax_category'] === 'vat';
                $rules = array_filter($group['rules'], fn (array $rule): bool => isset($accountIds[$rule[4]]));

                if ($rules === [] || ($isVat && $owned->contains('tax_category', 'vat'))) {
                    continue;
                }

                $this->createGroup($companyId, $code, $group, $rules, $accountIds, (string) $effectiveFrom, ! ($isVat && $this->hasPosTerminal($companyId)));
            }
        }
    }

    /**
     * @param  array{name: string, tax_category: string, description: string, ...}  $group
     * @param  array<int, array{string, string, string, string, string, bool, bool}>  $rules
     * @param  array<int|string, int>  $accountIds
     */
    private function createGroup(int $companyId, string $code, array $group, array $rules, array $accountIds, string $effectiveFrom, bool $isActive): void
    {
        $timestamps = ['created_at' => now(), 'updated_at' => now()];
        $groupId = DB::table('tax_groups')->insertGetId([
            'ulid' => PublicUlidColumn::generate(),
            'company_id' => $companyId,
            'code' => $code,
            'name' => $group['name'],
            'tax_category' => $group['tax_category'],
            'description' => $group['description'],
            'is_active' => $isActive,
            ...$timestamps,
        ]);

        foreach ($rules as [$ruleCode, $name, $taxType, $rate, $accountCode, $isWithholding, $isCreditable]) {
            DB::table('tax_rules')->insert([
                'ulid' => PublicUlidColumn::generate(),
                'company_id' => $companyId,
                'tax_group_id' => $groupId,
                'code' => $ruleCode,
                'name' => $name,
                'tax_type' => $taxType,
                'rate_percent' => $rate,
                'is_withholding' => $isWithholding,
                'is_creditable' => $isCreditable,
                'account_id' => $accountIds[$accountCode],
                'effective_from' => $effectiveFrom,
                'is_active' => true,
                ...$timestamps,
            ]);
        }
    }

    /**
     * @return array<int|string, int>
     */
    private function accountIds(): array
    {
        $accounts = DB::table('accounts')
            ->join('coa_versions', 'coa_versions.id', '=', 'accounts.coa_version_id')
            ->where('coa_versions.status', 'active')
            ->where('accounts.is_active', true)
            ->orderByDesc('accounts.coa_version_id')
            ->select('accounts.id');
        $accountIds = [];

        foreach (self::ACCOUNTS as $code => $settingKey) {
            $configuredId = (int) DB::table('settings')->where('key', $settingKey)->value('value');
            $accountIds[$code] = $accounts->clone()->where('accounts.id', $configuredId)->value('id')
                ?? $accounts->clone()->where('accounts.code', (string) $code)->value('id');
        }

        return array_map('intval', array_filter($accountIds));
    }

    /**
     * Perusahaan pemilik dokumen yang merujuk grup ini atau salah satu aturannya.
     *
     * @return Collection<int, int>
     */
    private function referencingCompanyIds(int $groupId): Collection
    {
        $companyIds = collect();

        foreach (self::REFERENCES as $table => [$columns, $parent, $parentKey]) {
            $companyIds->push(...DB::table($table)
                ->when($parent !== null, fn (Builder $query) => $query->join($parent, "{$parent}.id", '=', "{$table}.{$parentKey}"))
                ->where(function (Builder $query) use ($table, $columns, $groupId): void {
                    foreach ($columns as $column) {
                        $column === 'tax_group_id'
                            ? $query->orWhere("{$table}.tax_group_id", $groupId)
                            : $query->orWhereIn("{$table}.tax_rule_id", DB::table('tax_rules')->where('tax_group_id', $groupId)->select('id'));
                    }
                })
                ->distinct()
                ->pluck(($parent ?? $table) . '.company_id'));
        }

        return $companyIds->map(fn (mixed $companyId): int => $this->ownerId($companyId))->unique()->values();
    }

    private function hasPosTerminal(int $companyId): bool
    {
        return DB::table('pos_terminals')->where('company_id', $companyId)->exists();
    }

    /**
     * Baris tanpa perusahaan milik perusahaan default (selaras CompanyQueryScope).
     */
    private function ownerId(int|string|null $companyId): int
    {
        return (int) ($companyId ?? DB::table('companies')->orderByDesc('is_default')->orderBy('id')->value('id'));
    }
};
