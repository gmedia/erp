import { test, expect } from '@playwright/test';
import { login, expectResponseOk } from '../helpers';

test.describe('Comparative Report', () => {
    test.setTimeout(90000);

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can view comparative report', async ({ page }) => {
        await page.goto('/reports/comparative');

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible({ timeout: 30000 });

        await expect(page.getByText('Assets').first()).toBeVisible();
        await expect(page.getByText('Revenue').first()).toBeVisible();
    });

    test('can change fiscal year selector', async ({ page }) => {
        await page.goto('/reports/comparative');

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible({ timeout: 30000 });

        const fiscalYearSelector = page.getByRole('combobox').nth(0);
        await expect(fiscalYearSelector).toBeVisible();
        await fiscalYearSelector.click();

        const options = page.locator('[role="option"]:visible');
        await expect(options.first()).toBeVisible({ timeout: 5000 });
        const optionCount = await options.count();
        const yearOption = options.nth(optionCount - 1);

        const refreshPromise = page.waitForResponse(
            (r) => {
                return r.url().includes('/api/reports/comparative') &&
                    !r.url().includes('/export') &&
                    r.request().method() === 'GET';
            },
            { timeout: 30000 },
        );

        await yearOption.click({ force: true });
        await expectResponseOk(await refreshPromise);

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible();
    });

    test('can change comparison year selector', async ({ page }) => {
        await page.goto('/reports/comparative');

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible({ timeout: 30000 });

        const comparisonSelector = page.getByRole('combobox').nth(1);
        await expect(comparisonSelector).toBeVisible();
        await comparisonSelector.click();

        const options = page.locator('[role="option"]:visible');
        await expect(options.first()).toBeVisible({ timeout: 5000 });

        const refreshPromise = page.waitForResponse(
            (r) => {
                return r.url().includes('/api/reports/comparative') &&
                    !r.url().includes('/export') &&
                    r.request().method() === 'GET';
            },
            { timeout: 30000 },
        );
        await options.first().click({ force: true });
        await expectResponseOk(await refreshPromise);

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible();
    });

    test('can change branch selector', async ({ page }) => {
        await page.goto('/reports/comparative');

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible({ timeout: 30000 });

        const branchSelector = page.getByRole('combobox').nth(2);
        await expect(branchSelector).toBeVisible();
        const branchesResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/branches') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await branchSelector.click();
        await expectResponseOk(await branchesResponse);

        const options = page.locator('ul.p-1 li button:visible');
        await expect(options.first()).toBeVisible({ timeout: 5000 });

        const refreshPromise = page.waitForResponse(
            (r) => {
                return r.url().includes('/api/reports/comparative') &&
                    !r.url().includes('/export') &&
                    r.request().method() === 'GET';
            },
            { timeout: 30000 },
        );
        await options.first().click({ force: true });
        await expectResponseOk(await refreshPromise);

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible();
    });

    test('section header values fit their columns and percentage uses id format', async ({
        page,
    }) => {
        await page.goto('/reports/comparative');

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible({ timeout: 30000 });

        const liabilitiesCard = page.locator('[data-slot="card"]').filter({
            has: page.locator('[data-slot="card-title"]', {
                hasText: /^Liabilities$/,
            }),
        });
        const header = liabilitiesCard.locator('[data-slot="card-header"]');
        const valueSpans = header.locator('span');

        await expect(valueSpans).toHaveCount(4);

        const overflow = await valueSpans.evaluateAll((elements) =>
            elements.map((element) => ({
                text: (element.textContent ?? '').trim(),
                scrollWidth: element.scrollWidth,
                clientWidth: element.clientWidth,
            })),
        );

        for (const item of overflow) {
            expect(
                item.scrollWidth,
                `"${item.text}" overflows its column`,
            ).toBeLessThanOrEqual(item.clientWidth + 1);
        }

        const percentage = overflow.at(-1)?.text ?? '';
        expect(percentage).toMatch(/%$/);
        expect(percentage).toContain(',');
    });

    test('can export comparative report', async ({ page }) => {
        await page.goto('/reports/comparative');

        await expect(
            page.getByRole('heading', { name: 'Comparative Report' }),
        ).toBeVisible({ timeout: 30000 });

        const downloadPromise = page.waitForEvent('download', { timeout: 30000 });
        await page.getByRole('button', { name: 'Export', exact: true }).click();
        const download = await downloadPromise;

        const filename = download.suggestedFilename();
        expect(filename).toMatch(/^comparative_report_.*\.xlsx$/);
    });
});
