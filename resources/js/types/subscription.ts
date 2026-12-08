export const SUBSCRIPTION_BILLING_INTERVALS = [
    'daily',
    'weekly',
    'monthly',
    'quarterly',
    'semi_annual',
    'annual',
] as const;

export type SubscriptionBillingInterval =
    (typeof SUBSCRIPTION_BILLING_INTERVALS)[number];

export const SUBSCRIPTION_STATUSES = [
    'draft',
    'trial',
    'active',
    'paused',
    'past_due',
    'cancelled',
    'expired',
] as const;

export type SubscriptionStatus = (typeof SUBSCRIPTION_STATUSES)[number];

export const SUBSCRIPTION_BILLING_RECORD_STATUSES = [
    'pending',
    'failed',
    'paid',
    'overdue',
    'cancelled',
] as const;

interface NamedRef {
    id: number;
    name: string;
}

interface CodedRef extends NamedRef {
    code: string;
}

export interface SubscriptionPlan {
    id: number;
    ulid: string;
    company_id: number | null;
    code: string | null;
    name: string;
    product_id: number;
    billing_interval: SubscriptionBillingInterval;
    billing_interval_count: number;
    price: string;
    setup_fee: string;
    trial_days: number;
    currency_id: number | null;
    tax_group_id: number | null;
    revenue_account_id: number | null;
    is_proratable: boolean;
    is_active: boolean;
    product: NamedRef | null;
    currency: { id: number; code: string } | null;
    tax_group: CodedRef | null;
    revenue_account: CodedRef | null;
    customer_subscriptions_count?: number;
}

export interface SubscriptionPlanPricePreview {
    unit_price: string;
    quantity: string;
    recurring_amount: string;
    setup_fee: string;
    price_source: 'price_list' | 'plan_price';
    product_price_id: number | null;
    is_tax_inclusive: boolean;
    currency: string;
    effective_date: string;
}

export interface CustomerSubscription {
    id: number;
    ulid: string;
    subscription_number: string;
    branch_id: number;
    customer_id: number;
    subscription_plan_id: number;
    status: SubscriptionStatus;
    quantity: string;
    unit_price: string | null;
    start_date: string;
    end_date: string | null;
    next_billing_date: string;
    auto_post_invoice: boolean;
    recognize_deferred_revenue: boolean;
    notes: string | null;
    customer: NamedRef | null;
    plan: {
        id: number;
        ulid: string;
        code: string | null;
        name: string;
        billing_interval: SubscriptionBillingInterval;
    } | null;
    branch: NamedRef | null;
    billing_records_count?: number;
}

export interface SubscriptionProration {
    period_start: string | null;
    period_end: string | null;
    effective_date: string;
    total_days: number;
    remaining_days: number;
    is_proratable: boolean;
    old_recurring_amount: string;
    new_recurring_amount: string;
    credit_amount: string;
    charge_amount: string;
    net_amount: string;
}

export interface SubscriptionPlanChangePreview {
    direction: 'upgrade' | 'downgrade' | 'lateral';
    old_plan_id: number;
    new_plan_id: number;
    old_unit_price: string;
    new_unit_price: string;
    old_quantity: string;
    new_quantity: string;
    price_source: string;
    product_price_id: number | null;
    proration: SubscriptionProration;
}

export interface SubscriptionBillingRecord {
    id: number;
    ulid: string;
    customer_subscription_id: number;
    customer_invoice_id: number | null;
    billing_type: 'recurring' | 'prorated';
    period_start: string;
    period_end: string;
    amount: string;
    tax_amount: string;
    discount_amount: string;
    total: string;
    prorated_amount: string | null;
    status: string;
    is_failed?: boolean;
    branch_id?: number | null;
    error_message: string | null;
    billed_at: string | null;
    paid_at: string | null;
    subscription?: {
        id: number;
        ulid: string;
        subscription_number: string;
        customer_name: string | null;
    } | null;
    invoice: {
        id: number;
        invoice_number: string;
        status: string;
    } | null;
}

export interface SubscriptionMrrCurrencyTotal {
    currency: string;
    mrr: string;
    arr: string;
    subscribers: number;
}

export interface SubscriptionBillingProblemTotal {
    currency: string;
    status: 'failed' | 'pending' | 'overdue';
    record_count: number;
    total: string;
}

export interface SubscriptionMrrSummary {
    as_of_date: string;
    branch_id: number | null;
    counts: Record<SubscriptionStatus, number>;
    revenue_subscribers: number;
    recurring: SubscriptionMrrCurrencyTotal[];
    churn: {
        window_days: number;
        cancelled_in_window: number;
        base: number;
        rate_percent: string;
    };
    billing: SubscriptionBillingProblemTotal[];
}

export interface SubscriptionBillingPreviewItem {
    customer_subscription_id: number;
    ulid: string;
    subscription_number: string;
    customer_name: string;
    next_billing_date: string;
    billing_type: 'recurring' | 'prorated' | null;
    period_start: string | null;
    period_end: string | null;
    net_amount: string | null;
    tax_amount: string | null;
    total: string | null;
    error: string | null;
}

export interface SubscriptionBillingPreview {
    as_of_date: string;
    count: number;
    estimated_net: string;
    estimated_tax: string;
    estimated_total: string;
    items: SubscriptionBillingPreviewItem[];
}

export interface SubscriptionBillingExecution {
    queued: boolean;
    as_of_date: string;
    processed?: number;
    created?: number;
    existing?: number;
    failed?: number;
    overdue_records?: number;
}
