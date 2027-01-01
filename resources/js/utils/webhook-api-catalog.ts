/**
 * Katalog scope API key dan event webhook untuk UI admin (T4E-PR4, #1117).
 * Sinkron dengan `App\Support\ApiKeys\ApiKeyScopes`, `FieldAllowlistFilter` dan
 * `App\Support\Webhooks\WebhookEvents`; dijaga oleh `AdminUiCatalogParityTest`.
 */
export const API_KEY_SCOPE_VALUES = [
    'products:read',
    'sales_orders:read',
    'customer_invoices:read',
    'stock:read',
    'subscriptions:read',
    'manufacturing:read',
    'projects:read',
    'products:write',
    'sales_orders:write',
    'mcp:read',
] as const;

/** Resource ber-allowlist field => scope yang membukanya. */
export const API_KEY_RESOURCE_SCOPES: Record<string, string> = {
    products: 'products:read',
    sales_orders: 'sales_orders:read',
    customer_invoices: 'customer_invoices:read',
    stock: 'stock:read',
    subscriptions: 'subscriptions:read',
    production_orders: 'manufacturing:read',
    projects: 'projects:read',
};

/** Field non-PII yang boleh dipilih per resource. */
export const API_KEY_FIELD_OPTIONS: Record<string, readonly string[]> = {
    products: [
        'code',
        'name',
        'type',
        'category_name',
        'unit_name',
        'selling_price',
        'cost',
        'is_active',
        'updated_at',
    ],
    sales_orders: [
        'ulid',
        'order_number',
        'order_date',
        'delivery_date',
        'status',
        'currency_code',
        'subtotal',
        'tax_amount',
        'total_amount',
        'branch_name',
        'updated_at',
    ],
    customer_invoices: [
        'invoice_number',
        'invoice_date',
        'due_date',
        'status',
        'currency_code',
        'subtotal',
        'tax_amount',
        'total_amount',
        'paid_amount',
        'outstanding_amount',
        'updated_at',
    ],
    stock: [
        'product_code',
        'product_name',
        'warehouse_code',
        'warehouse_name',
        'balance_after',
        'average_cost_after',
        'last_movement_at',
    ],
    subscriptions: [
        'ulid',
        'subscription_number',
        'status',
        'plan_code',
        'plan_name',
        'quantity',
        'unit_price',
        'currency_code',
        'start_date',
        'end_date',
        'next_billing_date',
        'auto_post_invoice',
        'branch_name',
        'updated_at',
    ],
    production_orders: [
        'ulid',
        'order_number',
        'status',
        'product_code',
        'product_name',
        'unit_name',
        'quantity',
        'quantity_completed',
        'quantity_scrapped',
        'planned_start_date',
        'planned_end_date',
        'actual_start_date',
        'actual_end_date',
        'total_cost',
        'branch_name',
        'updated_at',
    ],
    projects: [
        'ulid',
        'project_number',
        'name',
        'billing_type',
        'status',
        'currency_code',
        'contract_value',
        'budget_amount',
        'start_date',
        'target_end_date',
        'actual_end_date',
        'branch_name',
        'updated_at',
    ],
};

/** Event domain yang dapat dilanggani (tanpa `webhook.ping`, yang dikirim lewat Test Ping). */
export const WEBHOOK_EVENT_VALUES = [
    'sales_order.confirmed',
    'delivery_order.dispatched',
    'customer_invoice.posted',
    'customer_invoice.paid',
    'subscription.invoiced',
    'production_order.completed',
    'project.milestone_billed',
    'intercompany.posted',
] as const;

/** `products:read` -> `products_read` (kunci terjemahan). */
export function catalogKey(value: string): string {
    return value.replace(/[:.]/g, '_');
}
