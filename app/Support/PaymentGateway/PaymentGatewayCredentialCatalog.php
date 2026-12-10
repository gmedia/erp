<?php

declare(strict_types=1);

namespace App\Support\PaymentGateway;

/**
 * Katalog field kredensial per driver payment gateway (T5B-PG-PR7, #1223).
 *
 * Dipakai validasi Request, daftar opsi UI, dan penggabungan kredensial saat update. Driver yang
 * belum punya entri (mis. adapter tambahan via PaymentGatewayManager::extend()) menerima kunci bebas
 * bergaya snake_case dengan nilai string, seluruhnya diperlakukan rahasia.
 */
final class PaymentGatewayCredentialCatalog
{
    public const KIND_SECRET = 'secret';

    public const KIND_TEXT = 'text';

    public const KIND_URL = 'url';

    public const KIND_CIDRS = 'cidrs';

    /**
     * @var array<string, array<string, array{kind: string, required: bool}>>
     */
    private const FIELDS = [
        'duitku' => [
            'merchant_code' => ['kind' => self::KIND_TEXT, 'required' => true],
            'api_key' => ['kind' => self::KIND_SECRET, 'required' => true],
            'sandbox_base_url' => ['kind' => self::KIND_URL, 'required' => false],
            'production_base_url' => ['kind' => self::KIND_URL, 'required' => false],
            'callback_url' => ['kind' => self::KIND_URL, 'required' => false],
            'return_url' => ['kind' => self::KIND_URL, 'required' => false],
            'allowed_cidrs' => ['kind' => self::KIND_CIDRS, 'required' => false],
        ],
        'xendit' => [
            'secret_key' => ['kind' => self::KIND_SECRET, 'required' => true],
            'api_version' => ['kind' => self::KIND_TEXT, 'required' => false],
            'base_url' => ['kind' => self::KIND_URL, 'required' => false],
            'success_return_url' => ['kind' => self::KIND_URL, 'required' => false],
            'allowed_cidrs' => ['kind' => self::KIND_CIDRS, 'required' => false],
        ],
    ];

    /**
     * @return array<string, array{kind: string, required: bool}>|null null bila driver tak punya katalog
     */
    public static function fieldsFor(string $driver): ?array
    {
        return self::FIELDS[$driver] ?? null;
    }

    /**
     * Definisi field untuk UI.
     *
     * @return list<array{key: string, kind: string, required: bool}>
     */
    public static function describe(string $driver): array
    {
        $fields = [];

        foreach (self::FIELDS[$driver] ?? [] as $key => $definition) {
            $fields[] = ['key' => $key, ...$definition];
        }

        return $fields;
    }

    /**
     * Kunci kredensial wajib terisi agar konfigurasi boleh diaktifkan.
     *
     * @return list<string>
     */
    public static function requiredKeys(string $driver): array
    {
        $required = [];

        foreach (self::FIELDS[$driver] ?? [] as $key => $definition) {
            if ($definition['required']) {
                $required[] = $key;
            }
        }

        return $required;
    }

    /**
     * Gabungkan kredensial tersimpan dengan input baru tanpa menimpa rahasia lama dengan nilai kosong:
     * nilai kosong/null berarti "pertahankan"; penghapusan hanya lewat `$clearKeys` eksplisit.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $incoming
     * @param  list<string>  $clearKeys
     * @return array<string, mixed>
     */
    public static function merge(array $current, array $incoming, array $clearKeys = []): array
    {
        $merged = $current;

        foreach ($incoming as $key => $value) {
            if (self::isBlank($value)) {
                continue;
            }

            $merged[$key] = $value;
        }

        foreach ($clearKeys as $key) {
            unset($merged[$key]);
        }

        return $merged;
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @return list<string> kunci yang terisi (nilai tidak pernah ikut)
     */
    public static function configuredKeys(array $credentials): array
    {
        $keys = [];

        foreach ($credentials as $key => $value) {
            if (! self::isBlank($value)) {
                $keys[] = (string) $key;
            }
        }

        sort($keys);

        return $keys;
    }

    private static function isBlank(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        return $value === [];
    }
}
