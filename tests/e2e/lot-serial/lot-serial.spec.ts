import { expect, test, type Page } from '@playwright/test';
import { apiGet, sendJson, toNumber } from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * E2E lot, kedaluwarsa, nomor seri, dan pencarian barcode gudang (T2B-PR4, #1024).
 *
 * Aturan:
 * - Setiap test membuat datanya sendiri (lot/serial unik per run) lewat API.
 *   Produk ber-tracking (lot/serial) disiapkan oleh ProductSampleDataSeeder.
 * - Dialog selalu di-scope dengan `{ name: ... }` (hindari strict-mode Radix Popover).
 * - Locale `id` dipasang sebelum navigasi; label UI memakai teks Indonesia.
 * - Tidak ada console error / pageerror yang tidak diharapkan.
 */

const LOT_PRODUCT_CODE = 'PRD-LOT-0001';
const SERIAL_SEED_NUMBER = 'LP-2026-000123';

interface ProductRow {
    id: number;
    code: string;
}

interface WarehouseRow {
    id: number;
    code: string;
}

interface LotRow {
    id: number;
    ulid: string;
    lot_number: string;
    expiry_date: string | null;
    status: string;
}

function uniqueSuffix(): string {
    return `${Date.now().toString(36).toUpperCase()}${Math.random()
        .toString(36)
        .slice(2, 5)
        .toUpperCase()}`;
}

function inDays(days: number): string {
    return new Date(Date.now() + days * 24 * 60 * 60 * 1000)
        .toISOString()
        .slice(0, 10);
}

function collectConsoleErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error}`));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(`console: ${message.text()}`);
        }
    });

    return errors;
}

/**
 * Mengambil produk ber-tracking dan gudang pertama. Produk dibuat oleh seeder;
 * spec hanya membacanya dan tidak mengubah data acuan.
 */
async function resolveFixture(
    page: Page,
    productCode: string,
): Promise<{ productId: number; warehouseId: number }> {
    const products = await apiGet<{ data?: ProductRow[] }>(
        page,
        `/api/products?search=${productCode}&per_page=50`,
    );
    const product = (products.data ?? []).find(
        (row) => row.code === productCode,
    );
    expect(
        product,
        `produk ${productCode} harus tersedia dari seeder`,
    ).toBeDefined();

    const warehouses = await apiGet<{ data?: WarehouseRow[] }>(
        page,
        '/api/warehouses?per_page=50',
    );
    const warehouse = (warehouses.data ?? [])[0];
    expect(warehouse, 'minimal satu gudang harus tersedia').toBeDefined();

    return {
        productId: toNumber(product?.id),
        warehouseId: toNumber(warehouse?.id),
    };
}

async function createLot(
    page: Page,
    productId: number,
    warehouseId: number,
    lotNumber: string,
    expiryDate: string,
): Promise<LotRow> {
    const { status, json } = await sendJson(page, 'POST', '/api/product-lots', {
        product_id: productId,
        warehouse_id: warehouseId,
        lot_number: lotNumber,
        manufacture_date: inDays(-120),
        expiry_date: expiryDate,
        status: 'active',
        notes: 'Batch produksi pagi, cold chain terjaga',
    });
    expect(status, `POST product-lots gagal: ${JSON.stringify(json)}`).toBe(
        201,
    );

    return (json as { data: LotRow }).data;
}

test.describe('Lot & Kedaluwarsa (product-lots)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('membuat, mengubah, dan melacak lot lalu menemukannya via pencarian barcode', async ({
        page,
    }) => {
        const consoleErrors = collectConsoleErrors(page);

        const { productId, warehouseId } = await resolveFixture(
            page,
            LOT_PRODUCT_CODE,
        );
        const lotNumber = `LOT-${uniqueSuffix()}`;
        const lot = await createLot(
            page,
            productId,
            warehouseId,
            lotNumber,
            inDays(20),
        );

        await page.goto('/product-lots');
        await expect(
            page.getByRole('heading', { name: 'Lot & Kedaluwarsa' }),
        ).toBeVisible();
        const row = page.getByRole('row').filter({ hasText: lotNumber });
        await expect(row).toBeVisible({ timeout: 15000 });

        // Lot tanpa stok (qty_on_hand = 0) sengaja tidak masuk daftar kedaluwarsa,
        // jadi tab hanya diuji lewat pemilih jendela hari yang tampil.
        await page.getByRole('tab', { name: 'Segera Kedaluwarsa' }).click();
        await expect(
            page.getByRole('tab', { name: 'Segera Kedaluwarsa' }),
        ).toHaveAttribute('data-state', 'active');
        await expect(
            page.getByRole('button', { name: '30 hari' }),
        ).toBeVisible();

        await page.getByRole('tab', { name: 'Semua Lot' }).click();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Lot' });
        await expect(editDialog).toBeVisible();
        await editDialog.getByRole('combobox', { name: 'Status' }).click();
        await page.getByRole('option', { name: 'Karantina' }).click();
        const updated = page.waitForResponse(
            (response) =>
                response.url().includes(`/api/product-lots/${lot.ulid}`) &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Perbarui' }).click();
        expect((await updated).status()).toBeLessThan(400);
        await expect(editDialog).toBeHidden();

        const allRow = page.getByRole('row').filter({ hasText: lotNumber });
        await expect(allRow).toBeVisible({ timeout: 15000 });
        await allRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'View' }).click();
        const traceDialog = page.getByRole('dialog', { name: lotNumber });
        await expect(traceDialog).toBeVisible();
        await expect(
            traceDialog.getByText(
                'Pergerakan stok yang tercatat untuk item ini, terbaru di atas.',
            ),
        ).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(traceDialog).toBeHidden();

        await page.getByRole('button', { name: 'Pencarian Barcode' }).click();
        const barcodeDialog = page.getByRole('dialog', {
            name: 'Pencarian Barcode Gudang',
        });
        await expect(barcodeDialog).toBeVisible();
        const lookup = page.waitForResponse(
            (response) =>
                response.url().includes('/api/wms/barcode-lookup') &&
                response.request().method() === 'GET',
        );
        await barcodeDialog.getByLabel('Kode').fill(lotNumber);
        await barcodeDialog.getByRole('button', { name: 'Cari' }).click();
        expect((await lookup).status()).toBeLessThan(400);
        await expect(barcodeDialog.getByText(lotNumber).first()).toBeVisible();
        await expect(
            barcodeDialog.getByText('Lot', { exact: true }),
        ).toBeVisible();
        await page.keyboard.press('Escape');

        expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
    });

    test('tombol Pencarian Barcode dan View pada tab Segera Kedaluwarsa berfungsi', async ({
        page,
    }) => {
        const consoleErrors = collectConsoleErrors(page);

        const expiring = await apiGet<{ data?: LotRow[] }>(
            page,
            '/api/product-lots/expiring?days=30',
        );
        const expiringLot = (expiring.data ?? [])[0];
        expect(
            expiringLot,
            'minimal satu lot kedaluwarsa dalam 30 hari harus tersedia dari seeder',
        ).toBeDefined();

        await page.goto('/product-lots?tab=expiring');
        await expect(
            page.getByRole('tab', { name: 'Segera Kedaluwarsa' }),
        ).toHaveAttribute('data-state', 'active');

        await page.getByRole('button', { name: 'Pencarian Barcode' }).click();
        const barcodeDialog = page.getByRole('dialog', {
            name: 'Pencarian Barcode Gudang',
        });
        await expect(barcodeDialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(barcodeDialog).toBeHidden();

        const expiringRow = page
            .getByRole('row')
            .filter({ hasText: expiringLot.lot_number });
        await expect(expiringRow).toBeVisible({ timeout: 15000 });
        await expiringRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'View' }).click();
        const traceDialog = page.getByRole('dialog', {
            name: expiringLot.lot_number,
        });
        await expect(traceDialog).toBeVisible();
        await expect(
            traceDialog.getByText(
                'Pergerakan stok yang tercatat untuk item ini, terbaru di atas.',
            ),
        ).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(traceDialog).toBeHidden();

        expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
    });
});

test.describe('Nomor Seri (product-serials)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('mengubah catatan serial dan membuka dialog Lacak Serial', async ({
        page,
    }) => {
        const consoleErrors = collectConsoleErrors(page);

        // Tidak ada endpoint POST serial; unit seed dipakai karena dibuat lewat penerimaan.
        const serialNumber = SERIAL_SEED_NUMBER;
        const serials = await apiGet<{
            data?: Array<{ serial_number: string }>;
        }>(page, `/api/product-serials?search=${serialNumber}&per_page=10`);
        expect(
            (serials.data ?? []).some(
                (row) => row.serial_number === serialNumber,
            ),
            `serial ${serialNumber} harus tersedia dari seeder`,
        ).toBe(true);

        await page.goto('/product-serials');
        await expect(
            page.getByRole('heading', { name: 'Nomor Seri' }),
        ).toBeVisible();
        const row = page.getByRole('row').filter({ hasText: serialNumber });
        await expect(row).toBeVisible({ timeout: 15000 });

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Nomor Seri',
        });
        await expect(editDialog).toBeVisible();
        await editDialog
            .getByRole('textbox', { name: 'Catatan' })
            .fill('Unit diperiksa ulang di gudang, segel utuh');
        const updated = page.waitForResponse(
            (response) =>
                response.url().includes('/api/product-serials/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Perbarui' }).click();
        expect((await updated).status()).toBeLessThan(400);
        await expect(editDialog).toBeHidden();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'View' }).click();
        const traceDialog = page.getByRole('dialog', { name: serialNumber });
        await expect(traceDialog).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(traceDialog).toBeHidden();

        expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
    });
});
