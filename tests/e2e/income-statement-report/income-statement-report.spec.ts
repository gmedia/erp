import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('Income Statement Report', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('can view income statement report', async ({ page }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        await expect(
            page.getByRole('heading', { name: 'Income Statement' }),
        ).toBeVisible();

        await expect(page.getByText('Revenue').first()).toBeVisible();
    });

    test('indents accounts by tree depth instead of stored level', async ({
        page,
    }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const codeBox = async (code: string) => {
            const locator = page.getByText(code, { exact: true }).first();
            await expect(locator).toBeVisible({ timeout: 15000 });

            return locator.boundingBox();
        };

        const root = await codeBox('50000');
        const siblingA = await codeBox('52000');
        const siblingB = await codeBox('53000');

        expect(root).not.toBeNull();
        expect(siblingA).not.toBeNull();
        expect(siblingB).not.toBeNull();
        expect(
            Math.abs((siblingA?.x ?? 0) - (siblingB?.x ?? 0)),
        ).toBeLessThanOrEqual(1);
        expect(siblingA?.x ?? 0).toBeGreaterThan((root?.x ?? 0) + 10);
    });

    for (const width of [1440, 1024]) {
        test(`keeps filters and export on one row below the title at ${width}px`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 900 });
            const reportResponse = page.waitForResponse(
                (r) =>
                    r.url().includes('/api/reports/income-statement') &&
                    !r.url().includes('/export') &&
                    r.request().method() === 'GET',
                { timeout: 30000 },
            );
            await page.goto('/reports/income-statement');
            await expectResponseOk(await reportResponse);

            const bar = page.getByTestId('financial-desktop-filter-bar');
            await expect(bar).toBeVisible();
            await expect(bar.getByRole('combobox')).toHaveCount(4);

            const headingBox = await page
                .getByRole('heading', { level: 1 })
                .boundingBox();
            const barBox = await bar.boundingBox();
            const exportBox = await bar
                .getByRole('button', { name: /^Export$/i })
                .boundingBox();
            const pdfBox = await bar
                .getByRole('button', { name: 'Download PDF' })
                .boundingBox();
            expect(headingBox).not.toBeNull();
            expect(barBox).not.toBeNull();
            expect(exportBox).not.toBeNull();
            expect(pdfBox).not.toBeNull();

            expect(barBox!.y).toBeGreaterThanOrEqual(
                headingBox!.y + headingBox!.height,
            );
            expect(
                Math.abs(pdfBox!.x + pdfBox!.width - barBox!.x - barBox!.width),
            ).toBeLessThanOrEqual(1);
            expect(Math.abs(pdfBox!.y - exportBox!.y)).toBeLessThanOrEqual(1);

            for (const filter of await bar.getByRole('combobox').all()) {
                const box = await filter.boundingBox();
                expect(box).not.toBeNull();
                expect(Math.abs(box!.y - exportBox!.y)).toBeLessThanOrEqual(2);
            }
        });
    }

    test('can change fiscal year selector', async ({ page }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const fiscalYearSelector = page.getByRole('combobox').nth(0);
        await expect(fiscalYearSelector).toBeVisible();
        await fiscalYearSelector.click();

        const options = page.locator('[role="option"]:visible');
        await expect(options.first()).toBeVisible({ timeout: 5000 });
        const count = await options.count();
        const fiscalYearChange = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await options.nth(count - 1).click({ force: true });
        await expectResponseOk(await fiscalYearChange);
    });

    test('can change comparison year selector', async ({ page }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const comparisonSelector = page.getByRole('combobox').nth(1);
        await expect(comparisonSelector).toBeVisible();
        await comparisonSelector.click();

        const options = page.locator('[role="option"]:visible');
        await expect(options.first()).toBeVisible({ timeout: 5000 });
        const count = await options.count();
        const comparisonChange = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await options.nth(count - 1).click({ force: true });
        await expectResponseOk(await comparisonChange);
    });

    test('can change branch selector', async ({ page }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const branchSelector = page.getByRole('combobox').nth(2);
        await expect(branchSelector).toBeVisible();
        const branchesResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/branches') &&
                r.request().method() === 'GET',
            { timeout: 10000 },
        );
        await branchSelector.click();
        await expectResponseOk(await branchesResponse);

        const options = page.locator('ul.p-1 li button:visible');
        await expect(options.first()).toBeVisible({ timeout: 5000 });

        const branchChange = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await options.first().click({ force: true });
        await expectResponseOk(await branchChange);
    });

    test('can filter income statement by department', async ({ page }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const departmentSelector = page.getByRole('combobox', {
            name: 'Department',
        });
        await expect(departmentSelector).toBeVisible();
        const departmentsResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/departments') &&
                r.request().method() === 'GET',
            { timeout: 10000 },
        );
        await departmentSelector.click();
        await expectResponseOk(await departmentsResponse);

        const withoutDepartment = page.getByRole('button', {
            name: 'Without Department',
        });
        await expect(withoutDepartment).toBeVisible({ timeout: 5000 });

        const filteredResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.url().includes('department_id=none') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await withoutDepartment.click();
        await expectResponseOk(await filteredResponse);

        await expect(page.getByText('Revenue').first()).toBeVisible();
    });

    test('sends numeric department_id when a seeded department is selected', async ({
        page,
    }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const departmentSelector = page.getByRole('combobox', {
            name: 'Department',
        });
        const departmentsResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/departments') &&
                r.request().method() === 'GET',
            { timeout: 10000 },
        );
        await departmentSelector.click();
        await expectResponseOk(await departmentsResponse);

        const departmentOption = page
            .locator('ul.p-1 li button:visible')
            .filter({ hasNotText: 'Without Department' })
            .first();
        await expect(departmentOption).toBeVisible({ timeout: 5000 });

        const filteredResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                /[?&]department_id=\d+/.test(r.url()) &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await departmentOption.click();
        await expectResponseOk(await filteredResponse);
    });

    test('can export income statement report', async ({ page }) => {
        test.setTimeout(60000);

        const initialResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/reports/income-statement');
        await expectResponseOk(await initialResponse);

        const exportResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/income-statement/export') &&
                r.request().method() === 'POST',
            { timeout: 30000 },
        );
        await page.getByRole('button', { name: /^Export$/i }).click();
        const response = await exportResponse;
        await expectResponseOk(response);

        const body = await response.json();
        expect(body).toHaveProperty('url');
        expect(body).toHaveProperty('filename');
        expect(body.filename).toMatch(/^income_statement_report_.*\.xlsx$/);
    });
});
