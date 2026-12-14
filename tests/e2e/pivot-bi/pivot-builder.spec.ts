import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('Pivot BI builder', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('admin can configure, preview, save, and export a pivot', async ({
        page,
    }) => {
        const datasetsResponse = page.waitForResponse(
            (r) => r.url().includes('/api/pivot-datasets'),
            { timeout: 30000 },
        );
        await page.goto('/reports/pivot-builder');
        await page.waitForURL('**/reports/pivot-builder', { timeout: 15000 });
        await expectResponseOk(await datasetsResponse);

        await expect(
            page.getByRole('heading', { name: 'Pivot Builder' }),
        ).toBeVisible();

        await page.getByRole('combobox', { name: 'Dataset' }).click();
        await page.getByRole('option', { name: 'Sales Orders' }).click();

        await page
            .getByRole('combobox', { name: 'Add dimension' })
            .first()
            .click();
        await page.getByRole('option', { name: 'Status', exact: true }).click();

        await page
            .getByRole('combobox', { name: 'Add dimension' })
            .nth(1)
            .click();
        await page.getByRole('option', { name: 'Month', exact: true }).click();

        await page.getByRole('combobox', { name: 'Add metric' }).click();
        await page.getByRole('option', { name: 'Count', exact: true }).click();

        await page.getByRole('combobox', { name: 'Add metric' }).click();
        await page
            .getByRole('option', { name: 'Grand Total', exact: true })
            .click();

        await page.getByRole('button', { name: 'Add filter' }).click();
        await page
            .getByRole('textbox', { name: 'Filter value' })
            .fill('confirmed');

        const [runResponse] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/pivot-reports/run') &&
                    r.request().method() === 'POST',
                { timeout: 30000 },
            ),
            page.getByRole('button', { name: 'Preview' }).click(),
        ]);
        await expectResponseOk(runResponse);
        await expect(page.getByRole('table').first()).toBeVisible();

        await page
            .getByLabel('Definition name')
            .fill(`E2E Pivot ${Date.now()}`);

        const [saveResponse] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/pivot-report-definitions') &&
                    r.request().method() === 'POST',
                { timeout: 30000 },
            ),
            page.getByRole('button', { name: 'Save definition' }).click(),
        ]);
        await expectResponseOk(saveResponse);

        const [exportResponse] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/pivot-reports/export') &&
                    r.request().method() === 'POST',
                { timeout: 30000 },
            ),
            page.getByRole('button', { name: 'Export Excel' }).click(),
        ]);
        await expectResponseOk(exportResponse);
    });

    test('run and export controls are shown to a user with pivot_report.run', async ({
        page,
    }) => {
        const datasetsResponse = page.waitForResponse(
            (r) => r.url().includes('/api/pivot-datasets'),
            { timeout: 30000 },
        );
        await page.goto('/reports/pivot-builder');
        await page.waitForURL('**/reports/pivot-builder', { timeout: 15000 });
        await expectResponseOk(await datasetsResponse);

        await page.getByRole('combobox', { name: 'Dataset' }).click();
        await page.getByRole('option', { name: 'Sales Orders' }).click();

        await expect(
            page.getByRole('button', { name: 'Preview' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Export Excel' }),
        ).toBeVisible();
    });
});
