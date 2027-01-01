<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotationItem;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Menentukan faktor konversi baris dokumen baru dari satuan yang terdaftar di produk (#2246).
 *
 * Satuan stok selalu berfaktor 1. Satuan lain harus terdaftar bila produk sudah punya satuan tambahan. Produk tanpa satuan
 * tambahan tetap menerima satuan apa pun dengan faktor 1, seperti sebelum konversi ada, agar integrasi lama tidak putus.
 */
class ProductUnitFactorResolver
{
    /**
     * Baris draf penjualan dibuat ulang setiap disimpan. Baris yang produk, satuan, dan harganya sama dengan yang tersimpan
     * mempertahankan isinya, supaya perubahan isi di produk tidak menggeser dokumen lama (#2251). Baris yang harganya
     * berubah memakai isi terbaru, sehingga harga dan isinya selalu berasal dari saat yang sama.
     *
     * @param  array<int|string, array<string, mixed>>  $items  baris berisi `product_id` dan `unit_id`
     * @param  Collection<int, SalesQuotationItem>|Collection<int, SalesOrderItem>|null  $storedLines  baris dokumen sebelum disimpan ulang
     * @return array<int|string, string> faktor per kunci baris
     *
     * @throws ValidationException
     */
    public function forItems(array $items, ?Collection $storedLines = null): array
    {
        $products = Product::query()
            ->with('unitConversions:id,product_id,unit_id,factor')
            ->whereIn('id', array_filter(array_map(static fn (array $item): int => (int) ($item['product_id'] ?? 0), $items)))
            ->get(['id', 'name', 'unit_id'])
            ->keyBy('id');

        $kept = [];

        foreach ($storedLines ?? [] as $line) {
            $kept[$this->lineKey($line->product_id, $line->unit_id, $line->unit_price)] = $line->conversionFactor();
        }

        $factors = [];
        $errors = [];

        foreach ($items as $index => $item) {
            $product = $products->get((int) ($item['product_id'] ?? 0));
            $unitId = (int) ($item['unit_id'] ?? 0);
            $factors[$index] = '1.0000';

            if (isset($item['unit_price'], $kept[$key = $this->lineKey($product?->id, $unitId, $item['unit_price'])])) {
                $factors[$index] = $kept[$key];

                continue;
            }

            if ($product === null || $unitId === 0 || $unitId === (int) $product->unit_id || $product->unitConversions->isEmpty()) {
                continue;
            }

            $conversion = $product->unitConversions->firstWhere('unit_id', $unitId);

            if ($conversion === null) {
                $errors["items.{$index}.unit_id"] = [__('products.unit_not_registered', ['product' => $product->name])];

                continue;
            }

            $factors[$index] = (string) $conversion->factor;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $factors;
    }

    private function lineKey(?int $productId, ?int $unitId, int|float|string $unitPrice): string
    {
        $normalized = BcMath::normalizeDecimalString($unitPrice) ?? '0';

        return implode(':', [(int) $productId, (int) $unitId, bcadd($normalized, '0', 2)]);
    }
}
