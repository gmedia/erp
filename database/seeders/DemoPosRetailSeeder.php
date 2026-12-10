<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\PostStockAdjustmentJournalAction;
use App\Actions\Pos\ClosePosShiftAction;
use App\Actions\Pos\ConfirmPosPaymentAction;
use App\Actions\Pos\CreatePosOrderAction;
use App\Actions\Pos\IssuePosTaxDocumentAction;
use App\Actions\Pos\OpenPosShiftAction;
use App\Actions\Pos\ReconcilePosStockVarianceAction;
use App\Actions\Pos\RefundPosOrderAction;
use App\Actions\Pos\SyncOfflinePosOrderAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Position;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockPostingService;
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
 * - Terminal kedua menahan shift di `closing_review` karena selisih kas di atas ambang menunggu
 *   persetujuan supervisor berbeda user.
 * - Shift berjalan memuat pesanan Digunggung tunai & QRIS, B2B `standard_tax_invoice` tertaut
 *   Faktur Pajak, open bill, refund retur produk ber-SoD, serta antrean `PosStockVariance` pada
 *   status `pending_review`, `resolved_via_receipt`, dan `resolved_via_stocktake`.
 *
 * Idempoten: seluruh kunci idempotensi deterministik; seed ulang mengembalikan dokumen yang sama
 * tanpa membuat jurnal atau mutasi stok kedua. Tidak ada merek/tenant hardcoded; perusahaan,
 * cabang, gudang, produk, pelanggan, akun, dan pengguna diambil dari data yang sudah ada.
 */
class DemoPosRetailSeeder extends Seeder
{
    private const TERMINAL_PRIMARY_CODE = 'POS-JKT-01';

    private const TERMINAL_SECONDARY_CODE = 'POS-JKT-02';

    private const PRIMARY_OPENING_KEY = 'demo-pos:shift:jkt-01:opening';

    private const PRIMARY_CLOSING_KEY = 'demo-pos:shift:jkt-01:closing';

    private const PRIMARY_CURRENT_KEY = 'demo-pos:shift:jkt-01:current';

    private const SECONDARY_OPENING_KEY = 'demo-pos:shift:jkt-02:opening';

    private const SECONDARY_CLOSING_KEY = 'demo-pos:shift:jkt-02:closing';

    /**
     * Selisih kas shift utama di bawah ambang: ditutup langsung dengan jurnal selisih lebih kas.
     */
    private const PRIMARY_OVERAGE = '1500.00';

    /**
     * Selisih kas shift kedua di atas ambang default (Rp50.000) sehingga menunggu persetujuan.
     */
    private const SECONDARY_SHORTAGE = '75000.00';

