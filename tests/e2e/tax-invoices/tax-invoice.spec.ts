import { expect, Locator, Page, test } from '@playwright/test';
import {
    accountId,
    apiGet,
    firstId,
    getFiscalYearId,
    sendJson,
} from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * Faktur Pajak & Bukti Potong PPh (T1A-PR8, #986). Setiap test membuat datanya sendiri lewat
 * API dan tidak bergantung pada urutan atau data test lain. Route key di URL memakai `ulid`.
 */

const REVENUE_ACCOUNT_CODE = '41000';
const LIABILITY_ACCOUNT_CODE = '21000';

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

async function loginIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

interface SentInvoice {
    id: number;
    customerName: string;
}

async function createSentCustomerInvoice(page: Page): Promise<SentInvoice> {
    const fiscalYearId = await getFiscalYearId(page);
    const customerId = await firstId(page, '/api/customers?per_page=1');
    const branchId = await firstId(page, '/api/branches?per_page=1');
    const revenueAccountId = await accountId(page, REVENUE_ACCOUNT_CODE);
    const today = new Date().toISOString().slice(0, 10);
    const due = new Date(Date.now() + 30 * 24 * 3600 * 1000)
        .toISOString()
        .slice(0, 10);
    const description = `E2E Faktur ${uniqueSuffix()}`;
    const lineItem = {
        account_id: revenueAccountId,
        description,
        quantity: 1,
        unit_price: 1000000,
        tax_percent: 0,
    };
    const header = {
        customer_id: customerId,
        branch_id: branchId,
        fiscal_year_id: fiscalYearId,
        invoice_date: today,
        due_date: due,
        currency: 'IDR',
    };

    const created = await sendJson(page, 'POST', '/api/customer-invoices', {
        ...header,
        status: 'draft',
        items: [lineItem],
    });
    expect(created.status, 'create customer invoice').toBeLessThan(400);
    const id = Number((created.json.data as { id: number }).id);

    const sent = await sendJson(page, 'PUT', `/api/customer-invoices/${id}`, {
        ...header,
        status: 'sent',
        items: [lineItem],
    });
    expect(sent.status, 'send customer invoice').toBeLessThan(400);

    return { id, customerName: description };
}

async function createWithholdingTaxRule(page: Page): Promise<{ name: string }> {
    const suffix = uniqueSuffix();
    const name = `Utang PPh 23 E2E ${suffix}`;
    const group = await sendJson(page, 'POST', '/api/tax-groups', {
        code: `GRP-E2E-${suffix}`,
        name: `Grup E2E ${suffix}`,
        tax_category: 'withholding',
        is_active: true,
    });
    expect(group.status, 'create tax group').toBe(201);
    const groupId = Number((group.json.data as { id: number }).id);

    const liabilityAccountId = await accountId(page, LIABILITY_ACCOUNT_CODE);
    const rule = await sendJson(page, 'POST', '/api/tax-rules', {
        tax_group_id: groupId,
        code: `RULE-E2E-${suffix}`,
        name,
        tax_type: 'pph_23',
        rate_percent: '2.0000',
        dpp_basis_type: 'full_price',
        dpp_multiplier: '1',
        is_inclusive: false,
        is_withholding: true,
        is_creditable: false,
        account_id: liabilityAccountId,
        effective_from: new Date().toISOString().slice(0, 10),
        is_active: true,
    });
    expect(rule.status, 'create withholding tax rule').toBe(201);

    return { name };
}

async function pickSlipDate(page: Page, dialog: Locator): Promise<void> {
    await dialog.getByRole('button', { name: 'Tanggal bukti potong' }).click();
    await page
        .locator(
            '[data-slot="popover-content"] [role="gridcell"]:not([aria-disabled="true"]) button',
        )
        .first()
        .click();
}

async function fillMinimalWithholdingSlip(
    page: Page,
    dialog: Locator,
    values: {
        slipNumber: string;
        counterparty: string;
        dpp: string;
        ruleName: string;
    },
): Promise<void> {
    await dialog.getByRole('combobox', { name: 'Arah' }).click();
    await page
        .getByRole('option', { name: 'Dipotong (pembayaran pemasok)' })
        .click();
    await dialog.getByRole('combobox', { name: 'Cabang' }).click();
    await page.getByRole('listitem').first().getByRole('button').click();
    await dialog
        .getByRole('textbox', { name: 'Nomor bukti potong' })
        .fill(values.slipNumber);
    await pickSlipDate(page, dialog);
    await dialog
        .getByRole('textbox', { name: 'Nama lawan transaksi' })
        .fill(values.counterparty);
    await dialog.getByRole('textbox', { name: 'Jumlah DPP' }).fill(values.dpp);
    await dialog.getByRole('combobox', { name: 'Aturan pajak PPh' }).click();
    await page
        .getByRole('listitem')
        .getByRole('button', { name: values.ruleName })
        .first()
        .click();
}

async function createTaxInvoiceDraft(
    page: Page,
): Promise<{ ulid: string; number: string }> {
    const invoice = await createSentCustomerInvoice(page);
    const number = `010.000-26.${uniqueSuffix().slice(0, 8)}`;
    const { status, json } = await sendJson(page, 'POST', '/api/tax-invoices', {
        source_type: 'App\\Models\\CustomerInvoice',
        source_id: invoice.id,
        tax_invoice_number: number,
        tax_date: new Date().toISOString().slice(0, 10),
        transaction_code: '01',
    });
    expect(status, 'create tax invoice').toBe(201);

    return { ulid: (json.data as { ulid: string }).ulid, number };
}

test.describe('Faktur pajak (T1A-PR8)', () => {
    test('daftar faktur pajak memuat faktur yang baru dibuat', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const invoice = await createTaxInvoiceDraft(page);

        await page.goto('/tax-invoices');
        await page
            .getByPlaceholder('Cari faktur pajak...')
            .fill(invoice.number);

        await expect(
            page.getByRole('cell', { name: invoice.number }).first(),
        ).toBeVisible();
    });

    test('faktur draft dibuka dari daftar lalu ditandai siap', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const invoice = await createTaxInvoiceDraft(page);

        await page.goto('/tax-invoices');
        await page
            .getByPlaceholder('Cari faktur pajak...')
            .fill(invoice.number);
        const row = page.locator('tr', { hasText: invoice.number }).first();
        await expect(row).toBeVisible();
        await row
            .getByRole('button', { name: 'Aksi', exact: true })
            .first()
            .click();
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();

        const dialog = page.getByRole('dialog', { name: invoice.number });
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: 'Tandai siap' }).click();

        await expect
            .poll(async () => {
                const detail = await apiGet<{ data: { status: string } }>(
                    page,
                    `/api/tax-invoices/${invoice.ulid}`,
                );

                return detail.data.status;
            })
            .not.toBe('draft');
    });
});

