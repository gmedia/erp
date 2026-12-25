export const CUSTOMER_DOWN_PAYMENT_ENDPOINT = '/api/customer-down-payments';
export const CUSTOMER_DOWN_PAYMENT_QUERY_KEY = ['customer-down-payments'];

export const CUSTOMER_DOWN_PAYMENT_STATUSES = [
    'draft',
    'confirmed',
    'partially_applied',
    'fully_applied',
    'void',
] as const;

export type CustomerDownPaymentStatus =
    (typeof CUSTOMER_DOWN_PAYMENT_STATUSES)[number];

export const CUSTOMER_DOWN_PAYMENT_PAYMENT_METHODS = [
    'bank_transfer',
    'cash',
    'check',
    'giro',
    'credit_card',
    'other',
] as const;

export type CustomerDownPaymentPaymentMethod =
    (typeof CUSTOMER_DOWN_PAYMENT_PAYMENT_METHODS)[number];

export const BASE_CURRENCY_CODE = 'IDR';

export interface CustomerDownPaymentUserRef {
    id: number;
    name: string | null;
}

export interface CustomerDownPaymentCustomerRef {
    id: number;
    ulid: string;
    name: string | null;
}

export interface CustomerDownPaymentBranchRef {
    id: number;
    name: string | null;
}

export interface CustomerDownPaymentBankAccountRef {
    id: number;
    ulid: string;
    code: string;
    name: string;
}

export interface CustomerDownPaymentTaxGroupRef {
    id: number;
    code: string;
    name: string;
}

export interface CustomerDownPaymentJournalRef {
    id: number;
    ulid: string;
    entry_number: string | null;
}

export interface CustomerDownPaymentAllocation {
    id: number;
    ulid: string;
    customer_invoice: {
        id: number;
        ulid: string;
        invoice_number: string | null;
    } | null;
    application_date: string;
    amount: string;
    net_amount: string;
    tax_amount: string;
    status: 'active' | 'reversed';
    notes: string | null;
    journal_entry: CustomerDownPaymentJournalRef | null;
    reversal_date: string | null;
    reversal_reason: string | null;
    reversal_journal_entry: CustomerDownPaymentJournalRef | null;
    created_by: CustomerDownPaymentUserRef | null;
    created_at: string | null;
    reversed_by: CustomerDownPaymentUserRef | null;
    reversed_at: string | null;
}

export interface CustomerDownPayment {
    id: number;
    ulid: string;
    dp_number: string | null;
    customer: CustomerDownPaymentCustomerRef | null;
    branch: CustomerDownPaymentBranchRef | null;
    fiscal_year: CustomerDownPaymentBranchRef | null;
    dp_date: string;
    payment_method: CustomerDownPaymentPaymentMethod;
    bank_account: CustomerDownPaymentBankAccountRef | null;
    currency: string;
    exchange_rate: string;
    amount: string;
    tax_group: CustomerDownPaymentTaxGroupRef | null;
    tax_rule_id: number | null;
    rate_percent_snapshot: string | null;
    dpp_multiplier_snapshot: string | null;
    dpp_amount: string | null;
    tax_amount: string;
    tax_exchange_rate: string | null;
    tax_amount_idr: string | null;
    total_amount: string;
    base_amount: string;
    applied_amount: string;
    remaining_amount: string;
    status: CustomerDownPaymentStatus;
    reference: string | null;
    notes: string | null;
    journal_entry: CustomerDownPaymentJournalRef | null;
    created_by: CustomerDownPaymentUserRef | null;
    confirmed_by: CustomerDownPaymentUserRef | null;
    confirmed_at: string | null;
    created_at: string | null;
    updated_at: string | null;
    voided_by: CustomerDownPaymentUserRef | null;
    voided_at: string | null;
    void_reason: string | null;
    allocations?: CustomerDownPaymentAllocation[];
}

export interface EligibleDownPaymentInvoice {
    id: number;
    ulid: string;
    invoice_number: string | null;
    branch: { id: number; name: string } | null;
    invoice_date: string;
    due_date: string;
    status: string;
    currency: string;
    grand_total: string;
    tax_amount: string;
    amount_due: string;
}

export type CustomerDownPaymentAction =
    'edit' | 'confirm' | 'delete' | 'apply' | 'void';

export interface CustomerDownPaymentPermissions {
    edit: boolean;
    delete: boolean;
}

export function isForeignCurrency(currency: string): boolean {
    return currency.trim().toUpperCase() !== BASE_CURRENCY_CODE;
}

/**
 * Aksi tulis yang tersedia menurut status, izin, dan mata uang.
 * Uang muka valas belum bisa dipakai untuk faktur, jadi `apply` tidak ditawarkan.
 */
export function allowedDownPaymentActions(
    status: string,
    permissions: CustomerDownPaymentPermissions,
    currency: string,
): CustomerDownPaymentAction[] {
    const actions: CustomerDownPaymentAction[] = [];

    if (status === 'draft') {
        if (permissions.edit) {
            actions.push('edit', 'confirm');
        }

        if (permissions.delete) {
            actions.push('delete');
        }

        return actions;
    }

    if (status === 'confirmed') {
        if (permissions.edit) {
            if (!isForeignCurrency(currency)) {
                actions.push('apply');
            }

            actions.push('void');
        }

        return actions;
    }

    if (
        status === 'partially_applied' &&
        permissions.edit &&
        !isForeignCurrency(currency)
    ) {
        actions.push('apply');
    }

    return actions;
}

export function canReverseAllocation(
    status: string,
    canEdit: boolean,
): boolean {
    return canEdit && status === 'active';
}

function toCents(value: string): bigint {
    const normalized = value.trim();

    if (normalized === '') {
        return 0n;
    }

    const negative = normalized.startsWith('-');
    const unsigned = negative ? normalized.slice(1) : normalized;
    const [whole = '0', fraction = ''] = unsigned.split('.');
    const fractionDigits = (fraction + '00').slice(0, 2);
    const cents = BigInt(whole || '0') * 100n + BigInt(fractionDigits);

    return negative ? -cents : cents;
}

function centsToMoneyString(cents: bigint): string {
    const negative = cents < 0n;
    const absolute = negative ? -cents : cents;
    const whole = absolute / 100n;
    const fraction = (absolute % 100n).toString().padStart(2, '0');

    return `${negative ? '-' : ''}${whole}.${fraction}`;
}

/**
 * Nilai yang diusulkan untuk pemakaian: yang terkecil antara sisa uang muka dan
 * sisa tagihan faktur, dihitung dalam sen agar string uang tidak kehilangan presisi.
 */
export function proposedApplyAmount(
    remainingDownPayment: string,
    invoiceBalance: string,
): string {
    const remaining = toCents(remainingDownPayment);
    const invoice = toCents(invoiceBalance);
    const proposed = remaining < invoice ? remaining : invoice;

    return centsToMoneyString(proposed < 0n ? 0n : proposed);
}
