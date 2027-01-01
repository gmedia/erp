import { expect, test, type Page } from '@playwright/test';
import os from 'node:os';
import path from 'node:path';
import { apiGet } from '../business-flows/helpers';
import { login } from '../helpers';

const SHOTS_DIR = path.join(os.homedir(), '.erp-agent', 'shots-669b');
const shot = (name: string) => path.join(SHOTS_DIR, name);

const SOCIAL_POLICY = {
    socialLoginEnabled: true,
    passwordLoginEnabled: true,
    personalAccountsEnabled: false,
    providers: ['google', 'microsoft'],
};

async function useIndonesianLocale(page: Page): Promise<void> {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });
}

async function setViewport(
    page: Page,
    width: number,
    height: number,
): Promise<void> {
    await page.setViewportSize({ width, height });
    expect(await page.evaluate(() => window.innerWidth)).toBe(width);
}

async function expectContrastingBorder(
    page: Page,
    selector: string,
): Promise<void> {
    const styles = await page
        .locator(selector)
        .first()
        .evaluate((el) => {
            const buttonStyle = getComputedStyle(el);
            const input = document.querySelector('input#email');
            const inputStyle = input ? getComputedStyle(input) : null;

            return {
                width: buttonStyle.borderTopWidth,
                color: buttonStyle.borderTopColor,
                inputColor: inputStyle?.borderTopColor ?? null,
            };
        });

    expect(styles.width).toBe('1px');
    expect(styles.color).not.toBe('rgba(0, 0, 0, 0)');

    if (styles.inputColor) {
        // Border must differ from the faint default input token.
        expect(styles.color).not.toBe(styles.inputColor);
    }
}

type CustomerInvoiceRow = {
    amount_due?: string | number | null;
    invoice_date?: string | null;
    customer?: { id?: number | null } | null;
};

async function openInvoiceCustomerDates(
    page: Page,
    status: string,
): Promise<Map<number, string[]>> {
    const body = await apiGet<{ data?: CustomerInvoiceRow[] }>(
        page,
        `/api/customer-invoices?status=${status}&per_page=100`,
    );
    const dates = new Map<number, string[]>();

    for (const row of body.data ?? []) {
        const customerId = row.customer?.id;
        if (typeof customerId === 'number' && Number(row.amount_due) > 0) {
            const list = dates.get(customerId) ?? [];
            if (row.invoice_date) {
                list.push(row.invoice_date);
            }
            dates.set(customerId, list);
        }
    }

    return dates;
}

async function findCustomerWithPartiallyPaidAndOverdue(
    page: Page,
): Promise<{ customerId: number; startDate: string; endDate: string } | null> {
    const [partiallyPaid, overdue] = await Promise.all([
        openInvoiceCustomerDates(page, 'partially_paid'),
        openInvoiceCustomerDates(page, 'overdue'),
    ]);

    const customerId = [...partiallyPaid.keys()].find((id) => overdue.has(id));
    if (customerId === undefined) {
        return null;
    }

    const dates = [
        ...(partiallyPaid.get(customerId) ?? []),
        ...(overdue.get(customerId) ?? []),
    ].sort();
    if (dates.length === 0) {
        return null;
    }

    return {
        customerId,
        startDate: dates[0],
        endDate: dates[dates.length - 1],
    };
}

