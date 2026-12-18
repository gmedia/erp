import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * Smoke E2E halaman PSAK 73 Leases (T9A-PR8, #1695).
 *
 * Memeriksa muat daftar kontrak, KPI, tabel, dialog buat, serta nol overflow
 * horizontal pada viewport ponsel dan nol error konsol/halaman.
 */

const PAGE_URL = '/leases';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

function collectErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() !== 'error') return;
        const text = message.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch')) {
            return;
        }
        if (text.includes('Download the React DevTools')) {
            return;
        }
        errors.push(`console: ${text}`);
    });

    return errors;
}

async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openLeases(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/leases' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await listResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'PSAK 73 Leases' }),
    ).toBeVisible();
    await expect(page.getByTestId('leases-kpi-grid')).toBeVisible();
    await expect(page.getByTestId('leases-table')).toBeVisible();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - window.innerWidth,
    );
    expect(overflow, 'no horizontal overflow at 390x844').toBeLessThanOrEqual(
        1,
    );
}

async function openAndCloseCreateDialog(page: Page): Promise<void> {
    await page.getByTestId('leases-create-button').click();
    const dialog = page.getByTestId('leases-create-dialog');
    await expect(dialog).toBeVisible();
    await dialog.getByTestId('leases-create-cancel').click();
    await expect(dialog).toBeHidden();
}

test.describe('PSAK 73 Leases desktop 1440x900', () => {
    test.use({ viewport: DESKTOP, colorScheme: 'light' });

    test('loads contracts, KPI grid, table, and create dialog without errors', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await preparePage(page);
        await openLeases(page);
        await openAndCloseCreateDialog(page);
        expect(errors).toEqual([]);
    });
});

test.describe('PSAK 73 Leases mobile 390x844', () => {
    test.use({ viewport: MOBILE, colorScheme: 'light' });

    test('fits viewport, loads table, and create dialog without errors', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await preparePage(page);
        await openLeases(page);
        await expectNoHorizontalOverflow(page);
        await openAndCloseCreateDialog(page);
        await expectNoHorizontalOverflow(page);
        expect(errors).toEqual([]);
    });
});
