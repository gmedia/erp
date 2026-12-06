import {
    expect,
    test,
    type APIRequestContext,
    type Page,
} from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const API_BASE = '/api/warehouse-reorder-points';

type Named = { id: number; name: string };

async function apiHeaders(page: Page): Promise<Record<string, string>> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) {
        throw new Error('api_token tidak ditemukan setelah login');
    }
    return { Authorization: `Bearer ${token}`, Accept: 'application/json' };
}

async function fetchList<T>(
    request: APIRequestContext,
    headers: Record<string, string>,
    path: string,
    perPage: number,
): Promise<T[]> {
    const response = await request.get(path, {
        headers,
        params: { per_page: perPage },
    });
    expect(response.ok()).toBeTruthy();
    return ((await response.json()) as { data: T[] }).data;
}

// Mencari gudang & produk yang belum punya titik (data mandiri, tidak bergantung urutan seed).
async function findFreePair(page: Page): Promise<{
    warehouse: Named;
    product: Named;
    headers: Record<string, string>;
}> {
    const headers = await apiHeaders(page);
    const warehouses = await fetchList<Named>(
        page.request,
        headers,
        '/api/warehouses',
        50,
    );
    const products = await fetchList<Named>(
        page.request,
        headers,
        '/api/products',
        100,
    );
    const points = await fetchList<{
        warehouse_id: number;
        product_id: number;
    }>(page.request, headers, API_BASE, 500);
    const taken = new Set(
        points.map((p) => `${p.warehouse_id}:${p.product_id}`),
    );

    for (const warehouse of warehouses) {
        const product = products.find(
            (p) => !taken.has(`${warehouse.id}:${p.id}`),
        );
        if (product) {
            return { warehouse, product, headers };
        }
    }
    throw new Error(
        'Tidak ada pasangan gudang-produk yang belum punya titik pemesanan ulang',
    );
}

// Membuat titik lewat API dengan pasangan yang belum terpakai (data mandiri per test).
async function createPointViaApi(
    page: Page,
    options: { minQty: string; reorderQty: string },
): Promise<{ productName: string }> {
    const { warehouse, product, headers } = await findFreePair(page);
    const response = await page.request.post(API_BASE, {
        headers,
        data: {
            warehouse_id: warehouse.id,
            product_id: product.id,
            min_qty: options.minQty,
            reorder_qty: options.reorderQty,
            lead_time_days: 5,
            is_active: true,
        },
    });
    expect(response.status()).toBe(201);
    return { productName: product.name };
}

