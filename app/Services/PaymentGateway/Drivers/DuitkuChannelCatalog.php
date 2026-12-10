<?php

declare(strict_types=1);

namespace App\Services\PaymentGateway\Drivers;

use InvalidArgumentException;

/**
 * Katalog statis pemetaan kode channel kanonis ERP ke kode metode pembayaran Duitku Merchant API v2.
 * Data-driven: menambah channel cukup menambah entri pada {@see self::CHANNELS}.
 */
final class DuitkuChannelCatalog
{
    public const CATEGORY_PAYMENT_LINK = 'payment_link';

    public const CATEGORY_CREDIT_CARD = 'credit_card';

    /**
     * Peta `kategori => [kode kanonis => kode metode Duitku]`.
     *
     * @var array<string, array<string, string>>
     */
    private const CHANNELS = [
        'virtual_account' => [
            'bca' => 'BC',
            'mandiri' => 'M2',
            'bni' => 'I1',
            'bri' => 'BR',
            'cimb' => 'B1',
            'permata' => 'BT',
            'bsi' => 'BV',
            'atm_bersama' => 'A1',
        ],
        'qris' => [
            'qris' => 'SP',
            'shopeepay' => 'SP',
            'shopeepay_qris' => 'SP',
            'nobu' => 'NQ',
            'nobu_qris' => 'NQ',
            'gudang_voucher' => 'GQ',
            'gudang_voucher_qris' => 'GQ',
        ],
        'ewallet' => [
            'ovo' => 'OV',
            'dana' => 'DA',
            'shopeepay' => 'SA',
            'shopeepay_app' => 'SA',
            'linkaja' => 'LA',
        ],
        self::CATEGORY_PAYMENT_LINK => [
            'payment_link' => 'VC',
            'credit_card' => 'VC',
            'vc' => 'VC',
        ],
        self::CATEGORY_CREDIT_CARD => [
            'credit_card' => 'VC',
            'payment_link' => 'VC',
            'vc' => 'VC',
        ],
    ];

    /**
     * @return array<string, array<string, string>>
     */
    public static function all(): array
    {
        return self::CHANNELS;
    }

    /**
     * Menerjemahkan kategori + kode kanal (kanonis, mis. `bca`, atau kode Duitku asli, mis. `BC`)
     * menjadi kode `paymentMethod` Duitku.
     *
     * @throws InvalidArgumentException bila kanal tidak dikenal
     */
    public static function resolvePaymentMethod(string $channelCategory, string $channelCode): string
    {
        $category = self::normalize($channelCategory);
        $code = self::normalize($channelCode);
        $channels = self::CHANNELS[$category] ?? null;

        if ($channels === null) {
            throw new InvalidArgumentException("Unsupported Duitku channel category [{$channelCategory}].");
        }

        if (isset($channels[$code])) {
            return $channels[$code];
        }

        foreach ($channels as $method) {
            if (strtolower($method) === $code) {
                return $method;
            }
        }

        throw new InvalidArgumentException("Unsupported Duitku channel [{$channelCode}] for category [{$channelCategory}].");
    }

    private static function normalize(string $value): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($value))), '_');
    }
}
