import { expect, test, type Locator, type Page } from '@playwright/test';
import { login } from '../helpers';

const MIN_TOUCH_TARGET = 44;

async function expectMinTouchTarget(locator: Locator, label: string) {
    await expect(locator, `${label} harus terlihat`).toBeVisible();
    const box = await locator.boundingBox();
    expect(box, `${label} harus punya kotak`).not.toBeNull();
    if (!box) return;
    expect(
        box.width,
        `${label} lebar >= ${MIN_TOUCH_TARGET}px`,
    ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
    expect(
        box.height,
        `${label} tinggi >= ${MIN_TOUCH_TARGET}px`,
    ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
}

async function openTable(page: Page, route: string, apiPath: string) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === apiPath,
        { timeout: 20000 },
    );
    await page.goto(route);
    await responsePromise;
    await expect(page.locator('tbody tr').first()).toBeVisible({
        timeout: 20000,
    });
}

async function expectMobileTableUsable(page: Page) {
    // Butir 1: target sentuh >= 44 px untuk tombol toolbar, aksi baris,
    // paginasi, dan pilihan "Baris per halaman".
    for (const testId of [
        'filter-button',
        'add-button',
        'export-button',
        'columns-button',
    ]) {
        await expectMinTouchTarget(
            page.getByTestId(testId),
            `tombol toolbar ${testId}`,
        );
    }

    const rowAction = page
        .locator('tbody tr')
        .first()
        .locator('td[data-sticky-column="actions"] button')
        .first();
    await expectMinTouchTarget(rowAction, 'tombol aksi baris');

    const pagination = page.locator('nav[aria-label="pagination"]');
    const pageLinks = pagination.locator('[data-slot="pagination-link"]');
    const pageLinkCount = await pageLinks.count();
    expect(pageLinkCount).toBeGreaterThan(0);
    for (let index = 0; index < pageLinkCount; index += 1) {
        await expectMinTouchTarget(
            pageLinks.nth(index),
            `tombol paginasi #${index + 1}`,
        );
    }

    await expectMinTouchTarget(
        page.getByTestId('page-size-select'),
        'pilihan Baris per halaman',
    );

    // Butir 2: tombol Tambah berlabel teks di ponsel (locale id).
    const addButton = page.getByTestId('add-button');
    await expect(addButton).toContainText('Tambah');

    // Butir 3: checkbox pilih-banyak disembunyikan di ponsel.
    await expect(page.getByTestId('select-row').first()).toBeHidden();
    await expect(page.getByTestId('select-all').first()).toBeHidden();
}

test.describe('Issue #687: tabel mobile 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('/employees memakai target sentuh 44 px, label Tambah, tanpa checkbox', async ({
        page,
    }) => {
        await openTable(page, '/employees', '/api/employees');
        await expectMobileTableUsable(page);
    });

    test('/purchase-orders memakai target sentuh 44 px, label Tambah, tanpa checkbox', async ({
        page,
    }) => {
        await openTable(page, '/purchase-orders', '/api/purchase-orders');
        await expectMobileTableUsable(page);
    });
});
