import { expect, type Page } from '@playwright/test';
import {
    accountId,
    apiGet,
    getFiscalYearId,
    sendJson,
} from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * Data prasyarat E2E uang muka pelanggan (#2098).
 *
 * Setiap test membuat cabang, kategori, pelanggan, dan faktur sendiri lewat API
 * dengan nama unik sehingga tidak bergantung pada data demo atau urutan spec.
 */

export const DOWN_PAYMENT_API = '/api/customer-down-payments';
export const BANK_ACCOUNT_CODE = '11110';

const REVENUE_ACCOUNT_CODE = '41000';

export interface CustomerDownPaymentContext {
    branchId: number;
    branchName: string;
    categoryId: number;
    customerId: number;
    customerName: string;
    fiscalYearId: number;
    revenueAccountId: number;
    invoice: {
        id: number;
        ulid: string;
        number: string;
        amount: number;
        dueDate: string;
    };
}

export interface DownPaymentAllocationRecord {
    ulid: string;
    status: string;
    amount: string;
    customer_invoice: {
        id: number;
        ulid: string;
        invoice_number: string | null;
    } | null;
    journal_entry: { entry_number: string | null } | null;
    reversal_journal_entry: { entry_number: string | null } | null;
}

export interface DownPaymentRecord {
    ulid: string;
    dp_number: string;
    status: string;
    amount: string;
    total_amount: string;
    applied_amount: string;
    remaining_amount: string;
    void_reason: string | null;
    allocations?: DownPaymentAllocationRecord[];
}

export interface InvoiceBalance {
    status: string;
    amountDue: number;
    downPaymentApplied: number;
    amountReceived: number;
}

export function isoDate(offsetDays = 0): string {
    const date = new Date();
    date.setDate(date.getDate() + offsetDays);
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

export async function preparePage(page: Page): Promise<void> {
    await login(page, undefined, undefined, { requireDashboard: false });
}

export async function createContext(
    page: Page,
    options: { invoiceAmount: number },
): Promise<CustomerDownPaymentContext> {
    const suffix = uniqueSuffix();
    const branchName = `Cabang Operasional ${suffix}`;
    const categoryName = `Distribusi ${suffix}`;
    const customerName = `PT Mitra Distribusi ${suffix}`;

    const branch = await sendJson(page, 'POST', '/api/branches', {
        name: branchName,
    });
    expect(branch.status, JSON.stringify(branch.json)).toBe(201);
    const branchId = Number((branch.json.data as { id: number }).id);

    const category = await sendJson(page, 'POST', '/api/customer-categories', {
        name: categoryName,
    });
    expect(category.status, JSON.stringify(category.json)).toBe(201);
    const categoryId = Number((category.json.data as { id: number }).id);

    const customer = await sendJson(page, 'POST', '/api/customers', {
        name: customerName,
        email: `down-payment.${suffix.toLowerCase()}@example.com`,
        phone: '081234567890',
        address: 'Jl. Merdeka No. 10, Jakarta Pusat',
        branch_id: branchId,
        category_id: categoryId,
        status: 'active',
    });
    expect(customer.status, JSON.stringify(customer.json)).toBe(201);
    const customerId = Number((customer.json.data as { id: number }).id);

    const fiscalYearId = await getFiscalYearId(page);
    const revenueAccountId = await accountId(page, REVENUE_ACCOUNT_CODE);
    const dueDate = isoDate(30);
    const invoice = await sendJson(page, 'POST', '/api/customer-invoices', {
        customer_id: customerId,
        branch_id: branchId,
        fiscal_year_id: fiscalYearId,
        invoice_date: isoDate(0),
        due_date: dueDate,
        currency: 'IDR',
        status: 'sent',
        items: [
            {
                account_id: revenueAccountId,
                description: 'Jasa distribusi barang wilayah Jabodetabek',
                quantity: 1,
                unit_price: options.invoiceAmount,
                discount_percent: 0,
                tax_percent: 0,
            },
        ],
    });
    expect(invoice.status, JSON.stringify(invoice.json)).toBe(201);
    const invoiceData = invoice.json.data as {
        id: number;
        ulid: string;
        invoice_number: string;
        amount_due: string;
    };
    expect(Number(invoiceData.amount_due)).toBe(options.invoiceAmount);

    return {
        branchId,
        branchName,
        categoryId,
        customerId,
        customerName,
        fiscalYearId,
        revenueAccountId,
        invoice: {
            id: Number(invoiceData.id),
            ulid: invoiceData.ulid,
            number: invoiceData.invoice_number,
            amount: options.invoiceAmount,
            dueDate,
        },
    };
}

export async function readInvoice(
    page: Page,
    ulid: string,
): Promise<InvoiceBalance> {
    const body = await apiGet<{
        data: {
            status: string;
            amount_due: string;
            down_payment_applied: string;
            amount_received: string;
        };
    }>(page, `/api/customer-invoices/${ulid}`);

    return {
        status: body.data.status,
        amountDue: Number(body.data.amount_due),
        downPaymentApplied: Number(body.data.down_payment_applied),
        amountReceived: Number(body.data.amount_received),
    };
}

export async function readDownPayment(
    page: Page,
    ulid: string,
): Promise<DownPaymentRecord> {
    const body = await apiGet<{ data: DownPaymentRecord }>(
        page,
        `${DOWN_PAYMENT_API}/${ulid}`,
    );

    return body.data;
}

export async function createDownPaymentViaApi(
    page: Page,
    context: CustomerDownPaymentContext,
    options: { amount: string; reference: string },
): Promise<DownPaymentRecord> {
    const bankAccountId = await accountId(page, BANK_ACCOUNT_CODE);
    const created = await sendJson(page, 'POST', DOWN_PAYMENT_API, {
        customer_id: context.customerId,
        branch_id: context.branchId,
        dp_date: isoDate(0),
        payment_method: 'bank_transfer',
        bank_account_id: bankAccountId,
        currency: 'IDR',
        amount: options.amount,
        reference: options.reference,
    });
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    return created.json.data as DownPaymentRecord;
}

export async function confirmDownPaymentViaApi(
    page: Page,
    downPayment: DownPaymentRecord,
): Promise<DownPaymentRecord> {
    const confirmed = await sendJson(
        page,
        'POST',
        `${DOWN_PAYMENT_API}/${downPayment.ulid}/confirm`,
        {},
    );
    expect(confirmed.status, JSON.stringify(confirmed.json)).toBe(200);

    return confirmed.json.data as DownPaymentRecord;
}

export async function applyDownPaymentViaApi(
    page: Page,
    downPayment: DownPaymentRecord,
    invoiceId: number,
    amount: string,
): Promise<DownPaymentRecord> {
    const applied = await sendJson(
        page,
        'POST',
        `${DOWN_PAYMENT_API}/${downPayment.ulid}/allocations`,
        {
            customer_invoice_id: invoiceId,
            amount,
        },
    );
    expect(applied.status, JSON.stringify(applied.json)).toBe(201);

    return applied.json.data as DownPaymentRecord;
}
