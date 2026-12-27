<?php

namespace App\Services\Assistant\Evaluation;

use App\Models\Asset;
use App\Models\Branch;
use App\Models\CustomerInvoice;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Models\Warehouse;

/**
 * Mewujudkan kunci `seed` kasus golden set menjadi baris DB di cabang pengguna uji.
 *
 * Wajib dipanggil di dalam transaksi yang di-rollback pemanggil (GoldenSetOrchestratorRunner):
 * kelas ini tidak membuka transaksi dan tidak membersihkan datanya sendiri.
 *
 * Bentuk yang didukung:
 * - `product` + `warehouse` + `quantity_on_hand`: saldo stok produk di gudang tersebut.
 * - `invoices_overdue_30`: N faktur pelanggan IDR yang lewat jatuh tempo lebih dari 30 hari.
 * - `bills_overdue`: N tagihan pemasok IDR yang lewat jatuh tempo.
 * - `currencies` memuat USD + `invoices_usd` / `bills_usd`: satu dokumen IDR dan N dokumen USD.
 * - `asset_code` (+ `asset_name`): satu aset aktif.
 *
 * Kunci lain (mis. `purchase_order`, `customer`, `supplier`, `pending_approvals`, `vehicle_loans`,
 * `note_in_document`) dilewati: nilainya tidak cukup untuk membentuk dokumen yang benar, dan angka
 * karangan akan membuat penilaian fakta menyesatkan.
 */
final class GoldenSetFixtureSeeder
{
    private const MAX_DOCUMENTS = 50;

    private const DAYS_SINCE_ISSUED = 75;

    private const DAYS_OVERDUE = 45;

    /**
     * @param  array<string, mixed>  $seed
     * @param  array<string, mixed>  $userProfile
     * @return list<string> kunci seed yang diwujudkan menjadi baris DB
     */
    public function apply(array $seed, array $userProfile): array
    {
        $branch = $this->resolveBranch($userProfile);
        $applied = [];

        if (isset($seed['product'], $seed['warehouse'], $seed['quantity_on_hand'])) {
            $this->seedStock($branch, (string) $seed['product'], (string) $seed['warehouse'], (string) $seed['quantity_on_hand']);
            array_push($applied, 'product', 'warehouse', 'quantity_on_hand');
        }

        $overdueInvoices = $this->documentCount($seed, 'invoices_overdue_30');

        if ($overdueInvoices > 0) {
            $this->seedInvoices($branch, $overdueInvoices, 'IDR', 500000, 125000);
            $applied[] = 'invoices_overdue_30';
        }

        $overdueBills = $this->documentCount($seed, 'bills_overdue');

        if ($overdueBills > 0) {
            $this->seedBills($branch, $overdueBills, 'IDR', 400000, 100000);
            $applied[] = 'bills_overdue';
        }

        array_push($applied, ...$this->seedMultiCurrency($branch, $seed));

        if (isset($seed['asset_code'])) {
            $this->seedAsset($branch, (string) $seed['asset_code'], (string) ($seed['asset_name'] ?? 'Mesin Pengemas'));
            $applied[] = 'asset_code';
        }

        return $applied;
    }

    /**
     * Cabang pengguna uji. Dibuat bila belum ada, karena basis data uji tidak berisi data master.
     *
     * @param  array<string, mixed>  $userProfile
     */
    private function resolveBranch(array $userProfile): Branch
    {
        $branchId = (int) ($userProfile['branch_id'] ?? 0);

        if ($branchId > 0) {
            return Branch::query()->find($branchId) ?? Branch::factory()->create(['id' => $branchId]);
        }

        return Branch::query()->orderBy('id')->first() ?? Branch::factory()->create();
    }

    /**
     * @param  array<string, mixed>  $seed
     */
    private function documentCount(array $seed, string $key): int
    {
        return min(self::MAX_DOCUMENTS, max(0, (int) ($seed[$key] ?? 0)));
    }

