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

    test('/departments: nama departemen berkapitalisasi realistis', async ({
        page,
    }) => {
        await openCards(page, '/departments', '/api/departments');

        const titles = await page
            .getByTestId('mobile-card-title')
            .allInnerTexts();
        expect(titles.length).toBeGreaterThan(0);

        for (const title of titles) {
            const name = title.trim();
            expect(name).toMatch(/^\p{Lu}/u);
            expect(name).not.toBe(name.toLowerCase());
        }
    });

    test('/customers: badge "Tidak Aktif" kontras AA dan terlihat', async ({
        page,
    }) => {
        await openCards(page, '/customers', '/api/customers');

        const search = page.getByTestId('search-input');
        await search.fill('Karya');
        await search.press('Enter');

        const card = page.getByTestId('mobile-card').first();
        await expect(card).toBeVisible();
        const badge = card
            .locator('[data-slot="badge"]')
            .filter({ hasText: 'Tidak Aktif' })
            .first();
        await expect(badge).toBeVisible();

        const colors = await badge.evaluate((element) => {
            const canvas = document.createElement('canvas');
            canvas.width = 1;
            canvas.height = 1;
            const context = canvas.getContext('2d');
            if (!context) throw new Error('canvas context unavailable');

            const toRgb = (
                color: string,
                backdrop: [number, number, number],
            ): [number, number, number] => {
                context.clearRect(0, 0, 1, 1);
                context.fillStyle = `rgb(${backdrop.join(',')})`;
                context.fillRect(0, 0, 1, 1);
                context.fillStyle = color;
                context.fillRect(0, 0, 1, 1);
                const [r, g, b] = context.getImageData(0, 0, 1, 1).data;
                return [r, g, b];
            };
            const luminance = ([r, g, b]: [number, number, number]) => {
                const channels = [r, g, b].map((value) => {
                    const channel = value / 255;
                    return channel <= 0.03928
                        ? channel / 12.92
                        : ((channel + 0.055) / 1.055) ** 2.4;
                });
                return (
                    0.2126 * channels[0]! +
                    0.7152 * channels[1]! +
                    0.0722 * channels[2]!
                );
            };
            const contrast = (
                first: [number, number, number],
                second: [number, number, number],
            ) => {
                const a = luminance(first);
                const b = luminance(second);
                return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
            };

            const style = getComputedStyle(element);
            const cardElement =
                element.closest('[data-testid="mobile-card"]') ?? element;
            const cardBackground = toRgb(
                getComputedStyle(cardElement).backgroundColor,
                [255, 255, 255],
            );
            const badgeBackground = toRgb(
                style.backgroundColor,
                cardBackground,
            );
            const textColor = toRgb(style.color, badgeBackground);

            return {
                text: element.textContent?.trim() ?? '',
                textContrast: contrast(textColor, badgeBackground),
                surfaceContrast: contrast(badgeBackground, cardBackground),
            };
        });

        expect(colors.text).toContain('Tidak Aktif');
        expect(colors.textContrast).toBeGreaterThanOrEqual(4.5);
        expect(colors.surfaceContrast).toBeGreaterThan(1.1);
    });
});
