<?php

use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Akun 21320 Customer Down Payments pada instalasi yang sudah ada (#2096).
 *
 * 1. Dibuat di setiap versi COA yang punya 21000 (liabilitas) dan belum punya 21320, apa pun nama versinya. Dilewati
 *    bila 21000 sendiri sudah berisi jurnal posted, karena akun berjurnal tidak boleh berubah menjadi akun kelompok.
 * 2. Akun 21320 yang sudah ada tidak pernah diubah.
 * 3. Setting `customer_down_payment_account_id` hanya diisi bila kosong, dan hanya bila 21320 di COA aktif adalah
 *    liabilitas aktif tanpa anak. Selain itu setting dibiarkan kosong untuk diisi admin.
 *
 * CoaSeeder dan CompanyBootstrapService melakukan hal yang sama untuk instalasi baru.
 */
return new class extends Migration
{
    private const SETTING_KEY = 'customer_down_payment_account_id';

    private const PARENT_CODE = '21000';

    private const ACCOUNT = [
        'code' => '21320',
        'name' => 'Customer Down Payments',
        'type' => 'liability',
        'sub_type' => 'current_liability',
        'normal_balance' => 'credit',
        'level' => 3,
    ];

    public function up(): void
    {
        foreach (DB::table('coa_versions')->orderBy('id')->pluck('id') as $coaVersionId) {
            $this->ensureAccount((int) $coaVersionId);
        }

        $accountId = $this->activeCoaAccountId();

        if ($accountId !== null) {
            $this->linkSettingIfBlank($accountId);
        }
    }

    public function down(): void
    {
        $linkableIds = DB::table('accounts')->where('code', self::ACCOUNT['code'])->pluck('id');

        DB::table('settings')
            ->where('key', self::SETTING_KEY)
            ->whereIn('value', $linkableIds->map(fn (mixed $id): string => (string) $id)->all())
            ->update(['value' => null, 'updated_at' => now()]);

        // Hanya akun yang bentuknya persis buatan up(); 21320 milik admin dibiarkan.
        $createdIds = DB::table('accounts')
            ->where(self::ACCOUNT)
            ->whereIn('parent_id', DB::table('accounts')->select('id')->where('code', self::PARENT_CODE))
            ->pluck('id');

        foreach ($createdIds as $accountId) {
            if (! $this->isInUse((int) $accountId)) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }

    private function ensureAccount(int $coaVersionId): void
    {
        $accounts = DB::table('accounts')->where('coa_version_id', $coaVersionId);

        if ((clone $accounts)->where('code', self::ACCOUNT['code'])->exists()) {
            return;
        }

        $parentId = (clone $accounts)
            ->where('code', self::PARENT_CODE)
            ->where('type', self::ACCOUNT['type'])
            ->value('id');

        if ($parentId === null || $this->hasPostedLines((int) $parentId)) {
            return;
        }

        DB::table('accounts')->insert([
            ...self::ACCOUNT,
            'ulid' => PublicUlidColumn::generate(),
            'coa_version_id' => $coaVersionId,
            'parent_id' => $parentId,
            'is_active' => true,
            'is_cash_flow' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function hasPostedLines(int $accountId): bool
    {
        return DB::table('journal_entry_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
            ->where('journal_entry_lines.account_id', $accountId)
            ->where('journal_entries.status', 'posted')
            ->exists();
    }

    /**
     * Akun 21320 di COA aktif yang tahun fiskalnya memuat hari ini, selain itu COA aktif terbaru. Null bila akun itu
     * bukan liabilitas aktif tanpa anak: akun COA lain tidak dicari, karena posting tetap memakai kode yang sama.
     */
    private function activeCoaAccountId(): ?int
    {
        $today = now()->toDateString();

        $coaVersionId = DB::table('coa_versions')
            ->leftJoin('fiscal_years', 'fiscal_years.id', '=', 'coa_versions.fiscal_year_id')
            ->where('coa_versions.status', 'active')
            ->orderByRaw('CASE WHEN fiscal_years.start_date <= ? AND fiscal_years.end_date >= ? THEN 0 ELSE 1 END', [$today, $today])
            ->orderByDesc('fiscal_years.start_date')
            ->orderByDesc('coa_versions.id')
            ->value('coa_versions.id');

        if ($coaVersionId === null) {
            return null;
        }

        $accountId = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->where('code', self::ACCOUNT['code'])
            ->where('type', self::ACCOUNT['type'])
            ->where('is_active', true)
            ->value('id');

        if ($accountId === null || DB::table('accounts')->where('parent_id', $accountId)->exists()) {
            return null;
        }

        return (int) $accountId;
    }

    private function linkSettingIfBlank(int $accountId): void
    {
        $setting = DB::table('settings')->where('key', self::SETTING_KEY)->first();

        if ($setting === null) {
            DB::table('settings')->insert([
                'group' => 'accounting',
                'key' => self::SETTING_KEY,
                'value' => (string) $accountId,
                'type' => 'string',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        if (trim((string) $setting->value) === '') {
            DB::table('settings')
                ->where('key', self::SETTING_KEY)
                ->update(['value' => (string) $accountId, 'updated_at' => now()]);
        }
    }

    /**
     * Dirujuk foreign key mana pun ke `accounts` (jurnal, aturan pajak, pemetaan akun, akun anak) atau setting akun lain.
     */
    private function isInUse(int $accountId): bool
    {
        $references = DB::table('information_schema.KEY_COLUMN_USAGE')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('REFERENCED_TABLE_SCHEMA', DB::getDatabaseName())
            ->where('REFERENCED_TABLE_NAME', 'accounts')
            ->get(['TABLE_NAME as table_name', 'COLUMN_NAME as column_name']);

        foreach ($references as $reference) {
            if (DB::table($reference->table_name)->where($reference->column_name, $accountId)->exists()) {
                return true;
            }
        }

        return DB::table('settings')
            ->where('key', 'like', '%\_account\_id')
            ->where('value', (string) $accountId)
            ->exists();
    }
};