    private function seedStock(Branch $branch, string $productCode, string $warehouseName, string $quantity): void
    {
        // Nama gudang tidak unik: cari di cabang pengguna uji saja, bukan gudang senama di cabang lain.
        $warehouse = Warehouse::query()->where('branch_id', $branch->id)->where('name', $warehouseName)->first()
            ?? Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => $warehouseName]);

        $product = Product::query()->where('code', $productCode)->first()
            ?? Product::factory()->finishedGood()->active()->create([
                'branch_id' => $branch->id,
                'code' => $productCode,
                'name' => 'Komponen Industri ' . $productCode,
            ]);

        StockMovement::factory()->create([
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'movement_type' => 'adjustment_in',
            'quantity_in' => $quantity,
            'quantity_out' => 0,
            'balance_after' => $quantity,
            'average_cost_after' => 1000,
        ]);
    }

    /**
     * Satu dokumen IDR sebagai pembanding, lalu N dokumen USD, agar tool melihat mata uang campuran.
     *
     * @param  array<string, mixed>  $seed
     * @return list<string>
     */
    private function seedMultiCurrency(Branch $branch, array $seed): array
    {
        if (! in_array('USD', (array) ($seed['currencies'] ?? []), true)) {
            return [];
        }

        $applied = [];
        $usdInvoices = $this->documentCount($seed, 'invoices_usd');

        if ($usdInvoices > 0) {
            $this->seedInvoices($branch, 1, 'IDR', 7000000, 0);
            $this->seedInvoices($branch, $usdInvoices, 'USD', 1500, 100);
            $applied[] = 'invoices_usd';
        }

        $usdBills = $this->documentCount($seed, 'bills_usd');

        if ($usdBills > 0) {
            $this->seedBills($branch, 1, 'IDR', 6000000, 0);
            $this->seedBills($branch, $usdBills, 'USD', 900, 100);
            $applied[] = 'bills_usd';
        }

        return $applied === [] ? [] : ['currencies', ...$applied];
    }

    private function seedInvoices(Branch $branch, int $count, string $currency, int $firstTotal, int $increment): void
    {
        for ($i = 0; $i < $count; $i++) {
            CustomerInvoice::factory()->sent()->create([
                'invoice_date' => now()->subDays(self::DAYS_SINCE_ISSUED)->toDateString(),
                'amount_received' => 0,
                'credit_note_amount' => 0,
                ...$this->openDocument($branch, $currency, $firstTotal + $i * $increment),
            ]);
        }
    }

    private function seedBills(Branch $branch, int $count, string $currency, int $firstTotal, int $increment): void
    {
        for ($i = 0; $i < $count; $i++) {
            SupplierBill::factory()->confirmed()->create([
                'bill_date' => now()->subDays(self::DAYS_SINCE_ISSUED)->toDateString(),
                'amount_paid' => 0,
                ...$this->openDocument($branch, $currency, $firstTotal + $i * $increment),
            ]);
        }
    }

    /**
     * Kolom bersama faktur dan tagihan yang belum dibayar sama sekali dan sudah lewat jatuh tempo.
     *
     * @return array<string, int|string>
     */
    private function openDocument(Branch $branch, string $currency, int $total): array
    {
        return [
            'branch_id' => $branch->id,
            'due_date' => now()->subDays(self::DAYS_OVERDUE)->toDateString(),
            'currency' => $currency,
            'subtotal' => $total,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'grand_total' => $total,
            'amount_due' => $total,
        ];
    }

    private function seedAsset(Branch $branch, string $code, string $name): void
    {
        // Kode aset unik termasuk untuk aset yang sudah dihapus (soft delete).
        if (Asset::withTrashed()->where('asset_code', $code)->exists()) {
            return;
        }

        Asset::factory()->create([
            'branch_id' => $branch->id,
            'asset_code' => $code,
            'name' => $name,
            'asset_location_id' => null,
            'status' => 'active',
        ]);
    }
}
