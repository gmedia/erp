<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Konversi `target_url` numerik di payload notifikasi menjadi URL ULID (#817, T5A-PR1).
 *
 * Idempoten dan aman dijalankan ulang di setiap gelombang Track 5A: hanya path
 * yang tabelnya sudah ada dan sudah memiliki kolom `ulid` yang diubah. Baris yang
 * sudah ber-ULID, entitasnya terhapus, atau tabelnya belum bermigrasi dibiarkan.
 */
class NotificationTargetUrlUlidMigrator
{
    /**
     * @var array<string, bool>
     */
    private static array $ulidTables = [];

    /**
     * Prefiks path SPA => tabel entitas.
     *
     * @var array<string, string>
     */
    public const PATH_TABLES = [
        '/assets' => 'assets',
        '/vehicle-loans' => 'vehicle_loans',
        '/hr/leaves' => 'leave_requests',
        '/hr/overtime' => 'overtime_requests',
        '/hr/payroll-runs' => 'payroll_runs',
        '/petty-cash' => 'petty_cash_transactions',
        '/cash-advances' => 'cash_advances',
        '/expense-claims' => 'expense_claims',
        '/manufacturing/production-orders' => 'production_orders',
        '/projects/timesheets' => 'project_timesheets',
        '/accounting/intercompany' => 'intercompany_transactions',
        '/customers' => 'customers',
        '/suppliers' => 'suppliers',
        '/products' => 'products',
        '/warehouses' => 'warehouses',
        '/branches' => 'branches',
        '/departments' => 'departments',
        '/positions' => 'positions',
        '/employees' => 'employees',
        '/users' => 'users',
        '/customer-invoices' => 'customer_invoices',
        '/ar-receipts' => 'ar_receipts',
        '/credit-notes' => 'credit_notes',
        '/supplier-bills' => 'supplier_bills',
        '/ap-payments' => 'ap_payments',
        '/purchase-orders' => 'purchase_orders',
        '/purchase-requests' => 'purchase_requests',
        '/goods-receipts' => 'goods_receipts',
        '/supplier-returns' => 'supplier_returns',
        '/journal-entries' => 'journal_entries',
        '/recurring-journals' => 'recurring_journals',
        '/period-closings' => 'period_closings',
        '/bank-reconciliations' => 'bank_reconciliations',
    ];

    /**
     * @return int jumlah notifikasi yang diperbarui
     */
    public static function migrate(int $chunkSize = 500): int
    {
        if (! Schema::hasTable('notifications')) {
            return 0;
        }

        self::$ulidTables = [];
        $updated = 0;

        DB::table('notifications')
            ->where('data', 'like', '%target_url%')
            ->chunkById(max(1, $chunkSize), function ($rows) use (&$updated): void {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->data, true);
                    $url = is_array($data) ? ($data['target_url'] ?? null) : null;

                    if (! is_string($url)) {
                        continue;
                    }

                    $converted = self::convert($url);

                    if ($converted === null || $converted === $url) {
                        continue;
                    }

                    $data['target_url'] = $converted;

                    DB::table('notifications')
                        ->where('id', $row->id)
                        ->update(['data' => json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]);

                    $updated++;
                }
            }, 'id');

        return $updated;
    }

    /**
     * URL ULID hasil konversi, atau null bila tidak ada yang perlu diubah.
     */
    public static function convert(string $url): ?string
    {
        if (preg_match('#^(?<prefix>/[a-z0-9\-/]+?)/(?<id>\d+)(?<suffix>[?\#].*)?$#', $url, $m) !== 1) {
            return null;
        }

        $table = self::PATH_TABLES[$m['prefix']] ?? null;

        if ($table === null || ! self::tableHasUlid($table)) {
            return null;
        }

        $ulid = DB::table($table)->where('id', (int) $m['id'])->value('ulid');

        if (! is_string($ulid) || $ulid === '') {
            return null;
        }

        return $m['prefix'] . '/' . $ulid . ($m['suffix'] ?? '');
    }

    private static function tableHasUlid(string $table): bool
    {
        return self::$ulidTables[$table] ??= Schema::hasTable($table) && Schema::hasColumn($table, 'ulid');
    }
}
