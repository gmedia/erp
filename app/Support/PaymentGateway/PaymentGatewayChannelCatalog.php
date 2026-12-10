<?php

declare(strict_types=1);

namespace App\Support\PaymentGateway;

use App\Services\PaymentGateway\Drivers\DuitkuChannelCatalog;

/**
 * Katalog kanal yang boleh dipilih admin per driver pada UI pengaturan (T5B-PG-PR7, #1223).
 * Hanya kategori yang didukung dialog bayar faktur (VA dan QRIS); kode kanal mengikuti
 * konvensi masing-masing adapter (Duitku: kanonis huruf kecil, Xendit: kode bank huruf besar).
 */
final class PaymentGatewayChannelCatalog
{
    public const CATEGORIES = ['virtual_account', 'qris'];

    /**
     * @var array{virtual_account: list<string>, qris: list<string>}
     */
    private const XENDIT = [
        'virtual_account' => ['BCA', 'BNI', 'BRI', 'MANDIRI', 'PERMATA', 'BSI', 'CIMB'],
        'qris' => ['QRIS'],
    ];

    /**
     * @return array<string, list<string>> kategori => daftar kode kanal
     */
    public static function forDriver(string $driver): array
    {
        if ($driver === 'duitku') {
            $all = DuitkuChannelCatalog::all();
            $channels = [];

            foreach (self::CATEGORIES as $category) {
                $channels[$category] = array_keys($all[$category] ?? []);
            }

            return $channels;
        }

        if ($driver === 'xendit') {
            return self::XENDIT;
        }

        return [];
    }
}
