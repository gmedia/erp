import { expect, type Page } from '@playwright/test';
import { createBudget } from '../budgets/helpers';
import { expectResponseOk } from '../helpers';

export async function waitForBudgetVarianceReportResponse(
    page: Page,
): Promise<void> {
    const response = await page.waitForResponse(
        (r) =>
            r.request().method() === 'GET' &&
            r.url().includes('/api/reports/budget-variance') &&
            !r.url().includes('/export'),
        { timeout: 30000 },
    );
    await expectResponseOk(response);
}

export async function ensureBudgetExists(page: Page): Promise<string> {
    const budgetsResponse = page
        .waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                r.url().includes('/api/budgets'),
            { timeout: 30000 },
        )
        .catch(() => null);
    await page.goto('/budgets');
    await page.waitForURL('**/budgets', { timeout: 15000 });
    await budgetsResponse;

    const emptyState = page.getByText(/no results|no data|no budgets/i);
    const hasRows = await page
        .locator('tbody tr')
        .first()
        .isVisible()
        .catch(() => false);

    if (!hasRows || (await emptyState.isVisible().catch(() => false))) {
        return createBudget(page);
    }

    const firstCell = page.locator('tbody tr').first().locator('td').nth(1);
    const name = (await firstCell.textContent())?.trim();
    return name && name.length > 0 ? name : createBudget(page);
}

export async function openBudgetVarianceReport(page: Page): Promise<void> {
    const responsePromise = waitForBudgetVarianceReportResponse(page);

    await page.goto('/reports/budget-variance');
    await page.waitForURL('**/reports/budget-variance', { timeout: 15000 });
    await responsePromise;

    await expect(page.locator('table').first()).toBeVisible({
        timeout: 15000,
    });
}

export async function applyStatusFilter(
    page: Page,
    statusLabel: RegExp | string = /Over Budget/i,
): Promise<void> {
    await page.getByRole('button', { name: /filters/i }).click();
    const filtersDialog = page.getByRole('dialog');
    await expect(filtersDialog).toBeVisible();

    const statusTrigger = filtersDialog
        .locator('button')
        .filter({ hasText: /All statuses|Within Budget|Warning|Over Budget/i })
        .first();
    await statusTrigger.click({ force: true });

    const option = page
        .locator('[role="option"]:visible')
        .filter({ hasText: statusLabel })
        .first();
    await expect(option).toBeVisible({ timeout: 10000 });
    await option.click({ force: true });

    const [response] = await Promise.all([
        page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                r.url().includes('/api/reports/budget-variance') &&
                !r.url().includes('/export') &&
                r.url().includes('status='),
            { timeout: 30000 },
        ),
        filtersDialog.getByRole('button', { name: 'Apply Filters' }).click(),
    ]);
    await expectResponseOk(response);
}
