<?php

namespace App\Support\Database;

/**
 * Menyusun fragmen konfigurasi read/write untuk koneksi MariaDB/MySQL
 * dengan replika baca (read replica) opsional.
 *
 * Helper ini murni (tanpa env()/DB) agar config/database.php tetap deklaratif,
 * cepat saat `config:cache`, dan aman di-var_export: hanya mengembalikan array
 * dan skalar, tanpa Closure.
 *
 * Bila tidak ada host replika, hasilnya array kosong sehingga koneksi tetap
 * memakai satu host DB_HOST persis seperti instalasi single-node
 * (Sail, CI, dan on-premise default).
 */
final class ReplicaConnectionConfig
{
    /**
     * Fragmen konfigurasi `read`/`write`/`sticky`, atau array kosong bila
     * tidak ada replika sehingga koneksi tetap single-host.
     *
     * @return array{read?: array{host: list<string>}, write?: array{host: list<string>}, sticky?: bool}
     */
    public static function make(?string $readHosts, string $writeHost, mixed $sticky = null): array
    {
        $hosts = self::parseHosts($readHosts);

        if ($hosts === []) {
            return [];
        }

        return [
            'read' => ['host' => $hosts],
            'write' => ['host' => [$writeHost]],
            'sticky' => filter_var($sticky ?? true, FILTER_VALIDATE_BOOL),
        ];
    }

    /**
     * Pisahkan daftar host berdelimiter koma, pangkas spasi, dan buang entri kosong.
     *
     * @return list<string>
     */
    public static function parseHosts(?string $value): array
    {
        if ($value === null) {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $value)),
            static fn (string $host): bool => $host !== '',
        ));
    }
}
