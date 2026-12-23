import { expect, test, type Locator, type Page } from '@playwright/test';

import {
    accountId,
    apiGet,
    firstId,
    netForAccount,
    readJournalByReference,
    sendJson,
    toNumber,
} from '../business-flows/helpers';
import {
    approveApprovableAsDelegate,
    expectResponseOk,
    login,
    searchAndWaitForApi,
    selectAsyncOption,
} from '../helpers';

const QUANTITY = 5;
const UNIT_PRICE = 120000;
const PRODUCT = 'Meja Kerja Eksekutif';
const GRIR_ACCOUNT_CODE = '21150';
const EXPENSE_ACCOUNT_CODE = '51000';

interface ReceivedOrder {
    poNumber: string;
    poLineId: number;
    productId: number;
    supplierName: string;
    branchName: string;
}

interface BillItem {
    purchase_order_item_id: number | null;
    goods_receipt_item_id: number | null;
    product_id: number | null;
    quantity: string;
}

interface Bill {
    ulid: string;
    bill_number: string;
    status: string;
    items: BillItem[];
}

/** PO disetujui + GR confirmed untuk satu produk stok, disiapkan lewat API. */
async function createReceivedOrder(page: Page): Promise<ReceivedOrder> {
    const today = new Date().toISOString().slice(0, 10);
    const warehouses = await apiGet<{
        data: Array<{ id: number; branch_id: number }>;
    }>(page, '/api/warehouses?per_page=1');
    const warehouse = warehouses.data[0];
    const branches = await apiGet<{
        data: Array<{ id: number; name: string }>;
    }>(page, '/api/branches?per_page=100');
    const branch = branches.data.find((row) => row.id === warehouse.branch_id);
    const suppliers = await apiGet<{
        data: Array<{ id: number; name: string }>;
    }>(page, '/api/suppliers?per_page=1');
    const productId = await firstId(
        page,
        `/api/products?search=${encodeURIComponent(PRODUCT)}&per_page=1`,
    );
    const unitId = await firstId(page, '/api/units?per_page=1');

    const po = await sendJson(page, 'POST', '/api/purchase-orders', {
        supplier_id: suppliers.data[0].id,
        warehouse_id: warehouse.id,
        order_date: today,
        currency: 'IDR',
        status: 'draft',
        items: [
            {
                product_id: productId,
                unit_id: unitId,
                quantity: QUANTITY,
                unit_price: UNIT_PRICE,
                discount_percent: 0,
                tax_percent: 0,
            },
        ],
    });
    expect(po.status).toBe(201);
    const order = po.json.data as {
        id: number;
        ulid: string;
        po_number: string;
        items: Array<{ id: number }>;
    };

    const states = await apiGet<{
        data: { available_transitions: Array<{ id: number; name: string }> };
    }>(page, `/api/entity-states/purchase_order/${order.ulid}`);
    const submit = states.data.available_transitions.find(
        (transition) => transition.name === 'Submit',
    );
    const submitted = await sendJson(
        page,
        'POST',
        `/api/entity-states/purchase_order/${order.ulid}/transition`,
        { transition_id: submit?.id },
    );
    expect(submitted.status).toBeLessThan(400);
    await approveApprovableAsDelegate(
        page,
        order.id,
        'Disetujui sesuai anggaran',
        'App\\Models\\PurchaseOrder',
    );

    const receipt = await sendJson(page, 'POST', '/api/goods-receipts', {
        purchase_order_id: order.id,
        warehouse_id: warehouse.id,
        receipt_date: today,
        status: 'confirmed',
        items: [
            {
                purchase_order_item_id: order.items[0].id,
                product_id: productId,
                unit_id: unitId,
                quantity_received: QUANTITY,
                quantity_accepted: QUANTITY,
                quantity_rejected: 0,
                unit_price: UNIT_PRICE,
            },
        ],
    });
    expect(receipt.status).toBe(201);
    expect((receipt.json.data as { status: string }).status).toBe('confirmed');

    return {
        poNumber: order.po_number,
        poLineId: order.items[0].id,
        productId,
        supplierName: suppliers.data[0].name,
        branchName: branch?.name ?? '',
    };
}

/** Item hanya memilih baris PO dan akun; sisanya terisi dari pesanan. */
async function addPurchaseOrderItem(page: Page, form: Locator): Promise<void> {
    await form.getByRole('button', { name: 'Add Item' }).click();
    const itemDialog = page.getByRole('dialog', { name: 'Add Item' });
    await selectAsyncOption(
        page,
        itemDialog.getByRole('combobox', { name: 'PO Item' }),
        PRODUCT,
    );
    await expect(itemDialog.getByLabel('Description')).toHaveValue(
        new RegExp(PRODUCT),
    );
    await expect(itemDialog.getByLabel('Quantity')).toHaveValue(
        String(QUANTITY),
    );
    await expect(itemDialog.getByLabel('Unit Price')).toHaveValue(
        String(UNIT_PRICE),
    );
    // Sengaja bukan 21150: jurnal hanya mengosongkan 21150 bila baris PO benar-benar cocok.
    await selectAsyncOption(
        page,
        itemDialog.getByRole('combobox', { name: 'Account' }),
        EXPENSE_ACCOUNT_CODE,
    );
    await itemDialog.getByRole('button', { name: 'Save Item' }).click();
    await expect(itemDialog).toBeHidden();
    await expect(
        form.locator('tbody tr').filter({ hasText: PRODUCT }),
    ).toHaveCount(1);
}

