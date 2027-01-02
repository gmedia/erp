import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('Stock Monitor Dashboard', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can view stock monitor summary and filter data', async ({ page }) => {
        const initialResponsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/stock-monitor') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.goto('/stock-monitor');
        await page.waitForURL('**/stock-monitor', { timeout: 15000 });
        await expectResponseOk(await initialResponsePromise);

        await expect(page.getByText('Total SKU-Warehouse')).toBeVisible();
        await expect(page.locator('table')).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();

        const exportResponsePromise = page.waitForResponse((r) =>
            r.url().includes('/api/stock-monitor/export'),
        );
        await page.getByRole('button', { name: /export/i }).click();
        await expectResponseOk(await exportResponsePromise);

        const searchInput = page.getByRole('textbox').first();
        await searchInput.fill('P-');
        const searchResponsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/stock-monitor') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await searchInput.press('Enter');
        await expectResponseOk(await searchResponsePromise);

        await expect(page.locator('tbody tr')).toHaveCount(1, {
            timeout: 15000,
        });

        await page.getByRole('button', { name: /filters/i }).click();
        await page
            .getByRole('dialog')
            .getByPlaceholder('Example: 10')
            .fill('1000');
        const filterResponsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/stock-monitor') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.getByRole('button', { name: 'Apply Filters' }).click();
        await expectResponseOk(await filterResponsePromise);

        await expect(page.getByText('Low Stock Items')).toBeVisible();
    });

    test('menampilkan kartu nilai stok dalam perjalanan dari ringkasan', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-monitor') &&
                !r.url().includes('export') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.goto('/stock-monitor');
        const response = await responsePromise;
        await expectResponseOk(response);

        const body = await response.json();
        expect(body.summary.in_transit).toEqual(
            expect.objectContaining({
                total_items: expect.any(Number),
                total_quantity: expect.any(String),
                total_value: expect.any(String),
            }),
        );

        await expect(page.getByText('In-Transit Stock Value')).toBeVisible();
    });

    test('header kolom angka sejajar kanan dengan nilainya di viewport 1440', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-monitor') &&
                !r.url().includes('export') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.goto('/stock-monitor');
        await expectResponseOk(await responsePromise);
        await expect(page.locator('tbody tr').first()).toBeVisible();

        const aligned = await page.evaluate(() => {
            const headers = Array.from(document.querySelectorAll('thead th'));
            const firstRow = document.querySelector('tbody tr');
            const cells = Array.from(firstRow?.querySelectorAll('td') ?? []);
            const pairs = ['Qty On Hand', 'Avg Cost', 'Stock Value'].map(
                (label) => {
                    const index = headers.findIndex((th) =>
                        th.textContent?.includes(label),
                    );
                    const th = headers[index];
                    const td = cells[index];
                    if (!th || !td) return null;
                    const valueRight = td.getBoundingClientRect().right;
                    const headerRight = th.getBoundingClientRect().right;
                    return Math.abs(valueRight - headerRight);
                },
            );
            return pairs;
        });
        for (const gap of aligned) {
            expect(gap).not.toBeNull();
            expect(gap!).toBeLessThanOrEqual(12);
        }
    });

    test('kolom Last Movement terlihat utuh di viewport 1440 tanpa keluar kontainer', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-monitor') &&
                !r.url().includes('export') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.goto('/stock-monitor');
        await expectResponseOk(await responsePromise);
        await expect(page.locator('tbody tr').first()).toBeVisible();

        const edges = await page.evaluate(() => {
            const container = document.querySelector(
                '[data-slot="table-container"]',
            );
            const ths = Array.from(document.querySelectorAll('thead th'));
            const lastTh = ths.find((th) =>
                th.textContent?.includes('Last Movement'),
            );
            const index = ths.indexOf(lastTh as HTMLTableCellElement);
            const cell = document
                .querySelector('tbody tr')
                ?.querySelectorAll('td')[index];
            return {
                containerRight:
                    container?.getBoundingClientRect().right ?? null,
                cellRight: cell?.getBoundingClientRect().right ?? null,
            };
        });
        expect(edges.containerRight).not.toBeNull();
        expect(edges.cellRight).not.toBeNull();
        expect(edges.cellRight!).toBeLessThanOrEqual(edges.containerRight! + 1);

        await expect(
            page.locator('[data-slot="table-container"]').first(),
        ).not.toHaveAttribute('data-overflow-right', 'true');

        const categoryWidth = await page.evaluate(() => {
            const ths = Array.from(document.querySelectorAll('thead th'));
            const index = ths.findIndex((th) =>
                th.textContent?.includes('Category'),
            );
            return ths[index]?.getBoundingClientRect().width ?? 0;
        });
        expect(categoryWidth).toBeGreaterThanOrEqual(160);
    });

    test('kolom Warehouse dibatasi di viewport 1440 saat nama gudang dan cabang panjang', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.route(/\/api\/stock-monitor(\?.*)?$/, (route) =>
            route.fulfill({
                json: {
                    data: [
                        {
                            id: 1,
                            product: {
                                id: 1,
                                code: 'SKU-REG-0001',
                                name: 'Semen Portland Tipe I Kemasan 50 Kg',
                                category: {
                                    id: 1,
                                    name: 'Bahan Bangunan dan Material Konstruksi',
                                },
                            },
                            warehouse: {
                                id: 1,
                                code: 'WH-REG-0001',
                                name: 'Gudang Bahan Regional Barat',
                                branch: {
                                    id: 1,
                                    name: 'Cabang Mutasi Distribusi Wilayah Timur',
                                },
                            },
                            quantity_on_hand: '120.00',
                            average_cost: '65000.00',
                            stock_value: '7800000.00',
                            moved_at: '2026-01-02T10:00:00+00:00',
                        },
                    ],
                    meta: {
                        current_page: 1,
                        per_page: 10,
                        total: 1,
                        last_page: 1,
                        from: 1,
                        to: 1,
                    },
                    summary: {
                        total_items: 1,
                        total_quantity: '120.00',
                        total_stock_value: '7800000.00',
                        low_stock_items: 0,
                        by_warehouse: [],
                        by_category: [],
                        by_branch: [],
                        in_transit: {
                            total_items: 0,
                            total_quantity: '0.00',
                            total_value: '0.00',
                        },
                    },
                },
            }),
        );
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/stock-monitor') &&
                !r.url().includes('export') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.goto('/stock-monitor');
        await expectResponseOk(await responsePromise);
        await expect(page.locator('tbody tr').first()).toBeVisible();
        await expect(page.locator('tbody tr').first()).toContainText(
            'Gudang Bahan Regional Barat',
        );

        const metrics = await page.evaluate(() => {
            const container = document.querySelector(
                '[data-slot="table-container"]',
            );
            const ths = Array.from(document.querySelectorAll('thead th'));
            const warehouseIndex = ths.findIndex((th) =>
                th.textContent?.includes('Warehouse'),
            );
            const categoryIndex = ths.findIndex((th) =>
                th.textContent?.includes('Category'),
            );
            const lastThIndex = ths.findIndex((th) =>
                th.textContent?.includes('Last Movement'),
            );
            const cells = Array.from(
                document
                    .querySelectorAll('tbody tr')[0]
                    ?.querySelectorAll('td') ?? [],
            );
            const warehouseCell = cells[warehouseIndex];
            const lastCell = cells[lastThIndex];
            return {
                containerRight:
                    container?.getBoundingClientRect().right ?? null,
                warehouseCellRight:
                    warehouseCell?.getBoundingClientRect().right ?? null,
                lastCellRight: lastCell?.getBoundingClientRect().right ?? null,
                categoryWidth:
                    ths[categoryIndex]?.getBoundingClientRect().width ?? 0,
            };
        });
        expect(metrics.containerRight).not.toBeNull();
        expect(metrics.warehouseCellRight).not.toBeNull();
        expect(metrics.lastCellRight).not.toBeNull();
        expect(metrics.warehouseCellRight!).toBeLessThanOrEqual(
            metrics.containerRight! + 1,
        );
        expect(metrics.lastCellRight!).toBeLessThanOrEqual(
            metrics.containerRight! + 1,
        );

        await expect(
            page.locator('[data-slot="table-container"]').first(),
        ).not.toHaveAttribute('data-overflow-right', 'true');

        expect(metrics.categoryWidth).toBeGreaterThanOrEqual(160);
    });

    test('tabel laporan general-ledger: petunjuk geser tampil di 390 saat melebihi viewport', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger') &&
                !r.url().includes('export') &&
                r.request().headers()['accept']?.includes('application/json'),
        );
        await page.goto('/reports/general-ledger');
        await expectResponseOk(await responsePromise);
        await expect(page.locator('tbody tr').first()).toBeVisible();

        const container = page.locator('[data-slot="table-container"]').first();
        await expect(container).toHaveAttribute('data-overflow-right', 'true');
    });
});
