<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\PostStockAdjustmentJournalAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Actions\Pos\ClosePosShiftAction;
use App\Actions\Pos\ConfirmPosPaymentAction;
use App\Actions\Pos\CreatePosOrderAction;
use App\Actions\Pos\IssuePosTaxDocumentAction;
use App\Actions\Pos\OpenPosShiftAction;
use App\Actions\Pos\ReconcilePosStockVarianceAction;
use App\Actions\Pos\RefundPosOrderAction;
use App\Actions\Pos\SyncOfflinePosOrderAction;
use App\Actions\Pos\VoidPosOrderAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Position;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Data demo POS ritel native (T6C-POS-PR14, #1271; blueprint §7.2).
 *
 * Seluruh transaksi dibentuk lewat action produksi agar jurnal GL seimbang, HPP mengikuti kartu
 * stok, dan aturan SoD benar-benar dijalankan:
 * - Terminal utama memiliki shift `closed` lengkap dengan Z-Report + jurnal selisih kas, lalu satu
 *   shift `open` untuk transaksi berjalan.
 * - Terminal kedua memiliki shift pembuka `closed` dengan selisih kurang di atas ambang yang
 *   disetujui supervisor berbeda user (jurnal Dr 52220 / Cr 11140), lalu shift `closing_review`
 *   karena selisih kas berikutnya menunggu persetujuan.
 * - Terminal ketiga `POS-JKT-03` tidak aktif dan belum terikat perangkat (stage terminal cadangan).
 * - Shift berjalan memuat pesanan Digunggung tunai & QRIS, B2B `standard_tax_invoice` tertaut
 *   Faktur Pajak, open bill, pesanan `cancelled` dan `voided`, refund retur produk ber-SoD, serta
 *   antrean `PosStockVariance` pada status `pending_review`, `resolved_via_receipt`, dan
 *   `resolved_via_stocktake`.
 *
 * Isolasi cabang & gudang: seluruh terminal demo memakai cabang `Jakarta Selatan` dan gudang toko
 * khusus `GERAI-JKT` (`Gudang Gerai Sudirman`). Gudang `MAIN` tidak pernah disentuh sehingga kartu
 * stok GL `11300` pada tanggal 1–21 setiap bulan (W7-04) tetap konsisten. Karyawan `EMP-000009`
 * diselaraskan dengan `PayrollSampleDataSeeder` (cabang `Jakarta Selatan`, telepon `081234567821`)
 * agar token kasir tidak pernah jatuh ke `403 pos.terminal_access_denied`.
 *
 * Stok awal rak memakai penyesuaian deterministik `SA-YYYY-000201` (8–12 unit) dan replenishment
 * rekonsiliasi memakai `SA-YYYY-000202`; keduanya berada di luar pola `SA-____-00000_` /
 * `SA-____-0001__` milik `StockMovementSampleDataSeeder` sehingga `db:seed` kedua tidak pernah
 * menghapus-dan-menyisip-ulang movement di belakang penjualan POS (balance_after negatif).
 *
 * Seluruh timestamp shift/pesanan dijangkarkan pada tanggal posting efektif
 * (`ResolveEffectivePostingDateAction`) dan tidak ada backdating mentah `journal_entries.entry_date`.
 *
 * Idempoten: seluruh kunci idempotensi deterministik bergaya produksi (`pos-jkt-01:...`); seed ulang
 * mengembalikan dokumen yang sama tanpa membuat jurnal atau mutasi stok kedua. Baris lama berprefiks
 * `demo-pos:` dibersihkan di awal agar re-run 100% idempoten. Tidak ada merek/tenant hardcoded;
 * perusahaan, cabang, gudang, produk, pelanggan, akun, dan pengguna diambil dari data yang sudah ada.
 */
class DemoPosRetailSeeder extends Seeder
{
    private const TERMINAL_PRIMARY_CODE = 'POS-JKT-01';

    private const TERMINAL_SECONDARY_CODE = 'POS-JKT-02';

    private const TERMINAL_RESERVE_CODE = 'POS-JKT-03';

    /**
     * Cabang toko demo. Selaras `PayrollSampleDataSeeder::RUN_BRANCH_NAME`; fallback ke cabang
     * pertama bila data referensi tidak tersedia.
     */
    private const BRANCH_NAME = 'Jakarta Selatan';

    private const WAREHOUSE_STORE_CODE = 'GERAI-JKT';

    private const WAREHOUSE_STORE_NAME = 'Gudang Gerai Sudirman';

    private const PRIMARY_OPENING_KEY = 'pos-jkt-01:shift:01:open';

    private const PRIMARY_CLOSING_KEY = 'pos-jkt-01:shift:01:close';

    private const PRIMARY_CURRENT_KEY = 'pos-jkt-01:shift:02:open';

    private const SECONDARY_OPENING_KEY = 'pos-jkt-02:shift:01:open';

    private const SECONDARY_CLOSING_KEY = 'pos-jkt-02:shift:01:close';

    private const SECONDARY_APPROVED_OPENING_KEY = 'pos-jkt-02:shift:00:open';

    private const SECONDARY_APPROVED_CLOSING_KEY = 'pos-jkt-02:shift:00:close';

    /**
     * Nomor penyesuaian stok demo (W7-17: 6 digit < 900000). Rentang 0002xx sengaja dipilih agar
     * tidak pernah cocok dengan pola hapus-ulang `StockMovementSampleDataSeeder`.
     */
    private const INITIAL_STOCK_NUMBER = 'SA-%d-000201';

    private const REPLENISHMENT_NUMBER = 'SA-%d-000202';

    private const INITIAL_STOCK_MARKER = 'Penyesuaian saldo awal stok rak gerai ritel.';

    private const REPLENISHMENT_MARKER = 'Penerimaan stok fisik susulan untuk rekonsiliasi selisih POS.';

    /**
     * Stok awal rak moderat per produk unggulan (8–12 unit).
     *
     * @var array<string, string>
     */
    private const INITIAL_STOCK_QUANTITIES = [
        'EL-PER-001' => '10.00',
        'EL-PER-002' => '9.00',
        'FG-FURN-002' => '8.00',
    ];

    /**
     * Selisih kas shift utama di bawah ambang: ditutup langsung dengan jurnal selisih lebih kas.
     */
    private const PRIMARY_OVERAGE = '1500.00';

    /**
     * Selisih kas shift kedua di atas ambang default (Rp50.000) sehingga menunggu persetujuan.
     */
    private const SECONDARY_SHORTAGE = '75000.00';

    /**
     * Selisih kurang shift pembuka terminal kedua, disetujui supervisor berbeda user sehingga
     * `approveVariance` memposting jurnal Dr 52220 / Cr 11140.
     */
    private const SECONDARY_APPROVED_SHORTAGE = '60000.00';

    /**
     * Tanggal posting efektif (Y-m-d) seluruh dokumen demo pada run ini.
     */
    private string $postingDate = '';

    public function run(): void
    {
        $company = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($company === null) {
            return;
        }

        $branch = Branch::query()
            ->where('name', self::BRANCH_NAME)
            ->orderBy('id')
            ->first()
            ?? Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $warehouse = Warehouse::query()->updateOrCreate(
            ['branch_id' => (int) $branch->id, 'code' => self::WAREHOUSE_STORE_CODE],
            ['name' => self::WAREHOUSE_STORE_NAME],
        );

        $coaVersionId = DemoCalendar::currentCoaVersionId() ?? $this->activeCoaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        $postingDate = app(ResolveEffectivePostingDateAction::class)
            ->execute(now(), (int) $company->id);

        $this->postingDate = $postingDate ?? now()->toDateString();

        $cashDrawerAccountId = $this->resolveAccountId($coaVersionId, 'pos_cash_register_default_account_id', '11140');
        $bankAccountId = $this->accountIdByCode($coaVersionId, '11110')
            ?? $this->accountIdByCode($coaVersionId, '11120')
            ?? $this->accountIdByCode($coaVersionId, '11100');

        if ($cashDrawerAccountId === null || $bankAccountId === null) {
            return;
        }

        $this->purgeLegacyDemoRows((int) $company->id);

        $this->ensurePosEmployee(
            'EMP-000009',
            'Siti Nurhaliza',
            'siti.nurhaliza@example.com',
            '081234567821',
            (int) $company->id,
            (int) $branch->id,
            DemoMasterData::DEPARTMENT_SALES,
            DemoMasterData::POSITION_LEAD,
            11000000,
        );

        $cashier = $this->ensurePosUser(
            'siti.nurhaliza@example.com',
            'Siti Nurhaliza',
            'EMP-000009',
            ['pos.operate'],
        );
        $supervisor = $this->ensurePosUser(
            'rina.kartika@example.com',
            'Rina Kartika',
            'EMP-000001',
            [
                'pos.operate',
                'pos.terminal.view',
                'pos.terminal.manage',
                'pos.shift.view',
                'pos.shift.approve_variance',
                'pos.order.view',
                'pos.order.approve_void_refund',
                'pos.stock_variance.view',
                'pos.stock_variance.reconcile',
                'view_all_branches',
            ],
        );

        if ($cashier === null || $supervisor === null) {
            return;
        }

        $walkinCustomerId = Customer::query()
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->value('id');

        $primary = $this->ensureTerminal(
            (int) $company->id,
            (int) $branch->id,
            (int) $warehouse->id,
            $cashDrawerAccountId,
            self::TERMINAL_PRIMARY_CODE,
            'Kasir Utama Gerai Sudirman',
            true,
            $walkinCustomerId !== null ? (int) $walkinCustomerId : null,
        );
        $secondary = $this->ensureTerminal(
            (int) $company->id,
            (int) $branch->id,
            (int) $warehouse->id,
            $cashDrawerAccountId,
            self::TERMINAL_SECONDARY_CODE,
            'Kasir Kedua Gerai Sudirman',
            false,
            $walkinCustomerId !== null ? (int) $walkinCustomerId : null,
        );
        $this->ensureTerminal(
            (int) $company->id,
            (int) $branch->id,
            (int) $warehouse->id,
            $cashDrawerAccountId,
            self::TERMINAL_RESERVE_CODE,
            'Kasir Cadangan Gerai Sudirman',
            false,
            $walkinCustomerId !== null ? (int) $walkinCustomerId : null,
            false,
            false,
        );

        $this->ensureInitialStock($warehouse, $cashier, $supervisor);

        $products = $this->retailProducts((int) $warehouse->id);

        if ($products === []) {
            return;
        }

        $this->seedClosedShift($primary, $cashier, $supervisor, $bankAccountId, $products);
        $this->seedApprovedShortageShift($secondary, $cashier, $supervisor, $bankAccountId, $products);
        $this->seedClosingReviewShift($secondary, $cashier, $bankAccountId, $products);
        $this->seedCurrentShift($primary, $cashier, $supervisor, $bankAccountId, $products);
    }

    private function activeCoaVersionId(): ?int
    {
        $id = CoaVersion::query()
            ->where('status', 'active')
            ->orderByDesc('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function accountIdByCode(int $coaVersionId, string $code): ?int
    {
        $id = Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', $code)
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    private function resolveAccountId(int $coaVersionId, string $settingKey, string $fallbackCode): ?int
    {
        $configured = Setting::get($settingKey);

        if (is_scalar($configured) && ctype_digit((string) $configured)) {
            $exists = Account::query()->whereKey((int) $configured)->exists();

            if ($exists) {
                return (int) $configured;
            }
        }

        return $this->accountIdByCode($coaVersionId, $fallbackCode);
    }

    /**
     * Hapus baris demo versi lama yang masih memakai kunci `demo-pos:` agar re-run tidak
     * menggandakan shift/pesanan demo. Hanya baris buatan seeder ini yang disentuh.
     */
    private function purgeLegacyDemoRows(int $companyId): void
    {
        $legacyShifts = DB::table('pos_shifts')
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', 'like', 'demo-pos:%')
            ->pluck('id')
            ->all();
        $legacyOrders = DB::table('pos_orders')
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', 'like', 'demo-pos:%')
            ->pluck('id')
            ->all();
        $legacyRefunds = DB::table('pos_refunds')
            ->where('company_id', $companyId)
            ->where('client_idempotency_key', 'like', 'demo-pos:%')
            ->pluck('id')
            ->all();

        if ($legacyShifts === [] && $legacyOrders === [] && $legacyRefunds === []) {
            return;
        }

        $varianceIds = $legacyOrders === [] ? [] : DB::table('pos_stock_variances')
            ->whereIn('pos_order_id', $legacyOrders)
            ->pluck('id')
            ->all();
        $orderItemIds = $legacyOrders === [] ? [] : DB::table('pos_order_items')
            ->whereIn('pos_order_id', $legacyOrders)
            ->pluck('id')
            ->all();

        // Alokasi lot & mutasi stok POS bersifat polymorphic (tanpa FK), jadi dibersihkan manual.
        DB::table('document_lot_allocations')
            ->where(fn ($query) => $query
                ->where(fn ($inner) => $inner
                    ->where('document_item_type', 'pos_order_items')
                    ->whereIn('document_item_id', $orderItemIds))
                ->orWhere(fn ($inner) => $inner
                    ->where('document_item_type', 'pos_stock_variances')
                    ->whereIn('document_item_id', $varianceIds)))
            ->delete();

        DB::table('stock_movements')
            ->where(fn ($query) => $query
                ->where(fn ($inner) => $inner
                    ->where('reference_type', PosOrder::class)
                    ->whereIn('reference_id', $legacyOrders))
                ->orWhere(fn ($inner) => $inner
                    ->where('reference_type', PosStockVariance::class)
                    ->whereIn('reference_id', $varianceIds))
                ->orWhere(fn ($inner) => $inner
                    ->where('reference_type', PosRefund::class)
                    ->whereIn('reference_id', $legacyRefunds)))
            ->delete();

        DB::table('pos_refund_items')->whereIn('pos_refund_id', $legacyRefunds)->delete();
        DB::table('pos_refunds')->whereIn('id', $legacyRefunds)->delete();
        DB::table('pos_stock_variances')->whereIn('id', $varianceIds)->delete();
        DB::table('pos_payments')->whereIn('pos_order_id', $legacyOrders)->delete();
        DB::table('pos_order_items')->whereIn('pos_order_id', $legacyOrders)->delete();
        DB::table('pos_orders')->whereIn('id', $legacyOrders)->delete();
        DB::table('pos_cash_movements')->whereIn('pos_shift_id', $legacyShifts)->delete();
        DB::table('pos_shifts')->whereIn('id', $legacyShifts)->delete();

        // Jurnal POS kini tidak lagi direferensikan baris POS mana pun (tax_invoices nullOnDelete).
        $journalIds = DB::table('journal_entries')
            ->where(fn ($query) => $query
                ->where(fn ($inner) => $inner
                    ->where('source_type', PosOrder::class)
                    ->whereIn('source_id', $legacyOrders))
                ->orWhere(fn ($inner) => $inner
                    ->where('source_type', PosShift::class)
                    ->whereIn('source_id', $legacyShifts))
                ->orWhere(fn ($inner) => $inner
                    ->where('source_type', PosRefund::class)
                    ->whereIn('source_id', $legacyRefunds))
                ->orWhere(fn ($inner) => $inner
                    ->where('source_type', PosStockVariance::class)
                    ->whereIn('source_id', $varianceIds)))
            ->pluck('id')
            ->all();

        if ($journalIds !== []) {
            DB::table('journal_entry_lines')->whereIn('journal_entry_id', $journalIds)->delete();
            DB::table('journal_entries')->whereIn('id', $journalIds)->delete();
        }

        // Penyesuaian stok replenishment versi lama (nomor SA-YYYY-0000xx) ikut dibersihkan.
        $legacyAdjustments = DB::table('stock_adjustments')
            ->where('notes', self::REPLENISHMENT_MARKER)
            ->where('adjustment_number', 'not like', 'SA-____-0002%')
            ->pluck('id')
            ->all();

        if ($legacyAdjustments === []) {
            return;
        }

        $adjustmentJournalIds = DB::table('journal_entries')
            ->where('source_type', StockAdjustment::class)
            ->whereIn('source_id', $legacyAdjustments)
            ->pluck('id')
            ->all();
        $adjustmentItemIds = DB::table('stock_adjustment_items')
            ->whereIn('stock_adjustment_id', $legacyAdjustments)
            ->pluck('id')
            ->all();

        DB::table('document_lot_allocations')
            ->where('document_item_type', 'stock_adjustment_items')
            ->whereIn('document_item_id', $adjustmentItemIds)
            ->delete();
        DB::table('stock_movements')
            ->where('reference_type', StockAdjustment::class)
            ->whereIn('reference_id', $legacyAdjustments)
            ->delete();
        DB::table('stock_adjustment_items')->whereIn('stock_adjustment_id', $legacyAdjustments)->delete();
        DB::table('stock_adjustments')->whereIn('id', $legacyAdjustments)->delete();

        if ($adjustmentJournalIds !== []) {
            DB::table('journal_entry_lines')->whereIn('journal_entry_id', $adjustmentJournalIds)->delete();
            DB::table('journal_entries')->whereIn('id', $adjustmentJournalIds)->delete();
        }
    }

    /**
     * Pastikan karyawan kasir tersedia sebelum seeder penggajian berjalan. Baris yang sama akan
     * dipakai ulang oleh seeder penggajian (`firstOrCreate` berdasarkan kode karyawan), sehingga
     * kode tetap berurutan dan tidak ada karyawan ganda. Cabang & telepon diselaraskan dengan
     * `PayrollSampleDataSeeder` agar `EMP-000009` tidak pernah hijrah ke Kantor Pusat.
     */
    private function ensurePosEmployee(
        string $employeeCode,
        string $name,
        string $email,
        string $phone,
        int $companyId,
        int $branchId,
        string $departmentName,
        string $positionName,
        int $salary,
    ): Employee {
        $employee = Employee::query()->firstOrCreate(
            ['employee_id' => $employeeCode],
            ['name' => $name, 'email' => $email, 'phone' => $phone, 'user_id' => null],
        );

        if ($employee->phone === null || $employee->phone === '') {
            $employee->forceFill(['phone' => $phone])->save();
        }

        Employment::query()->updateOrCreate(
            ['employee_id' => $employee->id, 'is_current' => true],
            [
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'department_id' => Department::query()->where('name', $departmentName)->value('id'),
                'position_id' => Position::query()->where('name', $positionName)->value('id'),
                'salary' => $salary,
                'hire_date' => now()->subYears(2)->toDateString(),
                'employment_status' => 'regular',
            ],
        );

        return $employee;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function ensurePosUser(string $email, string $name, string $employeeCode, array $permissions): ?User
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make('password'),
                'email_verified_at' => now(),
            ]);
        }

        $employee = Employee::query()->where('employee_id', $employeeCode)->first()
            ?? Employee::query()->where('user_id', $user->id)->first();

        if ($employee === null) {
            return null;
        }

        if ($employee->user_id === null) {
            $employee->forceFill(['user_id' => $user->id])->save();
        }

        $permissionIds = Permission::query()
            ->whereIn('name', $permissions)
            ->pluck('id')
            ->all();

        if ($permissionIds !== []) {
            $employee->permissions()->syncWithoutDetaching($permissionIds);
        }

        return $user->fresh();
    }

    private function ensureTerminal(
        int $companyId,
        int $branchId,
        int $warehouseId,
        int $cashDrawerAccountId,
        string $code,
        string $name,
        bool $requirePaymentProof,
        ?int $walkinCustomerId,
        bool $isActive = true,
        bool $bindDevice = true,
    ): PosTerminal {
        $terminal = PosTerminal::query()->firstOrNew([
            'company_id' => $companyId,
            'code' => $code,
        ]);

        $terminal->fill([
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'name' => $name,
            'cash_drawer_account_id' => $cashDrawerAccountId,
            'default_walkin_customer_id' => $walkinCustomerId,
            'payment_gateway_config_id' => null,
            'require_payment_proof' => $requirePaymentProof,
            'rounding_step' => 0,
            'receipt_header' => 'Terima kasih telah berbelanja di gerai kami.',
            'receipt_footer' => 'Barang dapat ditukar dalam 7 hari dengan struk asli.',
            'is_active' => $isActive,
        ]);

        if ($bindDevice) {
            if ($terminal->device_identity_hash === null) {
                $terminal->device_identity_hash = hash('sha256', 'pos-terminal:' . $companyId . ':' . $code);
            }
        } else {
            $terminal->device_identity_hash = null;
        }

        $terminal->save();

        return $terminal;
    }

    /**
     * Stok awal rak gudang toko. Nomor deterministik `SA-YYYY-000201` membuat seed ulang
     * mengembalikan baris yang sama tanpa menambah mutasi stok kedua.
     */
    private function ensureInitialStock(Warehouse $warehouse, User $cashier, User $supervisor): void
    {
        $number = sprintf(self::INITIAL_STOCK_NUMBER, (int) now()->format('Y'));

        if (StockAdjustment::query()->where('adjustment_number', $number)->exists()) {
            return;
        }

        $items = [];

        foreach (self::INITIAL_STOCK_QUANTITIES as $code => $quantity) {
            $product = Product::query()
                ->where('code', $code)
                ->where('status', 'active')
                ->first();

            if (! $product instanceof Product) {
                continue;
            }

            $items[] = [
                'product' => $product,
                'quantity' => $quantity,
                'unit_cost' => $this->productUnitCost($product),
            ];
        }

        if ($items === []) {
            return;
        }

        $this->createStockAdjustment(
            $number,
            self::INITIAL_STOCK_MARKER,
            $warehouse,
            $cashier,
            $supervisor,
            $items,
        );
    }

    /**
     * @param  list<array{product: Product, quantity: string, unit_cost: string}>  $items
     */
    private function createStockAdjustment(
        string $number,
        string $marker,
        Warehouse $warehouse,
        User $cashier,
        User $supervisor,
        array $items,
        string $adjustmentType = 'initial_stock',
    ): void {
        $adjustment = StockAdjustment::query()->create([
            'adjustment_number' => $number,
            'warehouse_id' => (int) $warehouse->id,
            'adjustment_date' => $this->postingDate,
            'adjustment_type' => $adjustmentType,
            'status' => 'approved',
            'notes' => $marker,
            'approved_by' => (int) $supervisor->id,
            'approved_at' => now(),
            'created_by' => (int) $cashier->id,
        ]);

        foreach ($items as $item) {
            $before = $this->currentStock((int) $item['product']->id, (int) $warehouse->id);
            $after = bcadd($before, $item['quantity'], 2);

            $adjustment->items()->create([
                'product_id' => (int) $item['product']->id,
                'unit_id' => (int) $item['product']->unit_id,
                'quantity_before' => $before,
                'quantity_adjusted' => $item['quantity'],
                'quantity_after' => $after,
                'unit_cost' => $item['unit_cost'],
                'total_cost' => bcmul($item['quantity'], $item['unit_cost'], 2),
                'reason' => $marker,
            ]);
        }

        app(StockPostingService::class)->postStockAdjustment($adjustment);
        app(PostStockAdjustmentJournalAction::class)->execute($adjustment);

        // `postStockAdjustment()` merebuild saldo berurutan `moved_at`, sehingga saldo posted bisa
        // berbeda dari prakiraan `currentStock()` saat baris dibuat. Selaraskan item dengan movement
        // posted agar `quantity_before`/`quantity_after` identik pada seed pertama dan kedua.
        $adjustment->load('items');

        foreach ($adjustment->items as $item) {
            $balanceAfter = StockMovement::query()
                ->where('reference_type', StockAdjustment::class)
                ->where('reference_id', (int) $adjustment->id)
                ->where('source_line_id', (int) $item->id)
                ->value('balance_after');

            if ($balanceAfter === null) {
                continue;
            }

            $balanceAfter = bcadd((string) $balanceAfter, '0', 2);

            $item->forceFill([
                'quantity_after' => $balanceAfter,
                'quantity_before' => bcsub($balanceAfter, (string) $item->quantity_adjusted, 2),
            ])->save();
        }
    }

    private function productUnitCost(Product $product): string
    {
        return bcadd((string) $product->cost, '0', 2);
    }

    /**
     * Produk ritel aktif yang memiliki harga jual. Stok awal rak sudah disiapkan lebih dulu sehingga
     * filter saldo gudang toko tidak pernah mengosongkan daftar produk demo.
     *
     * @return list<Product>
     */
    private function retailProducts(int $warehouseId): array
    {
        $preferred = ['EL-PER-001', 'EL-PER-002', 'FG-FURN-002'];

        $products = Product::query()
            ->whereIn('code', $preferred)
            ->orderBy('id')
            ->get()
            ->filter(fn (Product $product): bool => $product->status === 'active'
                && bccomp((string) $product->selling_price, '0.00', 2) > 0
                && bccomp($this->currentStock((int) $product->id, $warehouseId), '0.00', 2) > 0)
            ->values()
            ->all();

        if ($products !== []) {
            return $products;
        }

        return Product::query()
            ->where('status', 'active')
            ->where('selling_price', '>', 0)
            ->orderBy('id')
            ->limit(3)
            ->get()
            ->filter(fn (Product $product): bool => bccomp($this->currentStock((int) $product->id, $warehouseId), '0.00', 2) > 0)
            ->values()
            ->all();
    }

    /**
     * @param  list<Product>  $products
     */
    private function seedClosedShift(
        PosTerminal $terminal,
        User $cashier,
        User $supervisor,
        int $bankAccountId,
        array $products,
    ): void {
        $day = Carbon::parse($this->postingDate);

        $shift = $this->ensureShift(
            $terminal,
            self::PRIMARY_OPENING_KEY,
            $cashier,
            $bankAccountId,
            '500000.00',
            'Shift pagi gerai',
            $day->copy()->setTime(8, 0),
        );

        $cashOrder = $this->ensureOrder($terminal, self::PRIMARY_OPENING_KEY . ':order:01', [
            'transacted_at' => $day->copy()->setTime(8, 30)->format('Y-m-d H:i:s'),
            'items' => $this->itemsFromProducts($products, [0 => '2.00', 1 => '3.00']),
        ], $cashier);

        if ($cashOrder->status === PosOrder::STATUS_OPEN_BILL) {
            $this->payCash($terminal, $cashOrder, $cashier, '25000.00');
        }

        $qrisOrder = $this->ensureOrder($terminal, self::PRIMARY_OPENING_KEY . ':order:02', [
            'transacted_at' => $day->copy()->setTime(9, 15)->format('Y-m-d H:i:s'),
            'items' => $this->itemsFromProducts($products, [2 => '1.00']),
        ], $cashier);

        if ($qrisOrder->status === PosOrder::STATUS_OPEN_BILL) {
            $this->payNonCash($terminal, $qrisOrder, $cashier, PosPayment::METHOD_QRIS_STATIC, true);
        }

        $this->closeShift(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CLOSING_KEY,
            self::PRIMARY_OVERAGE,
            false,
            $day->copy()->setTime(11, 30),
            $supervisor,
        );
    }

    /**
     * Shift pembuka terminal kedua: selisih kurang di atas ambang, disetujui supervisor berbeda
     * user sehingga `approveVariance` berjalan dan memposting jurnal Dr 52220 / Cr 11140.
     *
     * @param  list<Product>  $products
     */
    private function seedApprovedShortageShift(
        PosTerminal $terminal,
        User $cashier,
        User $supervisor,
        int $bankAccountId,
        array $products,
    ): void {
        $day = Carbon::parse($this->postingDate);

        $exists = PosShift::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', self::SECONDARY_APPROVED_OPENING_KEY)
            ->exists();

        if (! $exists && PosShift::query()
            ->where('pos_terminal_id', (int) $terminal->id)
            ->whereIn('status', [PosShift::STATUS_OPEN, PosShift::STATUS_CLOSING_REVIEW])
            ->exists()) {
            return;
        }

        $shift = $this->ensureShift(
            $terminal,
            self::SECONDARY_APPROVED_OPENING_KEY,
            $cashier,
            $bankAccountId,
            '400000.00',
            'Shift pembuka gerai',
            $day->copy()->setTime(6, 30),
        );

        $order = $this->ensureOrder($terminal, self::SECONDARY_APPROVED_OPENING_KEY . ':order:01', [
            'transacted_at' => $day->copy()->setTime(6, 45)->format('Y-m-d H:i:s'),
            'items' => $this->itemsFromProducts($products, [0 => '1.00']),
        ], $cashier);

        if ($order->status === PosOrder::STATUS_OPEN_BILL) {
            $this->payCash($terminal, $order, $cashier);
        }

        $this->closeShift(
            $terminal,
            $shift,
            $cashier,
            self::SECONDARY_APPROVED_CLOSING_KEY,
            self::SECONDARY_APPROVED_SHORTAGE,
            true,
            $day->copy()->setTime(7, 30),
            $supervisor,
        );
    }

    /**
     * @param  list<Product>  $products
     */
    private function seedClosingReviewShift(PosTerminal $terminal, User $cashier, int $bankAccountId, array $products): void
    {
        $day = Carbon::parse($this->postingDate);

        $shift = $this->ensureShift(
            $terminal,
            self::SECONDARY_OPENING_KEY,
            $cashier,
            $bankAccountId,
            '400000.00',
            'Shift siang gerai',
            $day->copy()->setTime(8, 0),
        );

        $order = $this->ensureOrder($terminal, self::SECONDARY_OPENING_KEY . ':order:01', [
            'transacted_at' => $day->copy()->setTime(10, 30)->format('Y-m-d H:i:s'),
            'items' => $this->itemsFromProducts($products, [1 => '2.00']),
        ], $cashier);

        if ($order->status === PosOrder::STATUS_OPEN_BILL) {
            $this->payCash($terminal, $order, $cashier);
        }

        $this->closeShift(
            $terminal,
            $shift,
            $cashier,
            self::SECONDARY_CLOSING_KEY,
            self::SECONDARY_SHORTAGE,
            true,
            null,
            null,
        );
    }

    /**
     * @param  list<Product>  $products
     */
    private function seedCurrentShift(
        PosTerminal $terminal,
        User $cashier,
        User $supervisor,
        int $bankAccountId,
        array $products,
    ): void {
        $day = Carbon::parse($this->postingDate);

        $shift = $this->ensureShift(
            $terminal,
            self::PRIMARY_CURRENT_KEY,
            $cashier,
            $bankAccountId,
            '750000.00',
            'Shift sore gerai',
            $day->copy()->setTime(12, 0),
        );

        $this->seedB2bOrder($terminal, $cashier, $products[2] ?? $products[0], $day);
        $this->seedOpenBill($terminal, $cashier, $products[0], $day);
        $this->seedRefund($terminal, $cashier, $supervisor, $products[1] ?? $products[0], $day);

        $receiptVariance = $this->ensureVarianceOrder(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CURRENT_KEY . ':order:04',
            $products[1] ?? $products[0],
            $day->copy()->setTime(12, 20),
        );
        $stocktakeVariance = $this->ensureVarianceOrder(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CURRENT_KEY . ':order:05',
            $products[2] ?? $products[0],
            $day->copy()->setTime(12, 25),
        );
        $this->ensureVarianceOrder(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CURRENT_KEY . ':order:06',
            $products[0],
            $day->copy()->setTime(12, 30),
        );

        if ($receiptVariance instanceof PosStockVariance) {
            $this->ensureReplenishmentAdjustment($receiptVariance, $cashier, $supervisor);
            $this->reconcileVariance(
                $receiptVariance,
                ReconcilePosStockVarianceAction::MODE_RECEIPT,
                $supervisor,
                'Rekonsiliasi penerimaan stok susulan dari pemasok.',
            );
        }

        if ($stocktakeVariance instanceof PosStockVariance) {
            $this->reconcileVariance(
                $stocktakeVariance,
                ReconcilePosStockVarianceAction::MODE_STOCKTAKE,
                $supervisor,
                'Selisih fisik sudah diserap hasil stock opname gudang.',
            );
        }

        $this->seedCancelledOrder($terminal, $cashier, $products[0], $day);
        $this->seedVoidedOrder($terminal, $cashier, $supervisor, $products[1] ?? $products[0], $day);
    }

    private function seedB2bOrder(PosTerminal $terminal, User $cashier, Product $product, Carbon $day): void
    {
        $order = $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':order:01', [
            'transacted_at' => $day->copy()->setTime(12, 0)->format('Y-m-d H:i:s'),
            'items' => [['product_id' => (int) $product->id, 'quantity' => '2.00']],
            'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
            'counterparty_name' => 'PT Nusantara Logistik Terpadu',
            'counterparty_npwp_16' => '0123456789012345',
            'counterparty_nitku_22' => '0123456789012345678901',
            'counterparty_address' => 'Jl. Jenderal Sudirman Kav. 52-53, Jakarta Selatan',
            'notes' => 'Pembelian perangkat kantor untuk tim operasional.',
        ], $cashier);

        if ($order->status === PosOrder::STATUS_OPEN_BILL) {
            $order = $this->payNonCash($terminal, $order, $cashier, PosPayment::METHOD_BANK_TRANSFER, true);
        }

        if ($order->tax_invoice_id === null) {
            app(IssuePosTaxDocumentAction::class)->execute($order);
        }
    }

    private function seedOpenBill(PosTerminal $terminal, User $cashier, Product $product, Carbon $day): void
    {
        $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':order:02', [
            'transacted_at' => $day->copy()->setTime(12, 5)->format('Y-m-d H:i:s'),
            'items' => [['product_id' => (int) $product->id, 'quantity' => '1.00']],
            'notes' => 'Pesanan ditahan pelanggan; pelunasan menunggu konfirmasi meja.',
        ], $cashier);
    }

    private function seedRefund(PosTerminal $terminal, User $cashier, User $supervisor, Product $product, Carbon $day): void
    {
        $order = $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':order:03', [
            'transacted_at' => $day->copy()->setTime(12, 10)->format('Y-m-d H:i:s'),
            'items' => [['product_id' => (int) $product->id, 'quantity' => '2.00']],
        ], $cashier);

        if ($order->status === PosOrder::STATUS_OPEN_BILL) {
            $order = $this->payCash($terminal, $order, $cashier);
        }

        $existing = PosRefund::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', self::PRIMARY_CURRENT_KEY . ':refund:01')
            ->exists();

        if ($existing || $order->status !== PosOrder::STATUS_COMPLETED) {
            return;
        }

        $order->loadMissing('items');
        $item = $order->items()->orderBy('id')->first();

        if ($item === null) {
            return;
        }

        app(RefundPosOrderAction::class)->execute($terminal, $order, [
            'client_idempotency_key' => self::PRIMARY_CURRENT_KEY . ':refund:01',
            'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
            'reason' => 'Produk tidak sesuai pesanan pelanggan',
            'notes' => 'Pelanggan menukar unit dengan tipe yang sesuai; stok dikembalikan ke rak.',
            'items' => [[
                'pos_order_item_id' => (int) $item->id,
                'quantity' => (string) $item->quantity,
            ]],
        ], $cashier, $supervisor);
    }

    private function seedCancelledOrder(PosTerminal $terminal, User $cashier, Product $product, Carbon $day): void
    {
        $order = $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':order:07', [
            'transacted_at' => $day->copy()->setTime(12, 35)->format('Y-m-d H:i:s'),
            'items' => [['product_id' => (int) $product->id, 'quantity' => '1.00']],
            'notes' => 'Pesanan dibatalkan pelanggan sebelum pembayaran.',
        ], $cashier);

        if ($order->status !== PosOrder::STATUS_OPEN_BILL) {
            return;
        }

        $reason = 'Pelanggan membatalkan pesanan sebelum pembayaran';

        if (class_exists(VoidPosOrderAction::class)) {
            app(VoidPosOrderAction::class)->execute($terminal, $order, ['reason' => $reason], $cashier, null);

            return;
        }

        $order->forceFill([
            'status' => PosOrder::STATUS_CANCELLED,
            'voided_by_user_id' => (int) $cashier->id,
            'void_reason' => $reason,
        ])->save();
    }

    private function seedVoidedOrder(
        PosTerminal $terminal,
        User $cashier,
        User $supervisor,
        Product $product,
        Carbon $day,
    ): void {
        $order = $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':order:08', [
            'transacted_at' => $day->copy()->setTime(12, 40)->format('Y-m-d H:i:s'),
            'items' => [['product_id' => (int) $product->id, 'quantity' => '1.00']],
        ], $cashier);

        $reason = 'Kesalahan input kuantitas pesanan oleh kasir';

        if (class_exists(VoidPosOrderAction::class)) {
            if ($order->status === PosOrder::STATUS_OPEN_BILL) {
                $order = $this->payCash($terminal, $order, $cashier);
            }

            if ($order->status === PosOrder::STATUS_COMPLETED) {
                app(VoidPosOrderAction::class)->execute($terminal, $order, ['reason' => $reason], $cashier, $supervisor);
            }

            return;
        }

        if ($order->status === PosOrder::STATUS_OPEN_BILL) {
            $order->forceFill([
                'status' => PosOrder::STATUS_VOIDED,
                'voided_by_user_id' => (int) $supervisor->id,
                'void_reason' => $reason,
            ])->save();
        }
    }

    private function ensureVarianceOrder(
        PosTerminal $terminal,
        PosShift $shift,
        User $cashier,
        string $key,
        Product $product,
        Carbon $transactedAt,
    ): ?PosStockVariance {
        $existingOrder = PosOrder::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', $key)
            ->first();

        if (! $existingOrder instanceof PosOrder) {
            $available = $this->currentStock((int) $product->id, (int) $terminal->warehouse_id);
            $quantity = bcadd($available, '1.00', 2);
            $cashAmount = bcadd(
                bcmul(bcmul($quantity, (string) $product->selling_price, 2), '1.15', 2),
                '50000.00',
                2,
            );

            app(SyncOfflinePosOrderAction::class)->execute($terminal, [[
                'client_idempotency_key' => $key,
                'pos_shift_id' => (int) $shift->id,
                'transacted_at' => $transactedAt->format('Y-m-d H:i:s'),
                'items' => [[
                    'product_id' => (int) $product->id,
                    'quantity' => $quantity,
                ]],
                'payments' => [[
                    'method' => PosPayment::METHOD_CASH,
                    'amount' => $cashAmount,
                ]],
            ]], $cashier, 'checkout');

            $existingOrder = PosOrder::query()
                ->where('company_id', $terminal->company_id)
                ->where('client_idempotency_key', $key)
                ->first();
        }

        if (! $existingOrder instanceof PosOrder) {
            return null;
        }

        $variance = PosStockVariance::query()
            ->where('pos_order_id', $existingOrder->id)
            ->orderBy('id')
            ->first();

        if (! $variance instanceof PosStockVariance) {
            return null;
        }

        if ($variance->status === PosStockVariance::STATUS_PENDING_REVIEW
            && ($variance->notes === null || $variance->notes === '')) {
            $variance->forceFill(['notes' => 'Kekurangan stok saat sinkronisasi transaksi offline.'])->save();
        }

        return $variance;
    }

    /**
     * Stok fisik susulan untuk rekonsiliasi varians. `adjustment_date` dijangkarkan pada tanggal
     * posting efektif agar `rebuildBalances()` tidak menulis ulang `unit_cost` historis; nomor
     * `SA-YYYY-000202` berada di luar pola hapus-ulang `StockMovementSampleDataSeeder`.
     */
    private function ensureReplenishmentAdjustment(
        PosStockVariance $variance,
        User $cashier,
        User $supervisor,
    ): void {
        $number = sprintf(self::REPLENISHMENT_NUMBER, (int) now()->format('Y'));

        if (StockAdjustment::query()->where('adjustment_number', $number)->exists()) {
            return;
        }

        $product = Product::query()->find((int) $variance->product_id);

        if ($product === null) {
            return;
        }

        $quantity = (string) $variance->shortage_quantity;
        $unitCost = (string) $variance->provisional_unit_cost;

        $this->createStockAdjustment(
            $number,
            self::REPLENISHMENT_MARKER,
            Warehouse::query()->findOrFail((int) $variance->warehouse_id),
            $cashier,
            $supervisor,
            [[
                'product' => $product,
                'quantity' => $quantity,
                'unit_cost' => bcadd($unitCost, '0', 2),
            ]],
            'correction',
        );
    }

    private function reconcileVariance(
        PosStockVariance $variance,
        string $mode,
        User $actor,
        string $notes,
    ): void {
        if ($variance->status !== PosStockVariance::STATUS_PENDING_REVIEW) {
            return;
        }

        app(ReconcilePosStockVarianceAction::class)->execute($variance, [
            'resolution_mode' => $mode,
            'notes' => $notes,
        ], $actor);
    }

    private function ensureShift(
        PosTerminal $terminal,
        string $key,
        User $cashier,
        int $counterAccountId,
        string $openingCash,
        string $notes,
        Carbon $openedAt,
    ): PosShift {
        $existing = PosShift::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', $key)
            ->first();

        if ($existing instanceof PosShift) {
            return $existing;
        }

        $shift = app(OpenPosShiftAction::class)->execute($terminal, $cashier, [
            'opening_cash_amount' => $openingCash,
            'counter_account_id' => $counterAccountId,
            'client_idempotency_key' => $key,
            'notes' => $notes,
        ]);

        // Jangkar waktu shift pada tanggal posting efektif (bukan `now()` yang bisa melintasi
        // batas tahun buku). Hanya dijalankan saat baris baru dibuat agar re-run tidak menggeser.
        DB::table('pos_shifts')->where('id', $shift->id)->update([
            'opened_at' => $openedAt->format('Y-m-d H:i:s'),
        ]);

        return $shift->fresh() ?? $shift;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function ensureOrder(PosTerminal $terminal, string $key, array $data, User $cashier): PosOrder
    {
        $existing = PosOrder::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', $key)
            ->first();

        if ($existing instanceof PosOrder) {
            return $existing;
        }

        return app(CreatePosOrderAction::class)->execute($terminal, [
            'client_idempotency_key' => $key,
            'mode' => 'open_bill',
            ...$data,
        ], $cashier);
    }

    private function payCash(PosTerminal $terminal, PosOrder $order, User $cashier, string $change = '0.00'): PosOrder
    {
        $amount = bcadd((string) $order->grand_total, $change, 2);

        return app(ConfirmPosPaymentAction::class)->execute($terminal, $order, [
            'payments' => [[
                'method' => PosPayment::METHOD_CASH,
                'amount' => $amount,
            ]],
        ], $cashier);
    }

    private function payNonCash(
        PosTerminal $terminal,
        PosOrder $order,
        User $cashier,
        string $method,
        bool $deferProof,
    ): PosOrder {
        $payment = [
            'method' => $method,
            'amount' => (string) $order->grand_total,
        ];

        if ($deferProof) {
            $payment['defer_proof_upload'] = true;
        }

        return app(ConfirmPosPaymentAction::class)->execute($terminal, $order, [
            'payments' => [$payment],
        ], $cashier);
    }

    private function closeShift(
        PosTerminal $terminal,
        PosShift $shift,
        User $cashier,
        string $key,
        string $varianceAmount,
        bool $shortage,
        ?Carbon $closedAt,
        ?User $varianceApprover,
    ): void {
        $fresh = $shift->fresh();

        if (! $fresh instanceof PosShift) {
            return;
        }

        $transitioned = false;

        if ($fresh->status === PosShift::STATUS_OPEN) {
            $breakdown = app(ClosePosShiftAction::class)->breakdown($fresh);
            $counted = $shortage
                ? bcsub($breakdown['expected_cash_amount'], $varianceAmount, 2)
                : bcadd($breakdown['expected_cash_amount'], $varianceAmount, 2);

            app(ClosePosShiftAction::class)->execute($terminal, $fresh, $cashier, [
                'counted_cash_amount' => $counted,
                'client_idempotency_key' => $key,
            ]);

            $fresh = $fresh->fresh() ?? $fresh;
            $transitioned = true;
        }

        if ($fresh->status === PosShift::STATUS_CLOSING_REVIEW && $varianceApprover instanceof User) {
            app(ClosePosShiftAction::class)->approveVariance($terminal, $fresh, $varianceApprover);
            $fresh = $fresh->fresh() ?? $fresh;
            $transitioned = true;
        }

        // `closed_at` dari action adalah `now()`; jangkar ke tanggal posting efektif agar seluruh
        // shift demo berada pada hari yang sama. Jurnal penutup tidak di-backdate mentah.
        if ($transitioned && $closedAt !== null && $fresh->status === PosShift::STATUS_CLOSED) {
            DB::table('pos_shifts')->where('id', $fresh->id)->update([
                'closed_at' => $closedAt->format('Y-m-d H:i:s'),
            ]);
        }
    }

    /**
     * @param  list<Product>  $products
     * @param  array<int, string>  $quantities  indeks produk => kuantitas
     * @return list<array{product_id: int, quantity: string}>
     */
    private function itemsFromProducts(array $products, array $quantities): array
    {
        $items = [];

        foreach ($quantities as $index => $quantity) {
            $product = $products[$index] ?? null;

            if (! $product instanceof Product) {
                continue;
            }

            $items[] = [
                'product_id' => (int) $product->id,
                'quantity' => $quantity,
            ];
        }

        return $items;
    }

    private function currentStock(int $productId, int $warehouseId): string
    {
        $balance = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('balance_after');

        return bcadd(is_scalar($balance) ? (string) $balance : '0', '0', 2);
    }
}
