<?php

use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Akun Giro Mundur (T7B1-PR4, #1585) pada instalasi yang sudah ada:
 *
 * 1. Membuat akun 11150 (Post-Dated Checks Receivable, di bawah 11000) dan 21170
 *    (Post-Dated Checks Payable, di bawah 21000) pada COA "COA 2026 Enhanced" secara
 *    idempoten. Keduanya `is_cash_flow = false` (PSAK 2: penerimaan/penerbitan giro adalah
 *    reklasifikasi AR/AP non-kas; arus kas baru timbul saat giro cair ke bank).
 *    CoaSeeder::ensurePostDatedCheckAccounts() melakukan hal yang sama untuk instalasi baru.
 * 2. Menautkan setting `giro_receivable_account_id` / `giro_payable_account_id` HANYA bila
 *    masih kosong (nilai admin dipertahankan).
 */
return new class extends Migration
{
    private const COA_VERSION_NAME = 'COA 2026 Enhanced';

    /**
     * @var array<string, array{parent: string, attributes: array<string, mixed>}>
     */
    private const ACCOUNTS = [
        'giro_receivable_account_id' => [
            'parent' => '11000',
            'attributes' => [
                'code' => '11150',
                'name' => 'Post-Dated Checks Receivable',
                'type' => 'asset',
                'sub_type' => 'current_asset',
                'normal_balance' => 'debit',
                'level' => 3,
                'is_cash_flow' => false,
            ],
        ],
        'giro_payable_account_id' => [
            'parent' => '21000',
            'attributes' => [
                'code' => '21170',
                'name' => 'Post-Dated Checks Payable',
                'type' => 'liability',
                'sub_type' => 'current_liability',
                'normal_balance' => 'credit',
                'level' => 3,
                'is_cash_flow' => false,
            ],
        ],
    ];

    public function up(): void
    {
        $coaVersionId = $this->coaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        foreach (self::ACCOUNTS as $settingKey => $definition) {
            $accountId = $this->ensureAccount($coaVersionId, $definition);

            if ($accountId !== null) {
                $this->linkSettingIfBlank($settingKey, $accountId);
            }
        }
    }

    public function down(): void
    {
        $coaVersionId = $this->coaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        foreach (self::ACCOUNTS as $settingKey => $definition) {
            $accountId = DB::table('accounts')
                ->where('coa_version_id', $coaVersionId)
                ->where('code', $definition['attributes']['code'])
                ->value('id');

            if ($accountId === null) {
                continue;
            }

            DB::table('settings')
                ->where('key', $settingKey)
                ->where('value', (string) $accountId)
                ->update(['value' => null, 'updated_at' => now()]);

            $inUse = DB::table('journal_entry_lines')->where('account_id', $accountId)->exists()
                || DB::table('post_dated_checks')->where('bank_account_id', $accountId)->exists()
                || DB::table('accounts')->where('parent_id', $accountId)->exists();

            if (! $inUse) {
                DB::table('accounts')->where('id', $accountId)->delete();
            }
        }
    }

    private function coaVersionId(): ?int
    {
        $id = DB::table('coa_versions')->where('name', self::COA_VERSION_NAME)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  array{parent: string, attributes: array<string, mixed>}  $definition
     */
    private function ensureAccount(int $coaVersionId, array $definition): ?int
    {
        $existingId = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $definition['attributes']['code'])
            ->value('id');

        if ($existingId !== null) {
            return (int) $existingId;
        }

        $parentId = DB::table('accounts')
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $definition['parent'])
            ->value('id');

        if ($parentId === null) {
            return null;
        }

        return (int) DB::table('accounts')->insertGetId([
            // Kolom ulid ditambah migrasi 2026_12_31_000015; ada saat up() dijalankan ulang.
            ...(Schema::hasColumn('accounts', 'ulid') ? ['ulid' => PublicUlidColumn::generate()] : []),
            ...$definition['attributes'],
            'coa_version_id' => $coaVersionId,
            'parent_id' => $parentId,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function linkSettingIfBlank(string $settingKey, int $accountId): void
    {
        $setting = DB::table('settings')->where('key', $settingKey)->first();

        if ($setting === null) {
            DB::table('settings')->insert([
                'group' => 'accounting',
                'key' => $settingKey,
                'value' => (string) $accountId,
                'type' => 'string',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        if ($setting->value !== null && trim((string) $setting->value) !== '') {
            return;
        }

        DB::table('settings')
            ->where('key', $settingKey)
            ->update(['value' => (string) $accountId, 'updated_at' => now()]);
    }
};
