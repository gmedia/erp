import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

interface FinancePage {
    route: string;
    apiPath: string;
}

const FINANCE_PAGES: FinancePage[] = [
    { route: '/supplier-bills', apiPath: '/api/supplier-bills' },
    { route: '/ap-payments', apiPath: '/api/ap-payments' },
    { route: '/ar-receipts', apiPath: '/api/ar-receipts' },
    { route: '/credit-notes', apiPath: '/api/credit-notes' },
    { route: '/account-mappings', apiPath: '/api/account-mappings' },
    { route: '/coa-versions', apiPath: '/api/coa-versions' },
    { route: '/fiscal-years', apiPath: '/api/fiscal-years' },
    { route: '/budgets', apiPath: '/api/budgets' },
    { route: '/bank-reconciliations', apiPath: '/api/bank-reconciliations' },
    { route: '/recurring-journals', apiPath: '/api/recurring-journals' },
    { route: '/period-closings', apiPath: '/api/period-closings' },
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

    const buttons = toolbar.locator('button');
    const buttonCount = await buttons.count();
    for (let index = 0; index < buttonCount; index += 1) {
        const box = await buttons.nth(index).boundingBox();
        if (!box) continue;
        expect(
            box.x,
            'tombol toolbar tidak keluar kiri',
        ).toBeGreaterThanOrEqual(-0.5);
        expect(
            box.x + box.width,
            'tombol toolbar harus di dalam viewport',
        ).toBeLessThanOrEqual(viewportWidth + 0.5);
    }
}

test.describe('Issue #703: daftar kartu keuangan di ponsel 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const { route, apiPath } of FINANCE_PAGES) {
        test(`${route}: kartu tampil, tanpa tabel, dan ketuk membuka detail`, async ({
            page,
        }) => {
            await openCards(page, route, apiPath);

            await expect(page.getByTestId('mobile-card').first()).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expect(page.getByTestId('select-row')).toHaveCount(0);
            await expect(page.getByTestId('select-all')).toHaveCount(0);

            const title = await page
                .getByTestId('mobile-card-title')
                .first()
                .innerText();
            expect(title.trim().length).toBeGreaterThan(0);

            await expectNoHorizontalScroll(page);
            await expectToolbarWithinViewport(page);

            await page.getByTestId('mobile-card').first().click();
            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible({ timeout: 20000 });
            await page.keyboard.press('Escape');
            await expect(dialog).not.toBeVisible();
        });
    }
});
