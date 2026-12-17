import { expect, type Page } from '@playwright/test';
import {
    accountId,
    apiGet,
    getFiscalYearId,
    sendJson,
} from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * Data prasyarat E2E Kontrabon & Giro Mundur (T7B1-PR6, #1604).
 *
 * Pelanggan, faktur, dan dokumen awal dibuat lewat API dengan data unik per
 * test, sehingga daftar faktur yang memenuhi syarat hanya berisi dokumen test
 * itu sendiri. URL API memakai `ulid` (Rule 10). Tanggal diketik di UI sebagai
 * dd/mm/yyyy sesuai pengaturan regional bawaan (`d/m/Y`).
 */

export const KONTRABON_API = '/api/kontrabons';
export const CHECK_API = '/api/post-dated-checks';
export const BANK_ACCOUNT_CODE = '11110';

const REVENUE_ACCOUNT_CODE = '41000';

export interface FinanceContext {
    branchId: number;
    categoryId: number;
    fiscalYearId: number;
    revenueAccountId: number;
}

export interface Customer {
    id: number;
    name: string;
}

export interface OpenInvoice {
    id: number;
    ulid: string;
    number: string;
    amount: number;
    dueDate: string;
    customer: Customer;
}

export interface KontrabonRecord {
    ulid: string;
    kontrabon_number: string;
    status: string;
    agreed_due_date: string | null;
    items: Array<{
        due_date: string | null;
        original_due_date: string | null;
    }>;
}

export interface CheckRecord {
    ulid: string;
    document_number: string;
    status: string;
    cleared_date: string | null;
    bounce_reason: string | null;
    bank_account: { code: string } | null;
    journals: Array<{ stage: string; entry_status: string }>;
}

/** Tanggal lokal `yyyy-MM-dd`, sama dengan nilai bawaan form di UI. */
export function isoDate(offsetDays = 0): string {
    const date = new Date();
    date.setDate(date.getDate() + offsetDays);
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

export function regionalDate(isoValue: string): string {
    const [year, month, day] = isoValue.split('-');

    return `${day}/${month}/${year}`;
}

export function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

export async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

/** Kontrabon dan giro mengikuti cabang kerja admin, bukan cabang pertama di daftar. */
export async function loadContext(page: Page): Promise<FinanceContext> {
    const me = await apiGet<{
        employee?: { current_employment?: { branch_id?: number } };
    }>(page, '/api/me');
    const branchId = Number(me.employee?.current_employment?.branch_id);
    expect(branchId, 'cabang kerja admin harus ada').toBeGreaterThan(0);

    const categories = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/customer-categories?per_page=1',
    );
    const category = categories.data[0];
    expect(category, 'kategori pelanggan harus ada').toBeTruthy();

    return {
        branchId,
        categoryId: Number(category?.id),
        fiscalYearId: await getFiscalYearId(page),
        revenueAccountId: await accountId(page, REVENUE_ACCOUNT_CODE),
    };
}

async function createCustomer(
    page: Page,
    context: FinanceContext,
): Promise<Customer> {
    const suffix = uniqueSuffix();
    const name = `PT Mitra Sejahtera ${suffix}`;
    const created = await sendJson(page, 'POST', '/api/customers', {
        name,
        email: `kontrabon.${suffix.toLowerCase()}@example.com`,
        phone: '081234567890',
        address: 'Jl. Merdeka No. 10, Jakarta Pusat',
        branch_id: context.branchId,
        category_id: context.categoryId,
        status: 'active',
    });
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    return { id: Number((created.json.data as { id: number }).id), name };
}

/** Pelanggan baru dengan satu faktur terkirim (sent) di cabang kerja admin. */
export async function createOpenInvoice(
    page: Page,
    context: FinanceContext,
    options: { amount: number; dueInDays: number },
): Promise<OpenInvoice> {
    const customer = await createCustomer(page, context);
    const dueDate = isoDate(options.dueInDays);
    const created = await sendJson(page, 'POST', '/api/customer-invoices', {
        customer_id: customer.id,
        branch_id: context.branchId,
        fiscal_year_id: context.fiscalYearId,
        invoice_date: isoDate(0),
        due_date: dueDate,
        currency: 'IDR',
        status: 'sent',
        items: [
            {
                account_id: context.revenueAccountId,
                description: 'Jasa distribusi barang wilayah Jabodetabek',
                quantity: 1,
                unit_price: options.amount,
                discount_percent: 0,
                tax_percent: 0,
            },
        ],
    });
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    const data = created.json.data as {
        id: number;
        ulid: string;
        invoice_number: string;
        amount_due: string;
    };
    expect(Number(data.amount_due)).toBe(options.amount);

    return {
        id: Number(data.id),
        ulid: data.ulid,
        number: data.invoice_number,
        amount: options.amount,
        dueDate,
        customer,
    };
}

export async function readInvoice(
    page: Page,
    invoice: OpenInvoice,
): Promise<{ status: string; amountDue: number; dueDate: string }> {
    const body = await apiGet<{
        data: { status: string; amount_due: string; due_date: string };
    }>(page, `/api/customer-invoices/${invoice.ulid}`);

    return {
        status: body.data.status,
        amountDue: Number(body.data.amount_due),
        dueDate: body.data.due_date.slice(0, 10),
    };
}

export async function readKontrabon(
    page: Page,
    ulid: string,
): Promise<KontrabonRecord> {
    const body = await apiGet<{ data: KontrabonRecord }>(
        page,
        `${KONTRABON_API}/${ulid}`,
    );

    return body.data;
}

export async function readCheck(
    page: Page,
    ulid: string,
): Promise<CheckRecord> {
    const body = await apiGet<{ data: CheckRecord }>(
        page,
        `${CHECK_API}/${ulid}`,
    );

    return body.data;
}

export async function createKontrabonViaApi(
    page: Page,
    invoice: OpenInvoice,
): Promise<KontrabonRecord> {
    const created = await sendJson(page, 'POST', KONTRABON_API, {
        type: 'receivable',
        customer_id: invoice.customer.id,
        agreed_due_date: isoDate(30),
        items: [{ customer_invoice_id: invoice.id }],
    });
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    return created.json.data as KontrabonRecord;
}

export async function createCheckViaApi(
    page: Page,
    invoice: OpenInvoice,
): Promise<CheckRecord> {
    const created = await sendJson(page, 'POST', CHECK_API, {
        direction: 'receivable',
        customer_id: invoice.customer.id,
        check_number: `BG-${uniqueSuffix()}`,
        issuer_bank_name: 'Bank Mandiri',
        issue_date: isoDate(0),
        maturity_date: isoDate(30),
        currency_code: 'IDR',
        exchange_rate: '1',
        amount: String(invoice.amount),
        allocations: [
            {
                customer_invoice_id: invoice.id,
                allocated_amount: String(invoice.amount),
            },
        ],
    });
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    return created.json.data as CheckRecord;
}
