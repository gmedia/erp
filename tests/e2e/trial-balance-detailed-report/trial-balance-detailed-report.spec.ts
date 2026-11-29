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
