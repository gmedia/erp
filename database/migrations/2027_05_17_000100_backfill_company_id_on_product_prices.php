<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Harga yang dibuat lewat API dulu selalu tersimpan di perusahaan 1 (nilai bawaan kolom), apa pun perusahaan produknya,
 * sehingga hilang dari daftar harga dan kasir perusahaan pemiliknya. Perusahaan harga mengikuti produknya; untuk produk
 * bersama tanpa perusahaan, mengikuti cabang harganya. Harga global produk bersama tidak bisa ditentukan dan dibiarkan.
 */
return new class extends Migration
{
    private const OWNER = 'COALESCE(products.company_id, branches.company_id)';

    public function up(): void
    {
        DB::table('product_prices')
            ->join('products', 'products.id', '=', 'product_prices.product_id')
            ->leftJoin('branches', 'branches.id', '=', 'product_prices.branch_id')
            ->whereRaw(self::OWNER . ' IS NOT NULL')
            ->whereRaw('COALESCE(product_prices.company_id, 0) <> ' . self::OWNER)
            ->update(['product_prices.company_id' => DB::raw(self::OWNER)]);
    }

    public function down(): void
    {
        // Intentionally empty. Perusahaan yang salah tidak perlu dikembalikan.
    }
};
