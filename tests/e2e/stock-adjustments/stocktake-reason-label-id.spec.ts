import {
    expect,
    test,
    type APIRequestContext,
    type Page,
} from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const LOCALE_KEY = 'app_locale';

type ListResponse = { data: Array<{ id: number }> };
type StocktakeResponse = { data: { id: number; ulid: string } };
type StocktakeDetailResponse = {
    data: { stock_adjustment_draft: { adjustment_number: string } };
};

async function apiJson<T>(
    request: APIRequestContext,
    token: string,
    path: string,
    init: { method?: 'GET' | 'POST' | 'PUT'; data?: unknown } = {},
): Promise<T> {
    const response = await request.fetch(path, {
        method: init.method ?? 'GET',
        data: init.data,
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    expect(
        response.ok(),
        `${init.method ?? 'GET'} ${path} should succeed`,
    ).toBeTruthy();

    return (await response.json()) as T;
}

async function createStocktakeDraftAdjustment(page: Page): Promise<string> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token).toBeTruthy();

    const bearer = token as string;
    const warehouses = await apiJson<ListResponse>(
        page.request,
        bearer,
        '/api/warehouses?per_page=1',
    );
    const products = await apiJson<ListResponse>(
        page.request,
        bearer,
        '/api/products?search=Meja%20Kerja%20Eksekutif&per_page=1',
    );
    const units = await apiJson<ListResponse>(
        page.request,
        bearer,
        '/api/units?per_page=1',
    );

    const warehouseId = warehouses.data[0].id;
    const productId = products.data[0].id;
    const unitId = units.data[0].id;
    const created = await apiJson<StocktakeResponse>(
        page.request,
        bearer,
        '/api/inventory-stocktakes',
        {
            method: 'POST',
            data: {
                warehouse_id: warehouseId,
                stocktake_date: new Date().toISOString().slice(0, 10),
                status: 'in_progress',
                items: [
                    {
                        product_id: productId,
                        unit_id: unitId,
                        system_quantity: 10,
                        counted_quantity: 7,
                    },
                ],
            },
        },
    );

    await apiJson<StocktakeResponse>(
        page.request,
        bearer,
        `/api/inventory-stocktakes/${created.data.ulid}`,
        {
            method: 'PUT',
            data: { status: 'completed' },
        },
    );

    const detail = await apiJson<StocktakeDetailResponse>(
        page.request,
        bearer,
        `/api/inventory-stocktakes/${created.data.ulid}`,
    );

    return detail.data.stock_adjustment_draft.adjustment_number;
}

test.describe('Dialog View penyesuaian hasil stok opname (locale id)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript((key) => {
            localStorage.setItem(key, 'id');
        }, LOCALE_KEY);

        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('kolom Alasan menampilkan label terjemahan, bukan kode stocktake_result', async ({
        page,
    }) => {
        test.setTimeout(120000);

        const stocktakeNumber = await createStocktakeDraftAdjustment(page);

        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-adjustments') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/stock-adjustments');
        await expectResponseOk(await listResponse);

        await page
            .getByPlaceholder('Cari penyesuaian stok...')
            .fill(stocktakeNumber);
        const row = page
            .locator('tbody tr')
            .filter({ hasText: stocktakeNumber })
            .first();
        await expect(row).toBeVisible({ timeout: 30000 });

        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: /Lihat|View/ }).click();

        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByText('Hasil Stok Opname', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            dialog.getByText('stocktake_result', { exact: true }),
        ).toHaveCount(0);
    });
});
