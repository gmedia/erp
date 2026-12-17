<?php

namespace App\Support\ApiKeys;

/**
 * Tipe PHPStan respons OpenAPI 3.1 API eksternal v1 (T7B1-PR1, #1579).
 *
 * Properti tiap resource wajib sama persis (nama dan urutan) dengan
 * {@see FieldAllowlistFilter::SAFE_FIELDS}; kontrak ini diuji oleh
 * ExternalOpenApiContractTest. Jangan menambah field di luar allowlist.
 */
final class ExternalOpenApiSchema
{
    public const META = 'array{current_page: int, per_page: int, total: int, last_page: int}';

    public const PRODUCTS_ROW = 'array{code: string, name: string, type: string, category_name: ?string, unit_name: ?string, selling_price: ?string, cost: ?string, is_active: bool, updated_at: ?string}';

    public const PRODUCTS_LIST = 'array{data: list<' . self::PRODUCTS_ROW . '>, meta: ' . self::META . '}';

    public const PRODUCTS_DETAIL = 'array{data: ' . self::PRODUCTS_ROW . '}';

    public const SALES_ORDERS_ROW = 'array{ulid: string, order_number: string, order_date: ?string, delivery_date: ?string, status: string, currency_code: ?string, subtotal: ?string, tax_amount: ?string, total_amount: ?string, branch_name: ?string, updated_at: ?string}';

    public const SALES_ORDERS_LIST = 'array{data: list<' . self::SALES_ORDERS_ROW . '>, meta: ' . self::META . '}';

    public const SALES_ORDERS_DETAIL = 'array{data: ' . self::SALES_ORDERS_ROW . '}';

    public const CUSTOMER_INVOICES_ROW = 'array{invoice_number: string, invoice_date: ?string, due_date: ?string, status: string, currency_code: ?string, subtotal: ?string, tax_amount: ?string, total_amount: ?string, paid_amount: ?string, outstanding_amount: ?string, updated_at: ?string}';

    public const CUSTOMER_INVOICES_LIST = 'array{data: list<' . self::CUSTOMER_INVOICES_ROW . '>, meta: ' . self::META . '}';

    public const CUSTOMER_INVOICES_DETAIL = 'array{data: ' . self::CUSTOMER_INVOICES_ROW . '}';

    public const STOCK_ROW = 'array{product_code: string, product_name: string, warehouse_code: string, warehouse_name: string, balance_after: ?string, average_cost_after: ?string, last_movement_at: ?string}';

    public const STOCK_LIST = 'array{data: list<' . self::STOCK_ROW . '>, meta: ' . self::META . '}';

    public const SUBSCRIPTIONS_ROW = 'array{ulid: string, subscription_number: string, status: string, plan_code: string, plan_name: string, quantity: ?string, unit_price: ?string, currency_code: ?string, start_date: string, end_date: ?string, next_billing_date: string, auto_post_invoice: bool, branch_name: ?string, updated_at: ?string}';

    public const SUBSCRIPTIONS_LIST = 'array{data: list<' . self::SUBSCRIPTIONS_ROW . '>, meta: ' . self::META . '}';

    public const SUBSCRIPTIONS_DETAIL = 'array{data: ' . self::SUBSCRIPTIONS_ROW . '}';

    public const PRODUCTION_ORDERS_ROW = 'array{ulid: string, order_number: string, status: string, product_code: string, product_name: string, unit_name: ?string, quantity: ?string, quantity_completed: ?string, quantity_scrapped: ?string, planned_start_date: ?string, planned_end_date: ?string, actual_start_date: ?string, actual_end_date: ?string, total_cost: ?string, branch_name: ?string, updated_at: ?string}';

    public const PRODUCTION_ORDERS_LIST = 'array{data: list<' . self::PRODUCTION_ORDERS_ROW . '>, meta: ' . self::META . '}';

    public const PRODUCTION_ORDERS_DETAIL = 'array{data: ' . self::PRODUCTION_ORDERS_ROW . '}';

    public const PROJECTS_ROW = 'array{ulid: string, project_number: string, name: string, billing_type: string, status: string, currency_code: ?string, contract_value: ?string, budget_amount: ?string, start_date: ?string, target_end_date: ?string, actual_end_date: ?string, branch_name: ?string, updated_at: ?string}';

    public const PROJECTS_LIST = 'array{data: list<' . self::PROJECTS_ROW . '>, meta: ' . self::META . '}';

    public const PROJECTS_DETAIL = 'array{data: ' . self::PROJECTS_ROW . '}';
}
