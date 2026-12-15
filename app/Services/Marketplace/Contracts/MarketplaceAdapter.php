<?php

declare(strict_types=1);

namespace App\Services\Marketplace\Contracts;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use Illuminate\Http\Request;

/**
 * Kontrak adapter marketplace (T6C-MKT-PR1, #1460).
 *
 * Setiap adapter menerjemahkan protokol penyedia marketplace ke bentuk kanonis ERP:
 * verifikasi webhook, parsing pesanan masuk, dorong stok/harga, tarik pesanan, dan uji koneksi.
 * Kredensial selalu dibaca dari koneksi milik perusahaan, tidak pernah global.
 */
interface MarketplaceAdapter
{
    /**
     * Memverifikasi webhook masuk dari marketplace untuk sebuah koneksi.
     *
     * Kontrak fail-closed: adapter WAJIB mengembalikan false bila rahasia
     * verifikasi tidak dikonfigurasi/kosong, tanda tangan hilang, atau tidak cocok.
     * Jangan pernah mengembalikan true secara default; gunakan perbandingan
     * timing-safe (mis. hash_equals) atas body mentah.
     */
    public function verifyWebhook(Request $request, MarketplaceConnection $connection): bool;

    /**
     * Mengubah payload webhook pesanan mentah menjadi daftar pesanan kanonis.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function parseOrderWebhook(array $payload): array;

    /**
     * Mendorong jumlah stok produk ke marketplace.
     */
    public function pushStock(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int $stock,
    ): bool;

    /**
     * Mendorong harga produk ke marketplace.
     */
    public function pushPrice(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        float $price,
    ): bool;

    /**
     * Menarik daftar pesanan dari marketplace (opsional dengan filter/opsi penyedia).
     *
     * @param  array<string, mixed>  $options
     * @return list<array<string, mixed>>
     */
    public function fetchOrders(MarketplaceConnection $connection, array $options = []): array;

    /**
     * Menguji apakah konfigurasi/koneksi marketplace dapat digunakan.
     */
    public function testConnection(MarketplaceConnection $connection): bool;
}