test.describe('Reorder Points', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('halaman dapat dibuka dari sidebar dan menampilkan kedua tab', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto('/reorder-points');

        const sidebarLink = page
            .getByRole('link', { name: 'Titik Pemesanan Ulang' })
            .first();
        await expect(sidebarLink).toBeVisible({ timeout: 15000 });
        await expect(
            page.getByRole('tab', { name: 'Titik Pemesanan Ulang' }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Peringatan Stok Rendah' }),
        ).toBeVisible();
    });

    test('membuat, mengubah (initialLabel tampil), dan menghapus lewat dialog', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const { warehouse, product } = await findFreePair(page);

        await page.goto('/reorder-points');
        await expect(
            page.getByRole('tab', { name: 'Titik Pemesanan Ulang' }),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Titik Pemesanan Ulang',
        });

        await createDialog.getByRole('combobox', { name: 'Gudang' }).click();
        await page.getByPlaceholder('Search...').last().fill(warehouse.name);
        await page
            .getByRole('listitem')
            .getByRole('button', { name: warehouse.name })
            .first()
            .click();

        await createDialog.getByRole('combobox', { name: 'Produk' }).click();
        await page.getByPlaceholder('Search...').last().fill(product.name);
        await page
            .getByRole('listitem')
            .getByRole('button', { name: product.name })
            .first()
            .click();

        await createDialog.getByLabel('Qty Minimum', { exact: true }).fill('9');
        await createDialog
            .getByLabel('Qty Pemesanan Ulang', { exact: true })
            .fill('25');

        const createPromise = page.waitForResponse(
            (r) =>
                r.url().includes(API_BASE) && r.request().method() === 'POST',
        );
        await createDialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        expect((await createPromise).status()).toBe(201);
        await expect(createDialog).toBeHidden();

        const row = page
            .locator('tbody tr')
            .filter({ hasText: product.name })
            .first();
        await expect(row).toBeVisible({ timeout: 15000 });
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Titik Pemesanan Ulang',
        });
        await expect(
            editDialog.getByRole('combobox', { name: 'Produk' }),
        ).toContainText(product.name);
        await expect(
            editDialog.getByLabel('Qty Minimum', { exact: true }),
        ).toHaveValue(/^9(\.0+)?$/);

        await editDialog.getByLabel('Qty Minimum', { exact: true }).fill('12');
        const updatePromise = page.waitForResponse(
            (r) => r.url().includes(API_BASE) && r.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        expect((await updatePromise).status()).toBe(200);
        await expect(editDialog).toBeHidden();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        const deletePromise = page.waitForResponse(
            (r) =>
                r.url().includes(API_BASE) && r.request().method() === 'DELETE',
        );
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Hapus' })
            .click();
        expect((await deletePromise).ok()).toBeTruthy();
    });

    test('pencarian memfilter daftar titik pemesanan ulang', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const { productName } = await createPointViaApi(page, {
            minQty: '7.0000',
            reorderQty: '15.0000',
        });

        await page.goto('/reorder-points');
        const searchInput = page.getByRole('textbox').first();
        const searchPromise = page.waitForResponse(
            (r) =>
                r.url().includes(API_BASE) &&
                r.url().includes('search=') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await searchInput.fill(productName);
        await searchInput.press('Enter');
        await expectResponseOk(await searchPromise);
        await expect(page.getByText(productName).first()).toBeVisible();
    });

    test('tab Peringatan Stok Rendah membuat draf PR dari satu item', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await createPointViaApi(page, {
            minQty: '100000.0000',
            reorderQty: '10.0000',
        });

        await page.goto('/reorder-points?tab=low-stock');
        const firstCheckbox = page
            .getByRole('checkbox', { name: 'Pilih item' })
            .first();
        await expect(firstCheckbox).toBeVisible({ timeout: 15000 });
        await firstCheckbox.check();

        const generatePromise = page.waitForResponse(
            (r) =>
                r.url().includes(`${API_BASE}/generate-purchase-request`) &&
                r.request().method() === 'POST',
        );
        await page.getByRole('button', { name: 'Buat Draf PR' }).click();
        const response = await generatePromise;
        expect(response.status()).toBe(201);
        const body = (await response.json()) as { data: { pr_number: string } };
        expect(body.data.pr_number).toMatch(/^PR-/);
        await expect(page.getByText(body.data.pr_number).first()).toBeVisible();
    });

    test('banner stok rendah di StockMonitor menuju tab Peringatan Stok Rendah', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await createPointViaApi(page, {
            minQty: '100000.0000',
            reorderQty: '10.0000',
        });

        await page.goto('/stock-monitor');
        const link = page.getByRole('link', { name: 'Lihat item stok rendah' });
        await expect(link).toBeVisible({ timeout: 15000 });
        await link.click();
        await page.waitForURL('**/reorder-points?tab=low-stock');
        await expect(
            page.getByRole('tab', { name: 'Peringatan Stok Rendah' }),
        ).toHaveAttribute('data-state', 'active');
    });

    test('viewport ponsel 390x844 merender kartu tanpa overflow horizontal', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/reorder-points');
        await expect(
            page.getByRole('tab', { name: 'Titik Pemesanan Ulang' }),
        ).toBeVisible();

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);
    });
});
