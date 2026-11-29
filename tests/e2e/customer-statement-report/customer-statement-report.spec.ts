import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';
import { openCustomerStatementReport } from './helpers';

test.describe('Customer Statement Report', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can view report page', async ({ page }) => {
        await openCustomerStatementReport(page);
        await expect(page.locator('table')).toBeVisible();
    });

    test('shows data with the preferred customer by default', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                response.url().includes('/api/reports/customer-statement') &&
                !response.url().includes('/export'),
            { timeout: 30000 },
        );

        await page.goto('/reports/customer-statement');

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

    test('shows the default customer and period as selected filters', async ({
        page,
    }) => {
        await openCustomerStatementReport(page);

        const customerChip = page.getByTestId(
            'report-active-filter-customer_id',
        );
        await expect(customerChip).toBeVisible({ timeout: 15000 });
        await expect(customerChip).not.toHaveText(
            /Select customer|Pilih pelanggan/i,
        );

        const periodChip = page.getByTestId('report-active-filter-start_date');
        await expect(periodChip).toBeVisible();

        await page.getByTestId('filter-button').click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const customerTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .nth(0);
        await expect(customerTrigger).toHaveText(/\S+/, { timeout: 10000 });
        await expect(customerTrigger).not.toHaveText(
            /Select customer|Pilih pelanggan/i,
        );
    });

    test('can sort by column', async ({ page }) => {
        await openCustomerStatementReport(page);
        const sortResponsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                response.url().includes('/api/reports/customer-statement') &&
                response.url().includes('sort_by='),
        );
        await page
            .getByRole('button', { name: 'Customer', exact: true })
            .click({ force: true });
        await expectResponseOk(await sortResponsePromise);
    });

    test('can export report', async ({ page }) => {
        await openCustomerStatementReport(page);
        const exportResponsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                response
                    .url()
                    .includes('/api/reports/customer-statement/export'),
        );
        await page
            .getByRole('button', { name: /export/i })
            .click({ force: true });
        await expectResponseOk(await exportResponsePromise);
    });

    test('can open filters dialog', async ({ page }) => {
        await openCustomerStatementReport(page);
        await page.getByRole('button', { name: /filters/i }).click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();
        await expect(
            filtersDialog.getByRole('button', { name: 'Apply Filters' }),
        ).toBeVisible();
    });
});
