import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

interface MasterPage {
    route: string;
    apiPath: string;
}

// 13 halaman data master dalam lingkup issue #701. Semua memakai aksi Lihat
// (ViewModal), jadi ketuk kartu harus membuka dialog detail.
const MASTER_PAGES: MasterPage[] = [
    { route: '/departments', apiPath: '/api/departments' },
    { route: '/positions', apiPath: '/api/positions' },
    { route: '/branches', apiPath: '/api/branches' },
    { route: '/customer-categories', apiPath: '/api/customer-categories' },
    { route: '/supplier-categories', apiPath: '/api/supplier-categories' },
    { route: '/customers', apiPath: '/api/customers' },
    { route: '/suppliers', apiPath: '/api/suppliers' },
    { route: '/warehouses', apiPath: '/api/warehouses' },
    { route: '/units', apiPath: '/api/units' },
    { route: '/product-categories', apiPath: '/api/product-categories' },
    { route: '/asset-categories', apiPath: '/api/asset-categories' },
    { route: '/asset-locations', apiPath: '/api/asset-locations' },
    { route: '/asset-models', apiPath: '/api/asset-models' },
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

test.describe('Issue #701: kartu data master di ponsel 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const { route, apiPath } of MASTER_PAGES) {
        test(`${route}: kartu tampil, judul terisi, toolbar muat, ketuk membuka detail`, async ({
            page,
        }) => {
            await openCards(page, route, apiPath);

            // Kartu menggantikan tabel di ponsel.
            await expect(page.locator('table')).toHaveCount(0);
            const card = page.getByTestId('mobile-card').first();
            await expect(card).toBeVisible();
            await expect(
                page.getByTestId('mobile-card-title').first(),
            ).not.toHaveText(/^\s*$/);

            // Tidak ada geser horizontal pada dokumen maupun daftar kartu.
            const viewportWidth = await page.evaluate(
                () => document.documentElement.clientWidth,
            );
            const documentWidth = await page.evaluate(
                () => document.documentElement.scrollWidth,
            );
            expect(documentWidth).toBeLessThanOrEqual(viewportWidth + 1);
            const listOverflow = await page
                .getByTestId('mobile-card-list')
                .evaluate(
                    (element) => element.scrollWidth - element.clientWidth,
                );
            expect(listOverflow).toBeLessThanOrEqual(1);

            // Toolbar muat di layar.
            const toolbar = page.getByTestId('data-table-toolbar');
            await expect(toolbar).toBeVisible();
            const toolbarOverflow = await toolbar.evaluate(
                (element) => element.scrollWidth - element.clientWidth,
            );
            expect(toolbarOverflow).toBeLessThanOrEqual(1);

            // Ketuk kartu membuka dialog detail (semua halaman punya Lihat).
            await card.click();
            await expect(page.getByRole('dialog')).toBeVisible({
                timeout: 20000,
            });
            await page.keyboard.press('Escape');
            await expect(page.getByRole('dialog')).not.toBeVisible();
        });
    }
});
