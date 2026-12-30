import { expect, test, type Page } from '@playwright/test';

import { apiGet, sendJson } from '../business-flows/helpers';
import { pickLeafAccounts } from '../fixtures/accounting';
import { expectResponseOk, login, searchAndWaitForApi } from '../helpers';
import { createSupplierReturn } from './helpers';

interface ReturnDetail {
    id: number;
    ulid: string;
    purchase_order: { id: number; ulid: string };
    goods_receipt: { id: number };
    supplier: { id: number };
    warehouse: { id: number };
    return_date: string;
    items: Array<{ goods_receipt_item_id: number; product: { id: number } }>;
}

interface SavedRecord {
    id: number;
    ulid: string;
    status: string;
}

async function save(
    page: Page,
    method: 'POST' | 'PUT',
    path: string,
    body: unknown,
): Promise<SavedRecord> {
    const { status, json } = await sendJson(page, method, path, body);
    expect(status, `${method} ${path}`).toBeLessThan(300);

    return json.data as SavedRecord;
}

/**
 * Tagihan 5 unit @ 1.000 + PPN 11% beserta faktur pajak masukannya, lalu konfirmasi retur 2 unit.
 * Tagihan dibuat sebelum retur dikonfirmasi agar jumlahnya sama dengan penerimaan barang.
 */
async function billAndConfirmReturn(
    page: Page,
    returnNumber: string,
    taxInvoiceNumber: string,
): Promise<ReturnDetail> {
    const list = await apiGet<{ data: Array<{ ulid: string }> }>(
        page,
        `/api/supplier-returns?search=${encodeURIComponent(returnNumber)}&per_page=1`,
    );
    const { data: detail } = await apiGet<{ data: ReturnDetail }>(
        page,
        `/api/supplier-returns/${list.data[0].ulid}`,
    );
    const { data: order } = await apiGet<{
        data: { items: Array<{ id: number }> };
    }>(page, `/api/purchase-orders/${detail.purchase_order.ulid}`);
    const warehouses = await apiGet<{
        data: Array<{ id: number; branch_id: number }>;
    }>(page, '/api/warehouses?per_page=100');
    const years = await apiGet<{
        data: Array<{ id: number; start_date: string; end_date: string }>;
    }>(page, '/api/fiscal-years?per_page=50');
    const [expense] = await pickLeafAccounts(page, { type: 'expense' });
    const date = detail.return_date;
    const year = years.data.find(
        (row) =>
            row.start_date.slice(0, 10) <= date &&
            row.end_date.slice(0, 10) >= date,
    );
    const warehouse = warehouses.data.find(
        (row) => row.id === detail.warehouse.id,
    );

    const bill = await save(page, 'POST', '/api/supplier-bills', {
        supplier_id: detail.supplier.id,
        purchase_order_id: detail.purchase_order.id,
        goods_receipt_id: detail.goods_receipt.id,
        branch_id: warehouse?.branch_id,
        fiscal_year_id: year?.id,
        bill_date: date,
        due_date: date,
        currency: 'IDR',
        status: 'confirmed',
        items: [
            {
                purchase_order_item_id: order.items[0].id,
                goods_receipt_item_id: detail.items[0].goods_receipt_item_id,
                product_id: detail.items[0].product.id,
                account_id: expense.id,
                description: 'Meja kerja',
                quantity: 5,
                unit_price: 1000,
                tax_percent: 11,
            },
        ],
    });
    expect(bill.status, 'tagihan cocok dengan PO dan penerimaan').toBe(
        'confirmed',
    );

    const taxInvoice = await save(page, 'POST', '/api/tax-invoices', {
        source_type: 'App\\Models\\SupplierBill',
        source_id: bill.id,
        tax_invoice_number: taxInvoiceNumber,
        tax_date: date,
        dpp_idr: '5000',
        ppn_idr: '550',
    });
    await save(page, 'POST', `/api/tax-invoices/${taxInvoice.ulid}/ready`, {});
    await save(page, 'PUT', `/api/supplier-returns/${detail.ulid}`, {
        status: 'confirmed',
    });

    return detail;
}

test.describe('Supplier Return nota retur', () => {
    test('create a return note from the detail dialog, then show the note instead of the action', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const listed = page.waitForResponse((response) =>
            response.url().includes('/api/supplier-returns'),
        );
        await page.goto('/supplier-returns');
        await expectResponseOk(await listed);

        const suffix = String(Date.now()).slice(-10);
        const taxInvoiceNumber = `0400260${suffix}`;
        const noteNumber = `NR-${suffix}`;
        const returnNumber = await createSupplierReturn(page);
        const { ulid } = await billAndConfirmReturn(
            page,
            returnNumber,
            taxInvoiceNumber,
        );

        await searchAndWaitForApi(
            page,
            page.getByPlaceholder(/search/i),
            returnNumber,
            '/api/supplier-returns',
        );
        const row = page
            .locator('tbody tr')
            .filter({ hasText: returnNumber })
            .first();
        await expect(row.getByText('Confirmed', { exact: true })).toBeVisible();
        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'View' }).click();

        const section = page.getByTestId('supplier-return-nota-retur');
        await section.getByTestId('open-create-nota-retur').click();

        const dialog = page.getByRole('dialog', {
            name: 'Create purchase return note',
        });
        await expect(
            dialog.getByRole('combobox', { name: 'Original tax invoice' }),
        ).toContainText(taxInvoiceNumber);
        // 2 dari 5 unit: DPP 2.000 dan PPN 220, dihitung server.
        const preview = dialog.getByTestId('nota-retur-preview');
        await expect(preview).toContainText(/2[.,]000/);
        await expect(preview).toContainText('220');

        await dialog.getByLabel('Return note number').fill(noteNumber);
        const created = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .endsWith(`/api/supplier-returns/${ulid}/nota-retur`) &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Create', exact: true })
            .click();
        const response = await created;
        await expectResponseOk(response);
        expect((await response.json()).data).toMatchObject({
            direction: 'input',
            document_kind: 'nota_retur',
            dpp_idr: '2000.00',
            ppn_idr: '220.00',
        });

        await expect(dialog).toBeHidden();
        const summary = section.getByTestId('nota-retur-summary');
        await expect(summary).toContainText(noteNumber);
        await expect(summary).toContainText('Draft');
        await expect(
            section.getByTestId('open-create-nota-retur'),
        ).toBeHidden();
    });
});
