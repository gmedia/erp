import { expect, test, type Locator, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';
import { searchReportConfiguration } from './helpers';

async function openEditDialog(page: Page, query: string): Promise<Locator> {
    await searchReportConfiguration(page, query);
    const row = page.locator('tbody tr').first();
    await expect(row).toBeVisible();
    await row.getByRole('button').last().click();
    await page.getByRole('menuitem', { name: /^Edit$/ }).click();

    const dialog = page.getByRole('dialog', {
        name: /Report Configuration/i,
    });
    await expect(dialog).toBeVisible();

    return dialog;
}

test.describe('Report Configuration E2E Tests', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/report-configurations') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await page.goto('/report-configurations');
        await expectResponseOk(await listResponse);
    });

    test('can view Report Configurations list with seeded defaults', async ({
        page,
    }) => {
        await expect(page.locator('table')).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();
        await expect(page.locator('tbody')).toContainText('Balance Sheet');
    });

    test('can search Report Configurations', async ({ page }) => {
        await searchReportConfiguration(page, 'Balance');
        await expect(page.locator('tbody')).toContainText('Balance Sheet');
    });

    test('can filter Report Configurations by report type', async ({
        page,
    }) => {
        const filterButton = page.getByRole('button', { name: /filter/i });
        await filterButton.click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
    });

    test('can open actions menu and view modal', async ({ page }) => {
        const row = page.locator('tbody tr').first();
        await expect(row).toBeVisible();
        await row.getByRole('button').last().click();

        const viewItem = page.getByRole('menuitem', { name: /View/i });
        await expect(viewItem).toBeVisible({ timeout: 5000 });
        await viewItem.click();

        const viewDialog = page.getByRole('dialog', {
            name: /Report Configuration Details/i,
        });
        await expect(viewDialog).toBeVisible();
        await expect(viewDialog).toContainText(/Sections/i);
    });

    test('can export Report Configurations', async ({ page }) => {
        const downloadPromise = page.waitForEvent('download');
        await page.getByRole('button', { name: /export/i }).click();
        const download = await downloadPromise;
        expect(download.suggestedFilename()).toBeTruthy();
    });

    test('datatable has correct checkbox behavior', async ({ page }) => {
        const headerCheckboxes = page.locator(
            'thead [data-testid="select-all"]',
        );
        await expect(headerCheckboxes).toHaveCount(1);
        await expect(headerCheckboxes.first()).toBeVisible();

        const row = page.locator('tbody tr').first();
        const bodyCheckbox = row.locator('[data-testid="select-row"]').first();
        await expect(bodyCheckbox).toBeVisible();
    });

    test('can sort Report Configurations by code and name', async ({
        page,
    }) => {
        test.setTimeout(90000);
        const sortableColumns = ['Code', 'Name'];

        for (const column of sortableColumns) {
            const sortButton = page
                .locator('thead')
                .getByRole('button', { name: column, exact: true });
            await expect(sortButton).toBeVisible();
            const ascSortResponse = page.waitForResponse(
                (r) =>
                    r.url().includes('/api/report-configurations') &&
                    r.request().method() === 'GET',
            );
            await sortButton.click();
            await expectResponseOk(await ascSortResponse);
            const descSortResponse = page.waitForResponse(
                (r) =>
                    r.url().includes('/api/report-configurations') &&
                    r.request().method() === 'GET',
            );
            await sortButton.click();
            await expectResponseOk(await descSortResponse);
        }
    });

    test('edit modal section name and formula inputs have usable width', async ({
        page,
    }) => {
        const row = page.locator('tbody tr').first();
        await expect(row).toBeVisible();
        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: /^Edit$/ }).click();

        const dialog = page.getByRole('dialog', {
            name: /Report Configuration/i,
        });
        await expect(dialog).toBeVisible();

        const nameInput = dialog.locator('tbody input').nth(2);
        const formulaInput = dialog.locator('tbody input').nth(5);
        await expect(nameInput).toBeVisible();
        await expect(nameInput).not.toHaveValue('');

        const nameWidth = await nameInput.evaluate((el) => el.clientWidth);
        const formulaWidth = await formulaInput.evaluate(
            (el) => el.clientWidth,
        );
        expect(nameWidth).toBeGreaterThanOrEqual(160);
        expect(formulaWidth).toBeGreaterThanOrEqual(190);
    });

    test('add modal section name and formula inputs have usable width', async ({
        page,
    }) => {
        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', {
            name: /Add New Report Configuration/i,
        });
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: /Add Section/i }).click();

        const nameInput = dialog.locator('tbody input').nth(2);
        const formulaInput = dialog.locator('tbody input').nth(5);
        await expect(nameInput).toBeVisible();

        const nameWidth = await nameInput.evaluate((el) => el.clientWidth);
        const formulaWidth = await formulaInput.evaluate(
            (el) => el.clientWidth,
        );
        expect(nameWidth).toBeGreaterThanOrEqual(160);
        expect(formulaWidth).toBeGreaterThanOrEqual(190);
    });

    test('sections table fits at 1440 and code inputs fit longest seeded code', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });

        const dialog = await openEditDialog(page, 'Income Statement');
        const scroller = dialog
            .locator('[data-slot="table-container"] > div')
            .first();
        const tableMetrics = await scroller.evaluate((el) => ({
            clientWidth: el.clientWidth,
            scrollWidth: el.scrollWidth,
        }));
        expect(tableMetrics.scrollWidth).toBeLessThanOrEqual(
            tableMetrics.clientWidth + 1,
        );

        const rows = dialog.locator('tbody tr');
        const rowCount = await rows.count();
        const codes: string[] = [];
        for (let index = 0; index < rowCount; index += 1) {
            const codeInput = rows.nth(index).locator('input').nth(1);
            const value = await codeInput.inputValue();
            codes.push(value);
            const codeMetrics = await codeInput.evaluate((el) => ({
                clientWidth: el.clientWidth,
                scrollWidth: el.scrollWidth,
            }));
            expect(
                codeMetrics.scrollWidth,
                `code "${value}" is truncated`,
            ).toBeLessThanOrEqual(codeMetrics.clientWidth + 1);
        }
        expect(codes).toContain('non_operating_expense_header');

        await page.keyboard.press('Escape');
        const trialDialog = await openEditDialog(page, 'Trial Balance');
        const trialCodeValues = await trialDialog
            .locator('tbody input')
            .evaluateAll((inputs) =>
                inputs
                    .map((input) => (input as HTMLInputElement).value)
                    .filter((value) => value.length > 0),
            );
        expect(trialCodeValues).toContain('total_debit_credit');
        const trialCodeInput = trialDialog
            .locator('tbody tr')
            .filter({ has: page.locator('input') })
            .first()
            .locator('input')
            .nth(1);
        const trialMetrics = await trialCodeInput.evaluate((el) => ({
            clientWidth: el.clientWidth,
            scrollWidth: el.scrollWidth,
        }));
        expect(trialMetrics.scrollWidth).toBeLessThanOrEqual(
            trialMetrics.clientWidth + 1,
        );
    });

    test('sections table fits at true 1920 viewport', async ({ page }) => {
        await page.setViewportSize({ width: 1920, height: 1080 });
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/report-configurations') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await page.reload();
        await expectResponseOk(await listResponse);

        expect(await page.evaluate(() => window.innerWidth)).toBe(1920);

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: /Add New Report Configuration/i,
        });
        await expect(dialog).toBeVisible();
        await dialog.getByRole('button', { name: /Add Section/i }).click();

        const scroller = dialog
            .locator('[data-slot="table-container"] > div')
            .first();
        const tableMetrics = await scroller.evaluate((el) => ({
            clientWidth: el.clientWidth,
            scrollWidth: el.scrollWidth,
        }));
        expect(tableMetrics.scrollWidth).toBeLessThanOrEqual(
            tableMetrics.clientWidth + 1,
        );
    });

    test('add modal labels are translated on locale id', async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        const listResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/report-configurations') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await page.reload();
        await expectResponseOk(await listResponse);

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: /Tambah Konfigurasi Laporan Baru/i,
        });
        await expect(dialog).toBeVisible();

        await expect(dialog.getByLabel('Kode', { exact: true })).toBeVisible();
        await expect(dialog.getByLabel('Nama', { exact: true })).toBeVisible();
        await expect(
            dialog.getByText('Deskripsi', { exact: true }),
        ).toBeVisible();
        await expect(dialog.getByText('Aktif', { exact: true })).toBeVisible();
        await expect(dialog.getByText('Bagian', { exact: true })).toBeVisible();

        const addSection = dialog.getByRole('button', {
            name: /Tambah Bagian/i,
        });
        await expect(addSection).toBeVisible();
        await addSection.click();

        const headers = dialog.locator('thead');
        await expect(headers).toContainText('Urutan');
        await expect(headers).toContainText('Tipe Akun');
        await expect(headers).toContainText('Kode Induk');
    });
});