test.describe('Bukti potong PPh (T1A-PR8)', () => {
    test('daftar bukti potong memuat tombol tambah dan kolom utama', async ({
        page,
    }) => {
        await loginIndonesian(page);

        await page.goto('/withholding-tax-slips');
        await expect(
            page.getByPlaceholder('Cari Bukti Potong PPh...'),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: 'Status' }),
        ).toBeVisible();
    });

    test('bukti potong baru dibuat lewat dialog UI', async ({ page }) => {
        await loginIndonesian(page);
        const slipNumber = `BP-E2E-${uniqueSuffix()}`;
        const counterparty = `Pihak ${uniqueSuffix()}`;
        const rule = await createWithholdingTaxRule(page);

        await page.goto('/withholding-tax-slips');
        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await fillMinimalWithholdingSlip(page, dialog, {
            slipNumber,
            counterparty,
            dpp: '1000000',
            ruleName: rule.name,
        });

        const saveResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/withholding-tax-slips') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();

        expect((await saveResponse).status()).toBeLessThan(300);
        await expect(dialog).toBeHidden();
        await page
            .getByPlaceholder('Cari Bukti Potong PPh...')
            .fill(slipNumber);
        await expect(
            page.getByRole('cell', { name: slipNumber }).first(),
        ).toBeVisible();
    });

    test('bukti potong draft diubah lewat dialog UI', async ({ page }) => {
        await loginIndonesian(page);
        const slipNumber = `BP-EDIT-${uniqueSuffix()}`;
        const updatedCounterparty = `Pihak Revisi ${uniqueSuffix()}`;
        const rule = await createWithholdingTaxRule(page);

        await page.goto('/withholding-tax-slips');
        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const createDialog = page.getByRole('dialog').first();
        await expect(createDialog).toBeVisible();
        await fillMinimalWithholdingSlip(page, createDialog, {
            slipNumber,
            counterparty: 'Pihak Awal',
            dpp: '500000',
            ruleName: rule.name,
        });
        await createDialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expect(createDialog).toBeHidden();

        await page
            .getByPlaceholder('Cari Bukti Potong PPh...')
            .fill(slipNumber);
        const row = page.locator('tr', { hasText: slipNumber }).first();
        await expect(row).toBeVisible();
        await row
            .getByRole('button', { name: 'Aksi', exact: true })
            .first()
            .click();
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();

        const editDialog = page.getByRole('dialog').first();
        await expect(editDialog).toBeVisible();
        await editDialog
            .getByRole('textbox', { name: 'Nama lawan transaksi' })
            .fill(updatedCounterparty);

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/withholding-tax-slips/') &&
                response.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();

        expect((await updateResponse).status()).toBeLessThan(300);
        await expect(editDialog).toBeHidden();
        await expect(
            page.getByRole('cell', { name: updatedCounterparty }).first(),
        ).toBeVisible();
    });
});

test.describe('Rekonsiliasi pajak (T1A-PR8)', () => {
    test('laporan rekonsiliasi SPT memuat ringkasan dan tabel', async ({
        page,
    }) => {
        await loginIndonesian(page);

        await page.goto('/reports/tax-reconciliation');
        await expect(page.getByText('Ringkasan PPN').first()).toBeVisible();
        await expect(page.getByRole('table').first()).toBeVisible();
    });
});
