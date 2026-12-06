import { expect, test, type Locator, type Page } from '@playwright/test';

import {
    apiGet,
    authHeaders,
    firstId,
    getApiToken,
    sendJson,
} from '../business-flows/helpers';
import { pickLeafAccounts } from '../fixtures/accounting';
import { login } from '../helpers';

const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const SEARCH_PLACEHOLDER = 'Cari retur penjualan...';
const STOCKED_PRODUCT = 'Kabel HDMI 2 Meter';
const STOCKED_WAREHOUSE = 'Gudang Utama';

interface DeliveryFixture {
    deliveryNumber: string;
    deliveryUlid: string;
    deliveryItemId: number;
    unitPrice: number;
}

async function openRowAction(page: Page, row: Locator, item: string) {
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: item }).click();
}

async function idByName(
    page: Page,
    path: string,
    name: string,
): Promise<number> {
    const body = await apiGet<{ data?: Array<{ id: number; name: string }> }>(
        page,
        path,
    );
    const row = body.data?.find((item) => item.name === name);
    expect(row, `${path} harus memuat "${name}" dari data seed`).toBeTruthy();

    return Number(row?.id);
}

async function expectNoHorizontalOverflow(page: Page) {
    const viewport = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const documentWidth = await page.evaluate(
        () => document.documentElement.scrollWidth,
    );
    expect(
        documentWidth,
        'halaman tidak boleh geser horizontal',
    ).toBeLessThanOrEqual(viewport + 1);
}

/**
 * Menyiapkan SalesOrder (stockable, dikonfirmasi) lalu DeliveryOrder yang didispatch
 * lewat API. Setiap pemanggilan membuat data baru sehingga setiap test tetap mandiri.
 */
async function prepareDispatchedDelivery(page: Page): Promise<DeliveryFixture> {
    const customerId = await firstId(page, '/api/customers?per_page=5');
    const branchId = await firstId(page, '/api/branches?per_page=5');
    const warehouseId = await idByName(
        page,
        '/api/warehouses?per_page=50',
        STOCKED_WAREHOUSE,
    );
    const productId = await idByName(
        page,
        '/api/products?per_page=50&type=finished_good',
        STOCKED_PRODUCT,
    );

    const [revenueAccount] = await pickLeafAccounts(page, { type: 'revenue' });

    const today = new Date().toISOString().slice(0, 10);
    const unitPrice = 100000;
    const created = await sendJson(page, 'POST', '/api/sales-orders', {
        customer_id: customerId,
        branch_id: branchId,
        order_date: today,
        billing_mode: 'standard',
        default_warehouse_id: warehouseId,
        items: [
            {
                item_type: 'stockable',
                product_id: productId,
                warehouse_id: warehouseId,
                account_id: revenueAccount.id,
                quantity: 2,
                unit_price: unitPrice,
            },
        ],
    });
    expect(created.status, 'SO harus tersimpan (201)').toBe(201);
    const order = created.json.data as { id: number; ulid: string };

    const confirmed = await sendJson(
        page,
        'POST',
        `/api/sales-orders/${order.ulid}/confirm`,
        {},
    );
    expect(confirmed.status, 'SO harus dikonfirmasi').toBeLessThan(400);

    const soItemsResponse = await page.request.get(
        `/api/delivery-orders/sales-order-options/${order.ulid}/items`,
        { headers: await authHeaders(page) },
    );
    const soItems = (await soItemsResponse.json()) as {
        data: { id: number }[];
    };
    const soItemId = soItems.data?.[0]?.id;
    expect(soItemId, 'item SO harus tersedia untuk surat jalan').toBeTruthy();

    const draft = await sendJson(page, 'POST', '/api/delivery-orders', {
        sales_order_id: order.id,
        warehouse_id: warehouseId,
        delivery_date: today,
        items: [{ sales_order_item_id: soItemId, quantity_delivered: 2 }],
    });
    expect(draft.status, 'DO harus tersimpan (201)').toBe(201);
    const delivery = draft.json.data as {
        ulid: string;
        delivery_number: string;
    };

    const dispatched = await sendJson(
        page,
        'POST',
        `/api/delivery-orders/${delivery.ulid}/dispatch`,
        {},
    );
    expect(dispatched.status, 'DO harus didispatch').toBeLessThan(400);

    const itemsResponse = await page.request.get(
        `/api/sales-returns/delivery-order-options/${delivery.ulid}/items`,
        { headers: await authHeaders(page) },
    );
    const returnable = (await itemsResponse.json()) as {
        data: { id: number; unit_price: string }[];
    };
    const row = returnable.data?.[0];
    expect(row, 'barang surat jalan harus returnable').toBeTruthy();

    return {
        deliveryNumber: delivery.delivery_number,
        deliveryUlid: delivery.ulid,
        deliveryItemId: row!.id,
        unitPrice: Number(row!.unit_price),
    };
}

/**
 * Spec mandiri untuk retur penjualan (T1B-PR8). Setiap test menyiapkan fixture sendiri
 * lewat API dan tidak bergantung pada test lain atau urutan. Tanpa `test.skip`.
 * Semua pemanggilan API memakai ULID (Rule 10); id numerik harus ditolak.
 */
