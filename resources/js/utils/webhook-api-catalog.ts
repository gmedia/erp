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
] as const;

/** Resource ber-allowlist field => scope yang membukanya. */
export const API_KEY_RESOURCE_SCOPES: Record<string, string> = {
    products: 'products:read',
    sales_orders: 'sales_orders:read',
    customer_invoices: 'customer_invoices:read',
    stock: 'stock:read',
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
