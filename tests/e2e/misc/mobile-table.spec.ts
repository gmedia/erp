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

async function expectMobileCardsUsable(page: Page) {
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

    await expectMinTouchTarget(
        page.getByTestId('mobile-card-actions').first().locator('button'),
        'tombol aksi kartu',
    );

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

    await expect(page.getByTestId('add-button')).toContainText('Tambah');
    await expect(page.getByTestId('select-row')).toHaveCount(0);
    await expect(page.getByTestId('select-all')).toHaveCount(0);
    await expect(page.locator('table')).toHaveCount(0);
}

// Butir 5: target baris data pertama <= 30% tinggi layar (390x844).
const COMPACT_ROW_LIMIT = Math.round(844 * 0.3);

async function scrollTableToEnd(page: Page) {
    const scroller = page
        .locator('[data-slot="table-container"] > div')
        .first();
    await scroller.evaluate((el: HTMLElement) => {
        el.scrollLeft = el.scrollWidth;
    });
    await expect
        .poll(async () => scroller.evaluate((el) => el.scrollLeft))
        .toBeGreaterThan(0);
    await expect(
        page.locator('[data-slot="table-container"]').first(),
    ).toHaveAttribute('data-scrolled-left', 'true');
}

async function expectFirstRowCompact(page: Page) {
    const firstRow = page.locator('tbody tr').first();
    await expect(firstRow).toBeVisible();
    const box = await firstRow.boundingBox();
    expect(box, 'baris data pertama harus punya kotak').not.toBeNull();
    if (!box) return;
    expect(
        box.y,
        `baris data pertama <= ${COMPACT_ROW_LIMIT}px`,
    ).toBeLessThanOrEqual(COMPACT_ROW_LIMIT);
}

async function expectIdentitySticky(page: Page) {
    const identityCell = page
        .locator('tbody tr')
        .first()
        .locator('td[data-sticky-column="identity"]')
        .first();
    await expect(identityCell).toBeVisible();

    const metrics = await identityCell.evaluate((cell) => {
        const scroller = cell
            .closest('[data-slot="table-container"]')
            ?.querySelector(':scope > div');
        const cellRect = cell.getBoundingClientRect();
        // Lebar yang dibatasi 40vw adalah pembungkus konten; sel sticky juga
        // memuat padding kolom, jadi ukur pembungkusnya bila ada.
        const contentRect = (
            cell.querySelector(':scope > div') ?? cell
        ).getBoundingClientRect();
        const scrollerRect = (scroller ?? cell).getBoundingClientRect();
        const style = getComputedStyle(cell);

        return {
            position: style.position,
            left: cellRect.left,
            right: cellRect.right,
            width: contentRect.width,
            scrollerLeft: scrollerRect.left,
            scrollerRight: scrollerRect.right,
            viewport: document.documentElement.clientWidth,
            title: cell.querySelector('[title]')?.getAttribute('title') ?? '',
        };
    });

    expect(metrics.position).toBe('sticky');
    expect(metrics.left).toBeGreaterThanOrEqual(metrics.scrollerLeft - 1);
    expect(metrics.right).toBeLessThanOrEqual(metrics.scrollerRight + 1);
    expect(metrics.width).toBeLessThanOrEqual(metrics.viewport * 0.4 + 2);
    expect(metrics.title.length).toBeGreaterThan(0);
}

async function expectIdentityShadow(page: Page, visible: boolean) {
    const identityCell = page
        .locator('tbody tr')
        .first()
        .locator('td[data-sticky-column="identity"]')
        .first();
    const style = await identityCell.evaluate((cell) => {
        const after = getComputedStyle(cell, '::after');
        return { image: after.backgroundImage, shadow: after.boxShadow };
    });
    const hasShadow =
        style.image !== 'none' ||
        (style.shadow !== 'none' && style.shadow.length > 0);

    if (visible) {
        expect(hasShadow).toBe(true);
    } else {
        expect(hasShadow).toBe(false);
    }
}

test.describe('Issue #687: tabel mobile 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('/employees (kartu) memakai target sentuh 44 px, label Tambah, tanpa checkbox', async ({
        page,
    }) => {
        await openCards(page, '/employees', '/api/employees');
        await expectMobileCardsUsable(page);
    });

    test('/purchase-orders (kartu) memakai target sentuh 44 px, label Tambah, tanpa checkbox', async ({
        page,
    }) => {
        await openCards(page, '/purchase-orders', '/api/purchase-orders');
        await expectMobileCardsUsable(page);
    });

    // /customers dan /suppliers kini tampil sebagai kartu di ponsel (issue
    // #701). Perilaku tabel ponsel diuji pada laporan yang tetap berupa tabel.
    test(
        '/reports/trial-balance-detailed: identitas tetap terlihat ' +
            'setelah geser maksimal dan baris pertama ringkas',
        async ({ page }) => {
            await openTable(
                page,
                '/reports/trial-balance-detailed',
                '/api/reports/trial-balance-detailed',
            );
            await expectFirstRowCompact(page);
            await expectIdentityShadow(page, false);

            await scrollTableToEnd(page);
            await expectIdentitySticky(page);
            await expectIdentityShadow(page, true);
        },
    );

    test('/reports/budget-variance: identitas tetap terlihat setelah geser maksimal dan baris pertama ringkas', async ({
        page,
    }) => {
        await openTable(
            page,
            '/reports/budget-variance',
            '/api/reports/budget-variance',
        );
        await expectFirstRowCompact(page);

        await scrollTableToEnd(page);
        await expectIdentitySticky(page);
    });

    test('/reports/general-ledger: identitas tetap terlihat setelah geser maksimal dan baris pertama ringkas', async ({
        page,
    }) => {
        await openTable(
            page,
            '/reports/general-ledger',
            '/api/reports/general-ledger',
        );
        await expectFirstRowCompact(page);

        await scrollTableToEnd(page);
        await expectIdentitySticky(page);
    });
});