test.describe('issue 669 remaining login (locale id)', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('login page is Indonesian at 1440px', async ({ page }) => {
        await page.route('**/api/social/policy', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(SOCIAL_POLICY),
            }),
        );
        await useIndonesianLocale(page);
        await setViewport(page, 1440, 900);
        await page.goto('/login', { waitUntil: 'domcontentloaded' });

        await expect(page.getByPlaceholder('Kata sandi')).toBeVisible({
            timeout: 15000,
        });
        await expect(
            page.getByRole('button', { name: 'Lanjutkan dengan Google' }),
        ).toBeVisible();
        await expect(page.getByText('atau', { exact: true })).toBeVisible();
        await expectContrastingBorder(
            page,
            '[data-test="social-login-google"]',
        );
        await expectContrastingBorder(
            page,
            '[data-test="social-login-microsoft"]',
        );

        await page.screenshot({ path: shot('login-id-1440.png') });
    });

    test('login page is Indonesian at 390px', async ({ page }) => {
        await page.route('**/api/social/policy', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(SOCIAL_POLICY),
            }),
        );
        await useIndonesianLocale(page);
        await setViewport(page, 390, 844);
        await page.goto('/login', { waitUntil: 'domcontentloaded' });

        await expect(page.getByPlaceholder('Kata sandi')).toBeVisible({
            timeout: 15000,
        });
        await expect(
            page.getByRole('button', { name: 'Lanjutkan dengan Google' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Lanjutkan dengan Microsoft' }),
        ).toBeVisible();
        await expectContrastingBorder(
            page,
            '[data-test="social-login-google"]',
        );
        await expectContrastingBorder(
            page,
            '[data-test="social-login-microsoft"]',
        );

        await page.screenshot({ path: shot('login-id-390.png') });
    });
});

test.describe('issue 669 remaining admin settings (locale id)', () => {
    test('admin settings renders Indonesian labels at 1440px', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        await setViewport(page, 1440, 900);
        await login(page);
        await page.goto('/admin-settings', { waitUntil: 'domcontentloaded' });

        await expect(
            page.getByRole('heading', { level: 1, name: 'Pengaturan Admin' }),
        ).toBeVisible({ timeout: 15000 });
        await expect(
            page.getByText('Nama Perusahaan', { exact: true }),
        ).toBeVisible();
        await expect(page.getByTestId('save-general-settings')).toHaveText(
            'Simpan',
        );

        await page.screenshot({ path: shot('admin-settings-id-1440.png') });

        const logoLimits = page.getByText(
            'Format yang didukung: SVG. Ukuran berkas maksimum: 2 MB.',
            { exact: true },
        );
        await expect(logoLimits).toBeVisible();
        await expect(
            page.getByText(
                'Disarankan: kanvas persegi, mis. 512×512 px. Logo tampil 20 px di sidebar dan hingga 56 px pada pratinjau ini.',
                { exact: true },
            ),
        ).toBeVisible();
        await logoLimits.scrollIntoViewIfNeeded();
        await page.waitForTimeout(300);
        await page.screenshot({
            path: shot('admin-settings-logo-id-1440.png'),
        });
    });
});

test.describe('issue 669 remaining language switcher (locale id)', () => {
    test('language switcher renders SVG flags at 390px', async ({ page }) => {
        await useIndonesianLocale(page);
        await setViewport(page, 390, 844);
        await login(page);

        await page.getByRole('button', { name: 'Toggle Sidebar' }).click();

        // Sejak #685 pemilih bahasa dipindah ke menu pengguna di footer sidebar
        // ponsel; buka baris pengguna untuk melihat bendera SVG.
        const sheet = page.locator('[data-slot="sidebar"][data-mobile="true"]');
        await sheet.getByRole('button', { name: /Admin User/ }).click();

        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible({ timeout: 15000 });
        await expect(
            menu.locator('[data-testid="locale-flag-id"]'),
        ).toBeVisible();
        await page.waitForTimeout(400);

        const menuStyles = await menu.evaluate((el) => {
            const style = getComputedStyle(el);

            return {
                opacity: style.opacity,
                backgroundColor: style.backgroundColor,
                zIndex: style.zIndex,
            };
        });

        expect(menuStyles.opacity).toBe('1');
        expect(menuStyles.backgroundColor).not.toBe('rgba(0, 0, 0, 0)');
        expect(Number(menuStyles.zIndex)).toBeGreaterThanOrEqual(50);

        await page.screenshot({ path: shot('language-switcher-id-390.png') });
    });
});

