import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

const MIN_TOUCH_TARGET = 44;

interface InventoryCardPage {
    route: string;
    apiPath: string;
}

const INVENTORY_PAGES: InventoryCardPage[] = [
    { route: '/purchase-requests', apiPath: '/api/purchase-requests' },
    { route: '/goods-receipts', apiPath: '/api/goods-receipts' },
    { route: '/supplier-returns', apiPath: '/api/supplier-returns' },
    { route: '/stock-transfers', apiPath: '/api/stock-transfers' },
    { route: '/stock-adjustments', apiPath: '/api/stock-adjustments' },
    { route: '/inventory-stocktakes', apiPath: '/api/inventory-stocktakes' },
    { route: '/asset-movements', apiPath: '/api/asset-movements' },
    { route: '/asset-maintenances', apiPath: '/api/asset-maintenances' },
    { route: '/asset-stocktakes', apiPath: '/api/asset-stocktakes' },
];

async function openCards(page: Page, route: string, apiPath: string) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === apiPath,
        { timeout: 20000 },
    );
    await page.goto(route);
    await responsePromise;
    await expect(page.getByTestId('mobile-card').first()).toBeVisible({
        timeout: 20000,
    });
}

async function expectNoHorizontalScroll(page: Page) {
    const viewport = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const documentOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth,
    );
    expect(documentOverflow).toBeLessThanOrEqual(viewport + 1);

    const listOverflow = await page
        .getByTestId('mobile-card-list')
        .evaluate((element) => element.scrollWidth - element.clientWidth);
    expect(listOverflow).toBeLessThanOrEqual(1);
}

async function expectCardActionTouchTarget(page: Page) {
    const action = page
        .getByTestId('mobile-card-actions')
        .first()
        .locator('button');
    await expect(action).toBeVisible();
    const box = await action.boundingBox();
    expect(box).not.toBeNull();
    if (!box) return;
    expect(box.width).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
    expect(box.height).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
}

async function closeDialog(page: Page) {
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
}

async function expectToolbarWithinViewport(page: Page) {
    const viewportWidth = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const toolbar = page.getByTestId('data-table-toolbar');
    await expect(toolbar).toBeVisible();

    const toolbarOverflow = await toolbar.evaluate(
        (element) => element.scrollWidth - element.clientWidth,
    );
    expect(
        toolbarOverflow,
        'toolbar tidak boleh punya geser horizontal',
    ).toBeLessThanOrEqual(1);

    for (const testId of [
        'filter-button',
        'add-button',
        'export-button',
        'columns-button',
    ]) {
        const button = page.getByTestId(testId);
        await expect(button, `tombol ${testId} harus terlihat`).toBeVisible();
        const box = await button.boundingBox();
        expect(box, `tombol ${testId} harus punya kotak`).not.toBeNull();
        if (!box) continue;
        expect(
            box.x,
            `tombol ${testId} tidak keluar kiri`,
        ).toBeGreaterThanOrEqual(0);
        expect(
            box.x + box.width,
            `tombol ${testId} harus di dalam viewport`,
        ).toBeLessThanOrEqual(viewportWidth + 0.5);
    }

    const addButton = page.getByTestId('add-button');
    await expect(addButton).toContainText('Tambah');
    const addMetrics = await addButton.evaluate((element) => ({
        scrollWidth: element.scrollWidth,
        clientWidth: element.clientWidth,
    }));
    expect(
        addMetrics.scrollWidth,
        'label Tambah tidak boleh terpotong',
    ).toBeLessThanOrEqual(addMetrics.clientWidth);
}

test.describe('Issue #702: daftar kartu pembelian/persediaan/aset 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const { route, apiPath } of INVENTORY_PAGES) {
        test(`${route}: kartu tampil tanpa tabel, tanpa geser, judul terisi, ketuk membuka detail, toolbar muat`, async ({
            page,
        }) => {
            await openCards(page, route, apiPath);

            await expect(page.getByTestId('mobile-card').first()).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expect(page.getByTestId('select-row')).toHaveCount(0);
            await expect(page.getByTestId('select-all')).toHaveCount(0);
            await expectNoHorizontalScroll(page);
            await expectCardActionTouchTarget(page);
            await expectToolbarWithinViewport(page);

            const sortSelect = page.getByTestId('mobile-sort-select');
            await expect(sortSelect).toBeVisible();
            const sortText = (await sortSelect.innerText()).trim();
            expect(
                sortText.length,
                'teks pemilih urutan tidak boleh kosong',
            ).toBeGreaterThan(0);

            const title = page.getByTestId('mobile-card-title').first();
            await expect(title).toBeVisible();
            const titleText = (await title.innerText()).trim();
            expect(
                titleText.length,
                'judul kartu tidak boleh kosong',
            ).toBeGreaterThan(0);

            await page.getByTestId('mobile-card').first().click();
            await closeDialog(page);
        });
    }
});
