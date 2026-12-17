<?php

namespace App\Support\Webhooks;

/**
 * Daftar putih event domain yang boleh dilanggani webhook (T4E-PR2, #1091).
 * Wildcard (`*`, `sales_order.*`) dan event di luar daftar ditolak 422.
 */
final class WebhookEvents
{
    public const SALES_ORDER_CONFIRMED = 'sales_order.confirmed';

    public const DELIVERY_ORDER_DISPATCHED = 'delivery_order.dispatched';

    public const CUSTOMER_INVOICE_POSTED = 'customer_invoice.posted';

    public const CUSTOMER_INVOICE_PAID = 'customer_invoice.paid';

    public const SUBSCRIPTION_INVOICED = 'subscription.invoiced';

    public const PRODUCTION_ORDER_COMPLETED = 'production_order.completed';

    public const PROJECT_MILESTONE_BILLED = 'project.milestone_billed';

    public const INTERCOMPANY_POSTED = 'intercompany.posted';

    public const SUPPLIER_BILL_CONFIRMED = 'supplier_bill.confirmed';

    public const PURCHASE_ORDER_APPROVED = 'purchase_order.approved';

    public const STOCK_BELOW_REORDER = 'stock.below_reorder';

    public const SUPPLIER_BILL_MATCH_EXCEPTION = 'supplier_bill.match_exception';

    public const FINANCIAL_ANOMALY_DETECTED = 'financial_anomaly.detected';

    public const WEBHOOK_PING = 'webhook.ping';

    /** @var list<string> */
    public const ALLOWED = [
        self::SALES_ORDER_CONFIRMED,
        self::DELIVERY_ORDER_DISPATCHED,
        self::CUSTOMER_INVOICE_POSTED,
        self::CUSTOMER_INVOICE_PAID,
        self::SUBSCRIPTION_INVOICED,
        self::PRODUCTION_ORDER_COMPLETED,
        self::PROJECT_MILESTONE_BILLED,
        self::INTERCOMPANY_POSTED,
        self::WEBHOOK_PING,
    ];

    /**
     * Event domain Track 8 (BPA / 3-way match) yang dikenal bus event tetapi belum
     * diekspos ke katalog langganan UI webhook.
     *
     * @var list<string>
     */
    public const DOMAIN_EVENTS = [
        self::SUPPLIER_BILL_CONFIRMED,
        self::PURCHASE_ORDER_APPROVED,
        self::STOCK_BELOW_REORDER,
        self::SUPPLIER_BILL_MATCH_EXCEPTION,
        self::FINANCIAL_ANOMALY_DETECTED,
    ];

    public static function isWildcard(string $event): bool
    {
        return str_contains($event, '*');
    }

    public static function isAllowed(string $event): bool
    {
        return in_array($event, self::ALLOWED, true) || in_array($event, self::DOMAIN_EVENTS, true);
    }
}
