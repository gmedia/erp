<?php

namespace App\Actions\ProductPrices;

use App\Models\Product;
use App\Models\ProductPrice;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Carbon;

/**
 * Menentukan harga satuan secara deterministik untuk produk, pelanggan, cabang,
 * tanggal transaksi, dan kuantitas (blueprint §2.2).
 *
 * Daftar harga dan harga jual produk selalu per satuan stok. Untuk satuan tambahan (#2251), kuantitas dokumen dikonversi
 * dulu supaya tier `min_qty` tepat, lalu harganya dikalikan isi satuan itu.
 */
class ResolveProductPriceAction
{
    /**
     * @return array{
     *     unit_price: string,
     *     price_source: string,
     *     is_tax_inclusive: bool,
     *     product_price_id: int|null,
     *     currency: string,
     *     min_qty: string|null
     * }
     */
    public function execute(
        Product $product,
        ?int $customerCategoryId,
        ?int $branchId,
        Carbon $transactionDate,
        string $quantity,
        string $conversionFactor = '1',
    ): array {
        $converted = bccomp($conversionFactor, '1', 4) !== 0;
        $stockQuantity = $converted ? BcMath::round(bcmul($quantity, $conversionFactor, 8), 2) : $quantity;
        $documentPrice = static fn (string $price): string => $converted ? BcMath::round(bcmul($price, $conversionFactor, 8), 2) : $price;

        // Perbandingan langsung pada string tanggal agar indeks pp_resolve_idx terpakai (sargable).
        $date = $transactionDate->toDateString();

        $match = ProductPrice::query()
            ->where('product_id', $product->id)
            ->where('is_active', true)
            ->where('currency', 'IDR')
            ->where('effective_from', '<=', $date)
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $date);
            })
            ->where('min_qty', '<=', $stockQuantity)
            ->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id');
                if ($branchId !== null) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->where(function ($q) use ($customerCategoryId) {
                $q->whereNull('customer_category_id');
                if ($customerCategoryId !== null) {
                    $q->orWhere('customer_category_id', $customerCategoryId);
                }
            })
            // Urutan spesifisitas: cabang cocok > wildcard, kategori cocok > wildcard,
            // lalu min_qty terbesar, priority tertinggi, effective_from terbaru, id terbaru.
            ->orderByRaw('branch_id IS NULL')
            ->orderByRaw('customer_category_id IS NULL')
            ->orderByDesc('min_qty')
            ->orderByDesc('priority')
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        if ($match === null) {
            return [
                'unit_price' => $documentPrice((string) $product->selling_price),
                'price_source' => 'catalog_default',
                'is_tax_inclusive' => false,
                'product_price_id' => null,
                'currency' => 'IDR',
                'min_qty' => null,
            ];
        }

        return [
            'unit_price' => $documentPrice((string) $match->price),
            'price_source' => 'price_list',
            'is_tax_inclusive' => (bool) $match->is_tax_inclusive,
            'product_price_id' => $match->id,
            'currency' => $match->currency,
            'min_qty' => (string) $match->min_qty,
        ];
    }
}
