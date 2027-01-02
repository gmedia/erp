import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const ROUTE = '/reports/demand-forecast';
const API = '/api/reports/demand-forecast';

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

test.describe('Demand Forecast report', () => {
    test('renders summary, table, filters, and export cleanly', async ({
        page,
    }) => {
        const errors = collectErrors(page);

        await login(page, undefined, undefined, {
            requireDashboard: false,
        });

        const initialResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === API,
            { timeout: 30000 },
        );
        await page.goto(ROUTE);
        await expectResponseOk(await initialResponse);

        await expect(page).toHaveURL(/\/reports\/demand-forecast$/);
        await expect(
            page.getByRole('heading', {
                name: 'Demand Forecast Report',
                level: 1,
            }),
        ).toBeVisible();

        for (const title of [
            'Forecast items',
            'Items to reorder',
            'Total forecast demand',
            'Total suggested reorder qty',
        ]) {
            await expect(
                page.getByText(title, { exact: true }).first(),
            ).toBeVisible();
        }

        const table = page.locator('table').first();
        await expect(table).toBeVisible();
        for (const header of [
            'Product',
            'Category',
            'Warehouse',
            'Available Stock',
            'Reorder Point',
            'Avg Daily Demand',
            'Forecast Demand',
            'Suggested Reorder Qty',
            'Confidence',
        ]) {
            await expect(
                page.locator('thead th').filter({ hasText: header }).first(),
            ).toBeVisible();
        }
        await expect(page.locator('tbody tr').first()).toBeVisible();

        await page.getByTestId('filter-button').click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        for (const fieldLabel of [
            'Search',
            'Warehouse',
            'Branch',
            'Category',
            'Horizon',
            'Lookback',
            'Only reorder needed',
        ]) {
            await expect(
                filtersDialog.getByText(fieldLabel, { exact: true }).first(),
            ).toBeVisible();
        }

        const horizonTrigger = filtersDialog
            .getByRole('combobox')
            .filter({ hasText: '30 days' })
            .first();
        await expect(horizonTrigger).toBeVisible();
        await horizonTrigger.click();
        await page
            .getByRole('option', { name: '60 days', exact: true })
            .click();

        const filteredResponse = page.waitForResponse((response) => {
            if (response.request().method() !== 'GET') return false;
            const url = new URL(response.url());
            return (
                url.pathname === API &&
                url.searchParams.get('horizon_days') === '60'
            );
        });
        await filtersDialog
            .getByRole('button', { name: 'Apply Filters', exact: true })
            .click();
        await expectResponseOk(await filteredResponse);
        await expect(filtersDialog).toBeHidden();
        await expect(table).toBeVisible();

        const exportResponsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === `${API}/export`,
        );
        await page.getByTestId('demand-forecast-export').click();
        const exportResponse = await exportResponsePromise;
        await expectResponseOk(exportResponse);
        const exportBody = (await exportResponse.json()) as {
            url?: string;
            filename?: string;
        };
        expect(exportBody.url).toBeTruthy();
        expect(exportBody.filename).toMatch(
            /^demand_forecast_report_.*\.xlsx$/,
        );

        expect(errors).toEqual([]);
    });
});
