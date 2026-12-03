import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const PAGE_PATH = '/reports/profit-loss-by-department';
const API_PATH = '/api/reports/profit-loss-by-department';

async function openReport(page: import('@playwright/test').Page) {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });

    const reportResponse = page.waitForResponse(
        (response) =>
            response.url().includes(API_PATH) &&
            !response.url().includes('/export') &&
            response.request().method() === 'GET',
        { timeout: 30000 },
    );
    await page.goto(PAGE_PATH);
    const response = await reportResponse;
    await expectResponseOk(response);

    return (await response.json()) as {
        report: {
            departments: { key: string; name: string | null }[];
            totals: { net_income: { total: number } };
        };
    };
}

test.describe('Laba Rugi per Departemen (desktop)', () => {
    test.use({ viewport: { width: 1280, height: 800 }, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('menampilkan judul, tabel pendapatan dan beban, serta laba bersih', async ({ page }) => {
        test.setTimeout(60000);

        await openReport(page);

        await expect(page.getByRole('heading', { name: 'Laba Rugi per Departemen' })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Pendapatan', exact: true })).toBeVisible();
        await expect(page.getByRole('heading', { name: 'Beban', exact: true })).toBeVisible();
        await expect(page.getByText('Laba Bersih', { exact: true }).first()).toBeVisible();
        await expect(page.getByRole('columnheader', { name: 'Total', exact: true }).first()).toBeVisible();
    });

    test('kolom departemen sama dengan respons API dan selalu diakhiri Total', async ({ page }) => {
        test.setTimeout(60000);

        const body = await openReport(page);
        const headers = page.getByRole('columnheader');

        for (const department of body.report.departments) {
            const label = department.name ?? 'Tanpa Departemen';
            await expect(headers.filter({ hasText: label }).first()).toBeVisible();
        }

        await expect(headers.last()).toHaveText('Total');
    });

    test('tidak memakai tabel kartu: tabel laporan tetap berupa tabel', async ({ page }) => {
        test.setTimeout(60000);

        await openReport(page);

        await expect(page.locator('table').first()).toBeVisible();
    });
});

test.describe('Laba Rugi per Departemen (ponsel 390)', () => {
    test.use({ viewport: { width: 390, height: 844 }, colorScheme: 'light', hasTouch: true, isMobile: true });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('tetap tabel dan bergulir horizontal tanpa melebar keluar layar', async ({ page }) => {
        test.setTimeout(60000);

        await openReport(page);

        await expect(page.locator('table').first()).toBeVisible();

        const pageOverflow = await page.evaluate(
            () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
        );
        expect(pageOverflow).toBeLessThanOrEqual(1);
    });

    test('kolom Kode dan Nama Akun tetap terlihat saat digulir ke kanan', async ({ page }) => {
        test.setTimeout(60000);

        await openReport(page);

        const codeHeader = page.getByRole('columnheader', { name: 'Kode', exact: true }).first();
        const nameHeader = page.getByRole('columnheader', { name: 'Nama Akun', exact: true }).first();
        await expect(codeHeader).toBeVisible();
        await expect(nameHeader).toBeVisible();

        const scroller = page.locator('[data-slot="table-container"] .overflow-x-auto').first();
        await scroller.evaluate((element) => {
            element.scrollLeft = element.scrollWidth;
        });

        await expect(codeHeader).toBeInViewport();
        await expect(nameHeader).toBeInViewport();
    });
});
