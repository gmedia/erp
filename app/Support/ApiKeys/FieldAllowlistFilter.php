<?php

namespace App\Support\ApiKeys;

use App\Models\ApiKey;

/**
 * Allowlist field non-PII per resource API eksternal (T4E-PR1, #1088).
 *
 * - Daftar field sengaja eksplisit; tidak ada `toArray()` model dan tidak ada data pribadi
 *   (NIK, NPWP, telepon/email/alamat pribadi, rekening bank, gaji/HR).
 * - Field identitas (`code`, `ulid`, `invoice_number`, `product_code` + `warehouse_code`) SELALU
 *   disertakan agar record dapat dirujuk.
 * - `allowed_fields` tersimpan per resource. Bila tidak dikirim/kosong untuk resource yang
 *   scope-nya diberikan, disimpan sebagai baseline aman penuh milik resource itu (eksplisit di DB).
 */
final class FieldAllowlistFilter
{
    public const PRODUCTS = 'products';

    public const SALES_ORDERS = 'sales_orders';

    public const CUSTOMER_INVOICES = 'customer_invoices';

    public const STOCK = 'stock';

    /**
     * Field aman per resource, sesuai urutan keluaran.
     *
     * @var array<string, list<string>>
     */
    public const SAFE_FIELDS = [
        self::PRODUCTS => [
            'code', 'name', 'type', 'category_name', 'unit_name',
            'selling_price', 'cost', 'is_active', 'updated_at',
        ],
        self::SALES_ORDERS => [
            'ulid', 'order_number', 'order_date', 'delivery_date', 'status', 'currency_code',
            'subtotal', 'tax_amount', 'total_amount', 'branch_name', 'updated_at',
        ],
        self::CUSTOMER_INVOICES => [
            'invoice_number', 'invoice_date', 'due_date', 'status', 'currency_code',
            'subtotal', 'tax_amount', 'total_amount', 'paid_amount', 'outstanding_amount', 'updated_at',
        ],
        self::STOCK => [
            'product_code', 'product_name', 'warehouse_code', 'warehouse_name',
            'balance_after', 'average_cost_after', 'last_movement_at',
        ],
    ];

    /**
     * Field identitas yang selalu keluar.
     *
     * @var array<string, list<string>>
     */
    public const IDENTIFIERS = [
        self::PRODUCTS => ['code'],
        self::SALES_ORDERS => ['ulid'],
        self::CUSTOMER_INVOICES => ['invoice_number'],
        self::STOCK => ['product_code', 'warehouse_code'],
    ];

    /**
     * @return list<string>
     */
    public static function resources(): array
    {
        return array_keys(self::SAFE_FIELDS);
    }

    /**
     * Field efektif sebuah key untuk resource: allowlist tersimpan (atau baseline bila kosong)
     * ditambah field identitas, selalu dalam subset daftar aman.
     *
     * @return list<string>
     */
    public static function fieldsFor(ApiKey $apiKey, string $resource): array
    {
        return self::normalizeResource($resource, $apiKey->allowed_fields[$resource] ?? []);
    }

    /**
     * @param  array<string, mixed>  $row  semua kandidat nilai aman, di-key nama field
     * @return array<string, mixed>
     */
    public static function filter(ApiKey $apiKey, string $resource, array $row): array
    {
        $output = [];

        foreach (self::fieldsFor($apiKey, $resource) as $field) {
            if (array_key_exists($field, $row)) {
                $output[$field] = $row[$field];
            }
        }

        return $output;
    }

    /**
     * Normalisasi allowed_fields untuk disimpan: tiap scope resource yang diberikan mendapat daftar
     * eksplisit (permintaan atau baseline) + identitas; resource tanpa scope dibuang.
     *
     * @param  list<string>  $scopes
     * @param  array<string, mixed>  $requested
     * @return array<string, list<string>>
     */
    public static function normalizeForScopes(array $scopes, array $requested): array
    {
        $normalized = [];

        foreach (ApiKeyScopes::RESOURCE_SCOPES as $resource => $scope) {
            if (! in_array($scope, $scopes, true)) {
                continue;
            }

            $fields = $requested[$resource] ?? [];
            $normalized[$resource] = self::normalizeResource($resource, is_array($fields) ? $fields : []);
        }

        return $normalized;
    }

    /**
     * @param  list<mixed>|array<mixed>  $fields
     * @return list<string>
     */
    private static function normalizeResource(string $resource, array $fields): array
    {
        $safe = self::SAFE_FIELDS[$resource] ?? [];

        $chosen = $fields === []
            ? $safe
            : [...self::IDENTIFIERS[$resource], ...array_filter($fields, 'is_string')];

        return array_values(array_filter($safe, fn (string $field): bool => in_array($field, $chosen, true)));
    }
}
