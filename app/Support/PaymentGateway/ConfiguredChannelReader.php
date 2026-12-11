<?php

declare(strict_types=1);

namespace App\Support\PaymentGateway;

use App\Models\PaymentGatewayConfig;

/**
 * Membaca kanal aktif yang dikonfigurasi admin pada satu `PaymentGatewayConfig`
 * (T5B-PG-PR7, #1223; dipakai ulang portal pelanggan T5B-PR3, #1294).
 *
 * Bentuk `supported_channels` boleh berupa daftar `[kode, ...]` atau peta
 * `[kode => bool|{is_active, flat_fee, percent_fee}]`; entri nonaktif dibuang.
 */
final class ConfiguredChannelReader
{
    /**
     * @return array<string, list<array{code: string, flat_fee: string|null, percent_fee: string|null}>>
     */
    public static function forConfig(PaymentGatewayConfig $config): array
    {
        $result = [];

        foreach ((array) $config->supported_channels as $category => $codes) {
            if (! is_array($codes)) {
                continue;
            }

            $entries = [];

            foreach ($codes as $key => $entry) {
                $code = is_int($key) ? (string) $entry : (string) $key;
                $settings = is_array($entry) ? $entry : [];

                if ($entry === false || (array_key_exists('is_active', $settings) && ! filter_var($settings['is_active'], FILTER_VALIDATE_BOOLEAN))) {
                    continue;
                }

                $entries[] = [
                    'code' => $code,
                    'flat_fee' => isset($settings['flat_fee']) ? (string) $settings['flat_fee'] : null,
                    'percent_fee' => isset($settings['percent_fee']) ? (string) $settings['percent_fee'] : null,
                ];
            }

            if ($entries !== []) {
                $result[(string) $category] = $entries;
            }
        }

        return $result;
    }
}
