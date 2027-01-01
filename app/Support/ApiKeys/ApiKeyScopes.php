<?php

namespace App\Support\ApiKeys;

/**
 * Daftar scope API key yang diizinkan (T4E-PR1, #1088). Eksplisit; wildcard `*` ditolak.
 */
final class ApiKeyScopes
{
    public const PRODUCTS_READ = 'products:read';

    public const SALES_ORDERS_READ = 'sales_orders:read';

    public const CUSTOMER_INVOICES_READ = 'customer_invoices:read';

    public const STOCK_READ = 'stock:read';

    public const SUBSCRIPTIONS_READ = 'subscriptions:read';

    public const MANUFACTURING_READ = 'manufacturing:read';

    public const PROJECTS_READ = 'projects:read';

    public const MCP_READ = 'mcp:read';

    /**
     * Scope tulis opt-in (Issue #2306). Kunci lama tetap baca-saja karena scope tidak diberikan
     * otomatis; `*:read` tetap tidak pernah membuka method tulis (defense-in-depth middleware).
     */
    public const PRODUCTS_WRITE = 'products:write';

    public const SALES_ORDERS_WRITE = 'sales_orders:write';

    /**
     * @var list<string>
     */
    public const ALLOWED = [
        self::PRODUCTS_READ,
        self::SALES_ORDERS_READ,
        self::CUSTOMER_INVOICES_READ,
        self::STOCK_READ,
        self::SUBSCRIPTIONS_READ,
        self::MANUFACTURING_READ,
        self::PROJECTS_READ,
        self::PRODUCTS_WRITE,
        self::SALES_ORDERS_WRITE,
        self::MCP_READ,
    ];

    /**
     * Resource ber-allowlist field => scope yang membukanya.
     *
     * @var array<string, string>
     */
    public const RESOURCE_SCOPES = [
        FieldAllowlistFilter::PRODUCTS => self::PRODUCTS_READ,
        FieldAllowlistFilter::SALES_ORDERS => self::SALES_ORDERS_READ,
        FieldAllowlistFilter::CUSTOMER_INVOICES => self::CUSTOMER_INVOICES_READ,
        FieldAllowlistFilter::STOCK => self::STOCK_READ,
        FieldAllowlistFilter::SUBSCRIPTIONS => self::SUBSCRIPTIONS_READ,
        FieldAllowlistFilter::PRODUCTION_ORDERS => self::MANUFACTURING_READ,
        FieldAllowlistFilter::PROJECTS => self::PROJECTS_READ,
    ];

    public static function isWildcard(string $scope): bool
    {
        return str_contains($scope, '*');
    }
}