test('tagihan dari PO dan GR lewat layar mengirim baris PO dan langsung dikonfirmasi', async ({
    page,
}) => {
    test.setTimeout(180000);
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });

    const order = await createReceivedOrder(page);
    const years = await apiGet<{
        data: Array<{ name: string; status: string }>;
    }>(page, '/api/fiscal-years?per_page=50');
    const currentYear = String(new Date().getFullYear());
    const fiscalYear = years.data.find(
        (row) => row.status === 'open' && row.name.includes(currentYear),
    );
    expect(fiscalYear, 'open fiscal year for today').toBeTruthy();

    const listed = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname === '/api/supplier-bills',
    );
    await page.goto('/supplier-bills');
    await expectResponseOk(await listed);

    await page.getByRole('button', { name: 'Add', exact: true }).click();
    const form = page.getByRole('dialog', { name: 'Add New Supplier Bill' });
    await expect(form).toBeVisible();

    const pick = (name: string, value: string) =>
        selectAsyncOption(
            page,
            form.getByRole('combobox', { name, exact: true }),
            value,
        );
    await pick('Supplier', order.supplierName);
    await pick('Branch', order.branchName);
    await pick('Fiscal Year', fiscalYear?.name ?? '');
    await pick('Purchase Order', order.poNumber);
    await expect(
        form.getByRole('combobox', { name: 'Purchase Order', exact: true }),
    ).toContainText(order.poNumber);

    await addPurchaseOrderItem(page, form);

    // Mengganti PO membuang item yang menunjuk baris PO lama.
    const orders = await apiGet<{ data: Array<{ po_number: string }> }>(
        page,
        '/api/purchase-orders?per_page=5',
    );
    const otherPo = orders.data.find((row) => row.po_number !== order.poNumber);
    await pick('Purchase Order', otherPo?.po_number ?? '');
    await expect(form.getByText('No items added yet.')).toBeVisible();
    await pick('Purchase Order', order.poNumber);
    await addPurchaseOrderItem(page, form);

    // Simpan sebagai draft dulu agar jalur edit ikut membuktikan baris PO tidak hilang.
    const createResponse = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            new URL(response.url()).pathname === '/api/supplier-bills',
    );
    await form.getByRole('button', { name: 'Add', exact: true }).click();
    const created = await createResponse;
    expect(created.status()).toBe(201);
    const sent = created.request().postDataJSON() as {
        items: Array<{ purchase_order_item_id: string; product_id: string }>;
    };
    expect(sent.items[0].purchase_order_item_id).toBe(String(order.poLineId));
    expect(sent.items[0].product_id).toBe(String(order.productId));
    const draft = ((await created.json()) as { data: Bill }).data;
    expect(draft.status).toBe('draft');
    await expect(form).toBeHidden();

    await searchAndWaitForApi(
        page,
        page.getByPlaceholder(/search/i),
        draft.bill_number,
        '/api/supplier-bills',
    );
    await page
        .locator('tbody tr')
        .filter({ hasText: draft.bill_number })
        .first()
        .getByRole('button', { name: 'Actions' })
        .click();
    await page.getByRole('menuitem', { name: 'Edit' }).click();
    const editForm = page.getByRole('dialog', { name: 'Edit Supplier Bill' });
    await editForm.getByRole('button', { name: 'Edit item 1' }).click();
    const editItem = page.getByRole('dialog', { name: 'Edit Item' });
    await expect(
        editItem.getByRole('combobox', { name: 'PO Item' }),
    ).toContainText(PRODUCT);
    await editItem.getByRole('button', { name: 'Update Item' }).click();
    await expect(editItem).toBeHidden();

    await editForm.getByRole('combobox', { name: 'Status' }).click();
    await page.getByRole('option', { name: 'Confirmed', exact: true }).click();
    const updateResponse = page.waitForResponse(
        (response) =>
            response.request().method() === 'PUT' &&
            new URL(response.url()).pathname ===
                `/api/supplier-bills/${draft.ulid}`,
    );
    await editForm.getByRole('button', { name: 'Update', exact: true }).click();
    const updated = await updateResponse;
    await expectResponseOk(updated);
    const bill = ((await updated.json()) as { data: Bill }).data;

    expect(bill.status).toBe('confirmed');
    expect(bill.items[0].purchase_order_item_id).toBe(order.poLineId);
    expect(bill.items[0].goods_receipt_item_id).not.toBeNull();
    expect(toNumber(bill.items[0].quantity)).toBe(QUANTITY);

    const journal = await readJournalByReference(page, bill.bill_number);
    expect(
        netForAccount(journal, await accountId(page, GRIR_ACCOUNT_CODE)),
    ).toBeCloseTo(QUANTITY * UNIT_PRICE, 2);
});
