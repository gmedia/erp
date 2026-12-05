<?php

namespace App\Services\Assistant\Knowledge;

/**
 * Kamus sinonim domain ERP (Indonesia <-> Inggris) untuk perluasan kueri.
 *
 * Setiap entri dua arah. Frasa multi-kata dicocokkan lebih dulu agar
 * "pinjam mobil" tidak terpecah menjadi token generik.
 */
final class KnowledgeSynonyms
{
    /**
     * @var array<string, list<string>>
     */
    private const GROUPS = [
        'peminjaman kendaraan' => ['pinjam mobil', 'peminjaman mobil', 'pinjam kendaraan', 'vehicle loan', 'kendaraan'],
        'aset' => ['asset', 'aktiva'],
        'stok' => ['stock', 'persediaan'],
        'gudang' => ['warehouse', 'depot'],
        'persetujuan' => ['approval', 'approve', 'setujui'],
        'faktur' => ['invoice'],
        'tagihan' => ['bill'],
        'pembelian' => ['purchase', 'beli'],
        'purchase order' => ['po', 'pesanan pembelian'],
        'purchase request' => ['pr', 'permintaan pembelian'],
        'piutang' => ['ar', 'accounts receivable', 'piutang usaha'],
        'hutang' => ['ap', 'accounts payable', 'utang', 'hutang usaha'],
        'rekonsiliasi bank' => ['mutasi bank', 'bank reconciliation'],
        'penerimaan barang' => ['goods receipt', 'gr', 'penerimaan'],
        'jurnal umum' => ['general ledger', 'gl', 'jurnal'],
        'sales order' => ['so', 'pesanan penjualan'],
    ];

    /**
     * Peta frasa/token sumber -> daftar istilah ekuivalen (sudah dinormalisasi).
     *
     * @return array<string, list<string>>
     */
    public static function expansions(): array
    {
        $map = [];

        foreach (self::GROUPS as $canonical => $aliases) {
            $terms = array_values(array_unique([$canonical, ...$aliases]));

            foreach ($terms as $term) {
                $others = array_values(array_filter($terms, fn (string $other): bool => $other !== $term));
                $map[$term] = array_values(array_unique([...($map[$term] ?? []), ...$others]));
            }
        }

        return $map;
    }
}
