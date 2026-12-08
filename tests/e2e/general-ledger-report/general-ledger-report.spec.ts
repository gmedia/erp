import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('General Ledger Report', () => {
    test.setTimeout(90000);

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can navigate to report page and see filters', async ({ page }) => {
        await page.goto('/reports/general-ledger');
        await page.waitForURL('**/reports/general-ledger', { timeout: 15000 });

        const filterButton = page.getByRole('button', { name: /filter/i });
        await expect(filterButton).toBeVisible({ timeout: 15000 });
        await filterButton.click();

        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const accountTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .first();
        await expect(accountTrigger).toBeVisible();

        const applyBtn = filtersDialog.getByRole('button', {
            name: /Apply Filters/i,
        });
        await expect(applyBtn).toBeVisible();
    });

    test('shows data with the preferred account and fiscal year by default', async ({
        page,
    }) => {
        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/reports/general-ledger');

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

    test('can view general ledger report table', async ({ page }) => {
        await page.goto('/reports/general-ledger');

        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        const rows = page.locator('table tbody tr');
        await expect(rows.first()).toBeVisible({ timeout: 15000 });
    });

    test('shows the default account and fiscal year as selected filters', async ({
        page,
    }) => {
        await page.goto('/reports/general-ledger');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        const accountChip = page.getByTestId('report-active-filter-account_id');
        await expect(accountChip).toBeVisible({ timeout: 15000 });
        await expect(accountChip).not.toHaveText(/Select Account|Pilih Akun/i);

        const fiscalYearChip = page.getByTestId(
            'report-active-filter-fiscal_year_id',
        );
        await expect(fiscalYearChip).toBeVisible();

        await page.getByTestId('filter-button').click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const accountTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .nth(0);
        await expect(accountTrigger).toHaveText(/\S+/, { timeout: 10000 });
        await expect(accountTrigger).not.toHaveText(
            /Select Account|Pilih Akun/i,
        );

        const fiscalYearTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .nth(1);
        await expect(fiscalYearTrigger).toHaveText(/\S+/);
        await expect(fiscalYearTrigger).not.toHaveText(
            /Select Fiscal Year|Pilih Tahun Fiskal/i,
        );
    });

    test('paginates rows consistently with the pager', async ({ page }) => {
        await page.goto('/reports/general-ledger');
        // Wait for the pager info first: before data arrives the table renders
        // a single "Loading..." placeholder row that must never be counted.
        // `[1-9]\d*` (not `\d+`) prevents matching the initial mount text
        // "Showing 0 to 0 of 0" (0 - 0 + 1 = 1) before the API returns data.
        const info = page
            .getByText(
                /(Showing|Menampilkan)\s+[1-9]\d*\s+(to|sampai)\s+[1-9]\d*\s+(of|dari)\s+[1-9]\d*/i,
            )
            .first();
        await expect(info).toBeVisible({ timeout: 30000 });
        const text = (await info.textContent()) ?? '';
        const match = text.match(
            /(\d+)\s+(?:to|sampai)\s+(\d+)\s+(?:of|dari)\s+(\d+)/i,
        );
        expect(match).not.toBeNull();
        const [, from, to, total] = match as RegExpMatchArray;
        const expectedCount = Number(to) - Number(from) + 1;
        // Default page size is 15; the API must slice rows so the pager and
        // the table agree (previously every row rendered while the pager
        // reported several pages).
        expect(expectedCount).toBeGreaterThan(0);
        expect(expectedCount).toBeLessThanOrEqual(15);
        if (Number(total) > 15) {
            expect(expectedCount).toBe(15);
        }
        await expect(page.locator('table tbody tr')).toHaveCount(
            expectedCount,
            { timeout: 10000 },
        );
    });

    test('can filter by account', async ({ page }) => {
        await page.goto('/reports/general-ledger');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        await page.getByRole('button', { name: /filters/i }).click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const accountTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .first();
        await accountTrigger.click({ force: true });

        const option = page.locator('ul.p-1 li button:visible').first();
        await expect(option).toBeVisible({ timeout: 10000 });
        await option.click({ force: true });

        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await filtersDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();
        await expectResponseOk(await listResponse);
    });

    test('can filter by date range', async ({ page }) => {
        await page.goto('/reports/general-ledger');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        await page.getByRole('button', { name: /filters/i }).click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        // Account is a required filter (W4-22): pick one before applying dates.
        await filtersDialog
            .locator('button[role="combobox"]')
            .first()
            .click({ force: true });
        const accountOption = page.locator('ul.p-1 li button:visible').first();
        await expect(accountOption).toBeVisible({ timeout: 10000 });
        await accountOption.click({ force: true });

        const dateInputs = filtersDialog.locator('input[type="text"]');
        const count = await dateInputs.count();

        if (count >= 2) {
            await dateInputs.nth(0).fill('2024-01-01');
            await dateInputs.nth(1).fill('2024-12-31');
        }

        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await filtersDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();
        await expectResponseOk(await listResponse);
    });

    test('can export general ledger report', async ({ page }) => {
        await page.goto('/reports/general-ledger');
        await expect(page.locator('table').first()).toBeVisible({
            timeout: 30000,
        });

        await page.getByRole('button', { name: /filters/i }).click();
        const filtersDialog = page.getByRole('dialog');
        await expect(filtersDialog).toBeVisible();

        const accountTrigger = filtersDialog
            .locator('button[role="combobox"]')
            .first();
        await accountTrigger.click({ force: true });

        const option = page.locator('ul.p-1 li button:visible').first();
        await expect(option).toBeVisible({ timeout: 10000 });
        await option.click({ force: true });

        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await filtersDialog
            .getByRole('button', { name: 'Apply Filters' })
            .click();
        await expectResponseOk(await listResponse);

        const exportButton = page.getByRole('button', { name: /^Export$/i });
        await expect(exportButton).toBeEnabled({ timeout: 10000 });

        const exportResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/general-ledger/export') &&
                r.request().method() === 'POST',
            { timeout: 30000 },
        );
        await exportButton.click();
        const response = await exportResponse;
        await expectResponseOk(response);

        const body = await response.json();
        expect(body).toHaveProperty('url');
        expect(body).toHaveProperty('filename');
        expect(body.filename).toMatch(/^general_ledger.*\.xlsx$/);
    });
});