    public function run(): void
    {
        $company = Company::query()
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();

        if ($company === null) {
            return;
        }

        $warehouse = Warehouse::query()
            ->where('code', DemoMasterData::WAREHOUSE_MAIN_CODE)
            ->orderBy('id')
            ->first()
            ?? Warehouse::query()->orderBy('id')->first();

        if ($warehouse === null) {
            return;
        }

        $branch = Branch::query()->whereKey($warehouse->branch_id)->first();

        if ($branch === null) {
            return;
        }

        $coaVersionId = $this->activeCoaVersionId();

        if ($coaVersionId === null) {
            return;
        }

        $cashDrawerAccountId = $this->resolveAccountId($coaVersionId, 'pos_cash_register_default_account_id', '11140');
        $bankAccountId = $this->accountIdByCode($coaVersionId, '11110')
            ?? $this->accountIdByCode($coaVersionId, '11120')
            ?? $this->accountIdByCode($coaVersionId, '11100');

        if ($cashDrawerAccountId === null || $bankAccountId === null) {
            return;
        }

        $this->ensurePosEmployee(
            'EMP-000009',
            'Siti Nurhaliza',
            'siti.nurhaliza@example.com',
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

        $products = $this->retailProducts((int) $warehouse->id);

        if ($products === []) {
            return;
        }

        $this->seedClosedShift($primary, $cashier, $supervisor, $bankAccountId, $products);
        $this->seedClosingReviewShift($secondary, $cashier, $bankAccountId, $products);
        $this->seedCurrentShift($primary, $cashier, $supervisor, $bankAccountId, $products);
    }

    private function activeCoaVersionId(): ?int
    {
        $id = DB::table('coa_versions')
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
     * Pastikan karyawan kasir tersedia sebelum seeder penggajian berjalan. Baris yang sama akan
     * dipakai ulang oleh seeder penggajian (`firstOrCreate` berdasarkan kode karyawan), sehingga
     * kode tetap berurutan dan tidak ada karyawan ganda.
     */
    private function ensurePosEmployee(
        string $employeeCode,
        string $name,
        string $email,
        int $companyId,
        int $branchId,
        string $departmentName,
        string $positionName,
        int $salary,
    ): Employee {
        $employee = Employee::query()->firstOrCreate(
            ['employee_id' => $employeeCode],
            ['name' => $name, 'email' => $email, 'user_id' => null],
        );

        Employment::query()->firstOrCreate(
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
            'is_active' => true,
        ]);

        if ($terminal->device_identity_hash === null) {
            $terminal->device_identity_hash = hash('sha256', 'pos-terminal:' . $companyId . ':' . $code);
        }

        $terminal->save();

        return $terminal;
    }

    /**
     * Produk ritel yang aktif, memiliki harga jual, dan masih bersaldo di gudang terminal.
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
        $shift = $this->ensureShift(
            $terminal,
            self::PRIMARY_OPENING_KEY,
            $cashier,
            $bankAccountId,
            '500000.00',
            'Shift pagi gerai',
        );

        $transactedAt = now()->subDays(2)->setTime(9, 15);

        $cashOrder = $this->ensureOrder($terminal, self::PRIMARY_OPENING_KEY . ':cash', [
            'transacted_at' => $transactedAt->format('Y-m-d H:i:s'),
            'items' => $this->itemsFromProducts($products, [0 => '2.00', 1 => '3.00']),
        ], $cashier);

        if ($cashOrder->status === PosOrder::STATUS_OPEN_BILL) {
            $this->payCash($terminal, $cashOrder, $cashier, '25000.00');
        }

        $qrisOrder = $this->ensureOrder($terminal, self::PRIMARY_OPENING_KEY . ':qris', [
            'transacted_at' => $transactedAt->copy()->addHour()->format('Y-m-d H:i:s'),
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
            $transactedAt->copy()->setTime(8, 0),
            $transactedAt->copy()->setTime(17, 0),
            $supervisor,
        );
    }

    /**
     * @param  list<Product>  $products
     */
    private function seedClosingReviewShift(PosTerminal $terminal, User $cashier, int $bankAccountId, array $products): void
    {
        $shift = $this->ensureShift(
            $terminal,
            self::SECONDARY_OPENING_KEY,
            $cashier,
            $bankAccountId,
            '400000.00',
            'Shift siang gerai',
        );

        $transactedAt = now()->subDay()->setTime(10, 30);

        $order = $this->ensureOrder($terminal, self::SECONDARY_OPENING_KEY . ':cash', [
            'transacted_at' => $transactedAt->format('Y-m-d H:i:s'),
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
            $transactedAt->copy()->setTime(8, 0),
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
        $shift = $this->ensureShift(
            $terminal,
            self::PRIMARY_CURRENT_KEY,
            $cashier,
            $bankAccountId,
            '750000.00',
            'Shift sore gerai',
        );

        $this->seedB2bOrder($terminal, $cashier, $products[2] ?? $products[0]);
        $this->seedOpenBill($terminal, $cashier, $products[0]);
        $this->seedRefund($terminal, $cashier, $supervisor, $products[1] ?? $products[0]);

        $receiptVariance = $this->ensureVarianceOrder(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CURRENT_KEY . ':variance-receipt',
            $products[1] ?? $products[0],
        );
        $stocktakeVariance = $this->ensureVarianceOrder(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CURRENT_KEY . ':variance-stocktake',
            $products[2] ?? $products[0],
        );
        $this->ensureVarianceOrder(
            $terminal,
            $shift,
            $cashier,
            self::PRIMARY_CURRENT_KEY . ':variance-pending',
            $products[0],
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
    }

    private function seedB2bOrder(PosTerminal $terminal, User $cashier, Product $product): void
    {
        $order = $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':b2b', [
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

    private function seedOpenBill(PosTerminal $terminal, User $cashier, Product $product): void
    {
        $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':open-bill', [
            'items' => [['product_id' => (int) $product->id, 'quantity' => '1.00']],
            'notes' => 'Pesanan ditahan pelanggan; pelunasan menunggu konfirmasi meja.',
        ], $cashier);
    }

    private function seedRefund(PosTerminal $terminal, User $cashier, User $supervisor, Product $product): void
    {
        $order = $this->ensureOrder($terminal, self::PRIMARY_CURRENT_KEY . ':refund-source', [
            'items' => [['product_id' => (int) $product->id, 'quantity' => '2.00']],
        ], $cashier);

        if ($order->status === PosOrder::STATUS_OPEN_BILL) {
            $order = $this->payCash($terminal, $order, $cashier);
        }

        $existing = PosRefund::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', self::PRIMARY_CURRENT_KEY . ':refund')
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
            'client_idempotency_key' => self::PRIMARY_CURRENT_KEY . ':refund',
            'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
            'reason' => 'Produk tidak sesuai pesanan pelanggan',
            'notes' => 'Pelanggan menukar unit dengan tipe yang sesuai; stok dikembalikan ke rak.',
            'items' => [[
                'pos_order_item_id' => (int) $item->id,
                'quantity' => (string) $item->quantity,
            ]],
        ], $cashier, $supervisor);
    }

    private function ensureVarianceOrder(
        PosTerminal $terminal,
        PosShift $shift,
        User $cashier,
        string $key,
        Product $product,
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
                'transacted_at' => now()->format('Y-m-d H:i:s'),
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

    private function ensureReplenishmentAdjustment(
        PosStockVariance $variance,
        User $cashier,
        User $supervisor,
    ): void {
        $marker = 'Penerimaan stok fisik susulan untuk rekonsiliasi selisih POS.';

        $existing = StockAdjustment::query()
            ->where('notes', $marker)
            ->exists();

        if ($existing) {
            return;
        }

        $number = $this->nextStockAdjustmentNumber();

        $quantity = (string) $variance->shortage_quantity;
        $unitCost = (string) $variance->provisional_unit_cost;
        $before = $this->currentStock((int) $variance->product_id, (int) $variance->warehouse_id);
        $after = bcadd($before, $quantity, 2);

        $product = Product::query()->find((int) $variance->product_id);

        if ($product === null) {
            return;
        }

        $adjustment = StockAdjustment::query()->create([
            'adjustment_number' => $number,
            'warehouse_id' => (int) $variance->warehouse_id,
            'adjustment_date' => now()->toDateString(),
            'adjustment_type' => 'initial_stock',
            'status' => 'approved',
            'notes' => $marker,
            'approved_by' => (int) $supervisor->id,
            'approved_at' => now(),
            'created_by' => (int) $cashier->id,
        ]);

        $adjustment->items()->create([
            'product_id' => (int) $variance->product_id,
            'unit_id' => (int) $product->unit_id,
            'quantity_before' => $before,
            'quantity_adjusted' => $quantity,
            'quantity_after' => $after,
            'unit_cost' => $unitCost,
            'total_cost' => bcmul($quantity, $unitCost, 2),
            'reason' => 'Penerimaan stok susulan dari pemasok.',
        ]);

        app(StockPostingService::class)->postStockAdjustment($adjustment);
        app(PostStockAdjustmentJournalAction::class)->execute($adjustment);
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
    ): PosShift {
        $existing = PosShift::query()
            ->where('company_id', $terminal->company_id)
            ->where('client_idempotency_key', $key)
            ->first();

        if ($existing instanceof PosShift) {
            return $existing;
        }

        return app(OpenPosShiftAction::class)->execute($terminal, $cashier, [
            'opening_cash_amount' => $openingCash,
            'counter_account_id' => $counterAccountId,
            'client_idempotency_key' => $key,
            'notes' => $notes,
        ]);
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
        Carbon $openedAt,
        ?Carbon $closedAt,
        ?User $varianceApprover,
    ): void {
        $fresh = $shift->fresh();

        if (! $fresh instanceof PosShift) {
            return;
        }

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
        }

        if ($fresh->status === PosShift::STATUS_CLOSING_REVIEW && $varianceApprover instanceof User) {
            app(ClosePosShiftAction::class)->approveVariance($terminal, $fresh, $varianceApprover);
            $fresh = $fresh->fresh() ?? $fresh;
        }

        $timestamps = ['opened_at' => $openedAt->format('Y-m-d H:i:s')];

        if ($closedAt !== null && $fresh->status === PosShift::STATUS_CLOSED) {
            $timestamps['closed_at'] = $closedAt->format('Y-m-d H:i:s');
        }

        DB::table('pos_shifts')->where('id', $fresh->id)->update($timestamps);

        if ($fresh->closing_journal_entry_id !== null && $closedAt !== null) {
            DB::table('journal_entries')
                ->where('id', (int) $fresh->closing_journal_entry_id)
                ->update(['entry_date' => $closedAt->toDateString()]);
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

    /**
     * Nomor penyesuaian stok mengikuti format demo `SA-YYYY-NNNNNN` agar lolos audit penomoran.
     */
    private function nextStockAdjustmentNumber(): string
    {
        $prefix = 'SA-' . now()->format('Y') . '-';

        $last = StockAdjustment::query()
            ->where('adjustment_number', 'like', $prefix . '%')
            ->orderByDesc('adjustment_number')
            ->value('adjustment_number');

        $sequence = is_string($last) && strlen($last) >= 6
            ? (int) substr($last, -6) + 1
            : 1;

        return $prefix . str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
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