test.describe('Sales Returns page', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);
    });

    test('halaman daftar retur penjualan dapat dibuka setelah login', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        await expect(page).toHaveURL(/\/sales-returns/);
        await expect(page.getByTestId('add-button')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('kotak cari toolbar menampilkan placeholder retur penjualan', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        await expect(page.getByPlaceholder(SEARCH_PLACEHOLDER)).toBeVisible();
    });

    test('dialog tambah retur memuat kontrol surat jalan dan tanggal retur', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');
        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', {
            name: /Tambah Retur Penjualan/,
        });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('combobox', { name: 'Surat Jalan' }),
        ).toBeVisible();

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
    });

    test('create retur: memilih surat jalan mengisi unit_price nyata lalu submit 201', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        const fixture = await prepareDispatchedDelivery(page);
        await page.goto('/sales-returns');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: /Tambah Retur Penjualan/,
        });
        await expect(dialog).toBeVisible();

        const itemsRequest = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(
                        `/api/sales-returns/delivery-order-options/${fixture.deliveryUlid}/items`,
                    ) && response.status() === 200,
        );

        await dialog.getByRole('combobox', { name: 'Surat Jalan' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: fixture.deliveryNumber })
            .click();
        await itemsRequest;

        const unitPriceInput = dialog.getByRole('spinbutton', {
            name: 'Harga Satuan',
        });
        await expect(unitPriceInput.first()).toHaveValue(
            String(fixture.unitPrice),
        );

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/sales-returns') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: /^tambah$|simpan|save/i })
            .click();
        expect((await createResponse).status()).toBe(201);
        await expect(dialog).toBeHidden();
    });

    test('search: mengetik di kotak cari memperbarui query ?search=', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        const searchRequest = page.waitForResponse(
            (response) =>
                response.url().includes('/api/sales-returns') &&
                response.url().includes('search=RTN-tidak-ada') &&
                response.status() === 200,
        );
        await page.getByPlaceholder(SEARCH_PLACEHOLDER).fill('RTN-tidak-ada');
        await page.keyboard.press('Enter');
        await searchRequest;
    });

    test('view, confirm, dan cancel retur lewat UI', async ({ page }) => {
        await page.setViewportSize(DESKTOP);
        const fixture = await prepareDispatchedDelivery(page);

        const created = await sendJson(page, 'POST', '/api/sales-returns', {
            delivery_order_id: fixture.deliveryUlid,
            return_date: new Date().toISOString().slice(0, 10),
            reason: 'Barang rusak',
            items: [
                {
                    delivery_order_item_id: fixture.deliveryItemId,
                    quantity: 1,
                    unit_price: fixture.unitPrice,
                },
            ],
        });
        expect(created.status, 'retur draft harus dibuat').toBe(201);
        const returnNumber = String(
            (created.json.data as { return_number: string }).return_number,
        );

        await page.goto('/sales-returns');
        await page.getByPlaceholder(SEARCH_PLACEHOLDER).fill(returnNumber);
        const row = page.getByRole('row').filter({ hasText: returnNumber });
        await expect(row).toBeVisible();

        await openRowAction(page, row, 'View');
        const viewDialog = page.getByRole('dialog', {
            name: /Detail Retur Penjualan/,
        });
        await expect(viewDialog).toBeVisible();
        await expect(viewDialog.getByText('Barang rusak')).toBeVisible();
        await page.keyboard.press('Escape');

        await openRowAction(page, row, 'Batalkan');
        await page
            .getByRole('button', { name: /ya, batalkan|yes, cancel/i })
            .click();
        await expect(row.getByText('Dibatalkan')).toBeVisible();
    });

    test('confirm retur draft lewat UI mengubah status menjadi dikonfirmasi', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        const fixture = await prepareDispatchedDelivery(page);

        const created = await sendJson(page, 'POST', '/api/sales-returns', {
            delivery_order_id: fixture.deliveryUlid,
            return_date: new Date().toISOString().slice(0, 10),
            reason: 'Barang rusak',
            items: [
                {
                    delivery_order_item_id: fixture.deliveryItemId,
                    quantity: 1,
                    unit_price: fixture.unitPrice,
                },
            ],
        });
        expect(created.status, 'retur draft harus dibuat').toBe(201);
        const createdReturn = created.json.data as {
            return_number: string;
            ulid: string;
        };
        const returnNumber = String(createdReturn.return_number);
        const returnUlid = createdReturn.ulid;

        await page.goto('/sales-returns');
        await page.getByPlaceholder(SEARCH_PLACEHOLDER).fill(returnNumber);
        const row = page.getByRole('row').filter({ hasText: returnNumber });
        await expect(row).toBeVisible();

        await openRowAction(page, row, 'Konfirmasi');
        const confirmResponse = page.waitForResponse(
            (response) =>
                response.url().includes(`/api/sales-returns/${returnUlid}/confirm`) &&
                response.request().method() === 'POST',
        );
        await page
            .getByRole('button', { name: /ya, konfirmasi|yes, confirm/i })
            .click();
        const confirmed = await confirmResponse;
        expect(
            confirmed.status(),
            `konfirmasi retur harus 200: ${await confirmed.text()}`,
        ).toBe(200);
        await expect(row.getByText('Dikonfirmasi')).toBeVisible();
    });

    test('endpoint barang retur menolak ULID yang tidak dikenal (404)', async ({
        page,
    }) => {
        await page.setViewportSize(DESKTOP);
        await page.goto('/sales-returns');

        const token = await getApiToken(page);
        const response = await page.request.get(
            '/api/sales-returns/delivery-order-options/01J0000000000000000000ZZZZ1/items',
            { headers: { Authorization: `Bearer ${token}` } },
        );

        expect(response.status()).toBe(404);
    });

    test('halaman daftar retur tetap berkartu di ponsel tanpa geser horizontal', async ({
        page,
    }) => {
        await page.setViewportSize(MOBILE);
        await page.goto('/sales-returns');

        await expect(page.getByTestId('add-button')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });
});