test.describe('issue 669 remaining reports and products (locale id)', () => {
    test('trial balance detailed headers and account types are Indonesian', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        await setViewport(page, 1440, 900);
        await login(page, undefined, undefined, { requireDashboard: false });

        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/trial-balance-detailed') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/reports/trial-balance-detailed');
        await responsePromise;

        await expect(page.locator('table tbody tr').first()).toBeVisible({
            timeout: 15000,
        });

        const headerText = await page.locator('thead').innerText();
        for (const label of [
            'Kode Akun',
            'Nama Akun',
            'Jenis',
            'Saldo Awal',
            'Saldo Akhir',
            'Saldo Debit',
            'Saldo Kredit',
        ]) {
            expect(headerText).toContain(label);
        }

        await expect(page.locator('tbody')).toContainText(
            /Aset|Liabilitas|Ekuitas|Pendapatan|Beban/,
        );

        await page.screenshot({
            path: shot('trial-balance-detailed-id-1440.png'),
        });
    });

    test('customer statement shows Indonesian status badges', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        await setViewport(page, 1440, 900);
        await login(page, undefined, undefined, { requireDashboard: false });

        // Tanpa `customer_id`, halaman memakai pelanggan dengan faktur terbuka
        // terbanyak (`GetReportDefaultFiltersAction::preferredCustomer()`) yang
        // bergeser bila spec lain (mis. credit-notes) menambah faktur `sent`.
        // Pin pelanggan seed yang punya faktur `partially_paid` dan `overdue`,
        // beserta rentang tanggal fakturnya agar tidak terpotong periode default.
        const statementFilters =
            await findCustomerWithPartiallyPaidAndOverdue(page);
        const statementUrl = statementFilters
            ? `/reports/customer-statement?customer_id=${statementFilters.customerId}&start_date=${statementFilters.startDate}&end_date=${statementFilters.endDate}&per_page=100`
            : '/reports/customer-statement';

        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/customer-statement') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto(statementUrl);
        await responsePromise;

        await expect(page.locator('table tbody tr').first()).toBeVisible({
            timeout: 15000,
        });
        await expect(page.locator('tbody')).toContainText('Dibayar Sebagian');
        await expect(page.locator('tbody')).toContainText('Jatuh Tempo');

        await page.screenshot({
            path: shot('customer-statement-badges-id-1440.png'),
        });
    });

    test('products show Indonesian active badge', async ({ page }) => {
        await useIndonesianLocale(page);
        await setViewport(page, 1440, 900);
        await login(page, undefined, undefined, { requireDashboard: false });

        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/products') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/products');
        await responsePromise;

        await expect(page.locator('table tbody tr').first()).toBeVisible({
            timeout: 15000,
        });
        await expect(page.locator('tbody')).toContainText('Aktif');

        await page.screenshot({
            path: shot('products-active-badge-id-1440.png'),
        });
    });

    test('report configuration list and section type options are Indonesian', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        await setViewport(page, 1440, 900);
        await login(page, undefined, undefined, { requireDashboard: false });

        const responsePromise = page.waitForResponse(
            (r) =>
                r.url().includes('/api/report-configurations') &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );

        await page.goto('/report-configurations');
        await responsePromise;

        await expect(page.locator('table tbody tr').first()).toBeVisible({
            timeout: 15000,
        });

        const headerText = await page.locator('thead').innerText();
        for (const label of [
            'Nama',
            'Kode',
            'Jenis Laporan',
            'Bagian',
            'Status',
            'Dibuat Pada',
        ]) {
            expect(headerText).toContain(label);
        }

        await page.screenshot({
            path: shot('report-configurations-list-id-1440.png'),
        });

        const row = page.locator('tbody tr').first();
        await row.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: /^Edit$/ }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible({ timeout: 15000 });

        const firstSectionRow = dialog.locator('tbody tr').first();
        await firstSectionRow
            .locator('button[role="combobox"]')
            .first()
            .click();

        await expect(
            page.getByRole('option', { name: 'Judul', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('option', { name: 'Subtotal', exact: true }),
        ).toBeVisible();

        await page.screenshot({
            path: shot('report-configurations-type-options-id-1440.png'),
        });
    });
});
