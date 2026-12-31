import { expect, test, type Page } from '@playwright/test';

import { apiGet, firstId, sendJson } from '../business-flows/helpers';
import { expectResponseOk, login, searchAndWaitForApi } from '../helpers';

type Created = {
    data: { id: number; name: string; order_number: string };
};
type Warehouse = { id: number; branch_id: number | null };

const SETTING_LABEL = 'Accept orders beyond available stock';

async function create(page: Page, path: string, body: object) {
    const { status, json } = await sendJson(page, 'POST', path, body);
    expect(status, JSON.stringify(json)).toBe(201);

    return (json as unknown as Created).data;
}

/** Tanggal lokal hari ini, yyyy-MM-dd. */
function today(): string {
    const now = new Date();
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

/** Pesanan draf 25 unit untuk produk baru yang stoknya 10. */
async function createShortOrder(page: Page) {
    const suffix = `${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`;
    const unit = await create(page, '/api/units', { name: `Botol ${suffix}` });
    const product = await create(page, '/api/products', {
        code: `BRG-${suffix}`,
        name: `Air Mineral ${suffix}`,
        type: 'finished_good',
        product_category_id: await firstId(
            page,
            '/api/product-categories?per_page=1',
        ),
        unit_id: unit.id,
        cost: 2500,
        selling_price: 4000,
        billing_model: 'one_time',
        status: 'active',
    });

    const { data: warehouses } = await apiGet<{ data: Warehouse[] }>(
        page,
        '/api/warehouses?per_page=100',
    );
    const warehouse = warehouses.find((row) => row.branch_id !== null);
    expect(warehouse, 'gudang bercabang wajib ada').toBeTruthy();
    const branchId = Number(warehouse?.branch_id);
    const category = await firstId(page, '/api/customer-categories?per_page=1');
    const customer = await create(page, '/api/customers', {
        name: `Toko Sinar Jaya ${suffix}`,
        email: `toko-${suffix}@example.com`,
        phone: '081234567890',
        address: 'Jl. Melati No. 12',
        branch_id: branchId,
        category_id: category,
        status: 'active',
    });

    await create(page, '/api/stock-adjustments', {
        warehouse_id: warehouse?.id,
        adjustment_date: today(),
        adjustment_type: 'initial_stock',
        status: 'approved',
        items: [
            {
                product_id: product.id,
                unit_id: unit.id,
                quantity_adjusted: 10,
                unit_cost: 2500,
            },
        ],
    });

    const order = await create(page, '/api/sales-orders', {
        customer_id: customer.id,
        branch_id: branchId,
        default_warehouse_id: warehouse?.id,
        order_date: today(),
        items: [
            {
                item_type: 'stockable',
                product_id: product.id,
                unit_id: unit.id,
                quantity: 25,
            },
        ],
    });

    return { orderNumber: order.order_number, unitName: unit.name };
}

async function setBackorder(page: Page, enabled: boolean) {
    await page.goto('/admin-settings?group=sales');
    const toggle = page.getByRole('switch', { name: SETTING_LABEL });
    await expect(toggle).toBeVisible();

    if ((await toggle.isChecked()) !== enabled) {
        await toggle.click();
    }

    const saved = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/admin-settings' &&
            response.request().method() === 'PUT',
    );
    await page.getByTestId('save-sales-backorder-settings').click();
    await expectResponseOk(await saved);
}

test.describe('Pesanan melebihi stok', () => {
    test('pesanan 25 dengan stok 10 terkonfirmasi dan detailnya menampilkan kekurangan 15', async ({
        page,
    }) => {
        test.setTimeout(120000);
        await login(page);
        const { orderNumber, unitName } = await createShortOrder(page);

        await setBackorder(page, true);

        try {
            await page.goto('/sales-orders');
            await searchAndWaitForApi(
                page,
                page.getByPlaceholder('Search order number or notes...'),
                orderNumber,
                '/api/sales-orders',
            );
            const row = page.locator('tr', { hasText: orderNumber });
            await expect(row).toHaveCount(1);

            await row.getByRole('button', { name: 'Actions' }).click();
            await page.getByRole('menuitem', { name: 'Confirm Order' }).click();
            const confirmed = page.waitForResponse(
                (response) =>
                    /\/api\/sales-orders\/[0-9a-z]{26}\/confirm$/i.test(
                        new URL(response.url()).pathname,
                    ) && response.request().method() === 'POST',
            );
            await page.getByRole('button', { name: 'Yes, confirm' }).click();
            const response = await confirmed;
            await expectResponseOk(response);
            const [line] = (await response.json()).data.items;
            expect(line.shortage_quantity).toBe('15.00');

            await expect(row).toContainText('Confirmed');
            await row.getByRole('button', { name: 'Actions' }).click();
            await page.getByRole('menuitem', { name: 'View' }).click();
            const detail = page.getByRole('dialog', {
                name: 'Sales Order Details',
            });
            await expect(
                detail.getByRole('columnheader', { name: 'Shortage' }),
            ).toBeVisible();
            await expect(
                detail.getByRole('cell', { name: `15 ${unitName}` }),
            ).toBeVisible();
        } finally {
            // Pengaturan ini berlaku untuk seluruh instalasi, jadi dikembalikan ke bawaannya.
            await setBackorder(page, false);
        }
    });
});
