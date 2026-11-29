import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('Trial Balance Detailed Report', () => {
    test.setTimeout(90000);

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('shows data with the preferred fiscal year by default', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/trial-balance-detailed') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/reports/trial-balance-detailed');

        const response = await responsePromise;
        await expectResponseOk(response);

        const body = await response.json();
        expect(Array.isArray(body.data) ? body.data.length : 0).toBeGreaterThan(
            0,
        );

        await expect(page.getByTestId('report-filter-prompt')).toHaveCount(0);
        await expect(page.locator('table tbody tr').first()).toBeVisible({
            timeout: 15000,
        });
    });

    test('shows at most one page of rows and keeps the pager in sync', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });

        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/trial-balance-detailed') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/reports/trial-balance-detailed');

        const response = await responsePromise;
        await expectResponseOk(response);
        const body = await response.json();
        expect(body.meta).toBeTruthy();

        const pager = page
            .getByText(/Menampilkan \d+ sampai \d+ dari \d+ data/)
            .first();
        await expect(pager).toContainText(
            `Menampilkan ${body.meta.from} sampai ${body.meta.to} dari ${body.meta.total} data`,
            { timeout: 15000 },
        );

        const rowCount = await page.locator('table tbody tr').count();

        // Jumlah baris yang tampil harus sama dengan rentang pager dan tidak
        // boleh melebihi per_page (bug 16 baris dengan per_page 15).
        expect(rowCount).toBe(body.meta.to - body.meta.from + 1);
        expect(rowCount).toBeLessThanOrEqual(15);
        expect(body.meta.total).toBeGreaterThanOrEqual(rowCount);

        if (body.meta.total > 15) {
            await expect(
                page
                    .locator('nav')
                    .getByRole('link', { name: '2', exact: true }),
            ).toBeVisible();
        }
    });

    test('can view trial balance detailed report', async ({ page }) => {
        await page.goto('/reports/trial-balance-detailed');

        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });
    });

    test('shows the default fiscal year as a selected filter', async ({
        page,
    }) => {
        await page.goto('/reports/trial-balance-detailed');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        const fiscalYearChip = page.getByTestId(
            'report-active-filter-fiscal_year_id',
        );
        await expect(fiscalYearChip).toBeVisible({ timeout: 15000 });
        await expect(fiscalYearChip).not.toHaveText(
            /Select fiscal year|Pilih tahun fiskal/i,
        );

        await page.getByTestId('filter-button').click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const fiscalYearTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .nth(0);
        await expect(fiscalYearTrigger).toHaveText(/\S+/, { timeout: 10000 });
        await expect(fiscalYearTrigger).not.toHaveText(
            /Select fiscal year|Pilih tahun fiskal/i,
        );
    });

    test('can change fiscal year filter', async ({ page }) => {
        await page.goto('/reports/trial-balance-detailed');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        await page.getByRole('button', { name: /filters/i }).click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const fiscalYearTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .first();
        await fiscalYearTrigger.click({ force: true });

        const option = page
            .locator(
                '[role="option"]:visible, ul[aria-busy]:visible button:visible',
            )
            .nth(1);
        await expect(option).toBeVisible({ timeout: 10000 });

        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/trial-balance-detailed') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await option.click({ force: true });
        await filtersDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();
        await expectResponseOk(await listResponse);
    });

    test('keeps the last column visible at 1440 and 1920', async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });

        for (const width of [1440, 1920]) {
            await page.setViewportSize({
                width,
                height: width === 1440 ? 900 : 1080,
            });
            await page.goto('/reports/trial-balance-detailed');
            await expect(page.locator('table tbody tr').first()).toBeVisible({
                timeout: 30000,
            });

            const metrics = await page.evaluate(() => {
                const container = document.querySelector(
                    '[data-slot="table-container"]',
                ) as HTMLElement;
                const scroller = container.querySelector(
                    ':scope > div',
                ) as HTMLElement;
                const headers = [...container.querySelectorAll('thead th')];
                const last = headers.at(-1);

                return {
                    innerWidth: window.innerWidth,
                    clientWidth: scroller.clientWidth,
                    scrollWidth: scroller.scrollWidth,
                    containerRight: container.getBoundingClientRect().right,
                    lastRight: last?.getBoundingClientRect().right ?? 0,
                    lastText: last?.textContent?.trim() ?? '',
                };
            });

            expect(metrics.innerWidth).toBe(width);
            expect(metrics.scrollWidth).toBeLessThanOrEqual(
                metrics.clientWidth + 1,
            );
            expect(metrics.lastRight).toBeLessThanOrEqual(
                metrics.containerRight + 1,
            );
            // Spec forces the `id` locale above, so the last header is the
            // Indonesian label for `column.credit_balance` (see lang/id.json).
            expect(metrics.lastText).toContain('Saldo Kredit');
        }
    });

    test('can export trial balance detailed report', async ({ page }) => {
        await page.goto('/reports/trial-balance-detailed');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        const exportButton = page.getByRole('button', { name: /^Export$/i });
        await expect(exportButton).toBeEnabled({ timeout: 10000 });

        const exportResponse = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes('/api/reports/trial-balance-detailed/export') &&
                r.request().method() === 'POST',
            { timeout: 30000 },
        );
        await exportButton.click();
        const response = await exportResponse;
        await expectResponseOk(response);

        const body = await response.json();
        expect(body).toHaveProperty('url');
        expect(body).toHaveProperty('filename');
        expect(body.filename).toMatch(/^trial_balance_report_.*\.xlsx$/);
    });
});
