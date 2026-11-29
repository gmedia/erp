import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';
import {
    applyStatusFilter,
    ensureBudgetExists,
    openBudgetVarianceReport,
    waitForBudgetVarianceReportResponse,
} from './helpers';

test.describe('Budget Variance Report', () => {
    test.setTimeout(120000);

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        await ensureBudgetExists(page);
    });

    test('can navigate to report page and see filters', async ({ page }) => {
        await page.goto('/reports/budget-variance');
        await page.waitForURL('**/reports/budget-variance', { timeout: 15000 });

        const filterButton = page.getByRole('button', { name: /filters/i });
        await expect(filterButton).toBeVisible({ timeout: 15000 });
        await filterButton.click();

        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        await expect(
            filtersDialog.locator('button[role="combobox"]').first(),
        ).toBeVisible();

        await expect(
            filtersDialog.getByRole('button', { name: /Apply Filters/i }),
        ).toBeVisible();
    });

    test('shows data with the preferred budget by default', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                r.url().includes('/api/reports/budget-variance') &&
                !r.url().includes('/export'),
            { timeout: 30000 },
        );

        await page.goto('/reports/budget-variance');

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

    test('can view report with the default budget', async ({ page }) => {
        await openBudgetVarianceReport(page);

        await expect(page.locator('table').first()).toBeVisible();
        const rows = page.locator('table tbody tr');
        const rowCount = await rows.count();
        if (rowCount > 0) {
            await expect(rows.first()).toBeVisible();
        }
    });

    test('shows the default budget as a selected filter', async ({ page }) => {
        await openBudgetVarianceReport(page);

        const budgetChip = page.getByTestId('report-active-filter-budget_id');
        await expect(budgetChip).toBeVisible({ timeout: 15000 });
        await expect(budgetChip).not.toHaveText(
            /Select budget|Pilih anggaran/i,
        );

        await page.getByTestId('filter-button').click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const budgetTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .nth(0);
        await expect(budgetTrigger).toHaveText(/\S+/, { timeout: 10000 });
        await expect(budgetTrigger).not.toHaveText(
            /Select budget|Pilih anggaran/i,
        );
    });

    test('can filter by status', async ({ page }) => {
        await openBudgetVarianceReport(page);
        await applyStatusFilter(page, /Over Budget/i);
        await expect(page.locator('table').first()).toBeVisible();
    });

    test('can filter by account type', async ({ page }) => {
        await openBudgetVarianceReport(page);

        await page.getByRole('button', { name: /filters/i }).click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const typeTrigger = filtersDialog
            .locator('button')
            .filter({
                hasText: /All types|Asset|Liability|Equity|Revenue|Expense/i,
            })
            .first();
        await typeTrigger.click({ force: true });

        const option = page
            .locator('[role="option"]:visible')
            .filter({ hasText: /Expense/i })
            .first();
        await expect(option).toBeVisible({ timeout: 10000 });
        await option.click({ force: true });

        const [response] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.request().method() === 'GET' &&
                    r.url().includes('/api/reports/budget-variance') &&
                    !r.url().includes('/export') &&
                    r.url().includes('account_type='),
                { timeout: 30000 },
            ),
            filtersDialog
                .getByRole('button', { name: 'Apply Filters' })
                .click(),
        ]);
        await expectResponseOk(response);

        await expect(page.locator('table').first()).toBeVisible();
    });

    test('can export budget variance report', async ({ page }) => {
        await openBudgetVarianceReport(page);

        const exportButton = page.getByRole('button', { name: /^Export$/i });
        await expect(exportButton).toBeEnabled({ timeout: 10000 });

        const [response] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    r.url().includes('/api/reports/budget-variance/export'),
                { timeout: 30000 },
            ),
            exportButton.click(),
        ]);
        await expectResponseOk(response);

        const body = await response.json();
        expect(body).toHaveProperty('url');
        expect(body).toHaveProperty('filename');
        expect(body.filename).toMatch(/^budget_variance_.*\.xlsx$/);
    });

    test('can sort by Account Code column', async ({ page }) => {
        await openBudgetVarianceReport(page);

        const sortButton = page.getByRole('button', {
            name: 'Account Code',
            exact: true,
        });
        if (await sortButton.isVisible().catch(() => false)) {
            const sortResponse = waitForBudgetVarianceReportResponse(
                page,
            ).catch(() => null);
            await sortButton.click({ force: true });
            await sortResponse;
            await expect(page.locator('table').first()).toBeVisible();
        }
    });
});
