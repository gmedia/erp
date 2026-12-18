import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * Smoke E2E PLM Engineering Change Orders UI (T9B-PR6, #1687).
 *
 * Memverifikasi halaman `/plm-eco` memuat daftar ECO, kartu KPI, tabel, dan
 * dialog pembuatan pada desktop 1440x900 serta mobile 390x844 tanpa overflow
 * horizontal dan tanpa error konsol/halaman.
 */

const PAGE_URL = '/plm-eco';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

function trackErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(`console: ${message.text()}`);
        }
    });

    return errors;
}

async function preparePage(page: Page): Promise<string[]> {
    const errors = trackErrors(page);
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });

    return errors;
}

async function openPlmEco(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/plm-eco' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await listResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', {
            level: 1,
            name: 'Engineering Change Orders',
        }),
    ).toBeVisible();
    await expect(page.getByTestId('plm-eco-kpi-grid')).toBeVisible();
    await expect(page.getByTestId('plm-eco-table')).toBeVisible();
}

async function toggleCreateDialog(page: Page): Promise<void> {
    await page.getByTestId('plm-eco-create-button').click();
    const dialog = page.getByTestId('plm-eco-create-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('plm-eco-submit-button')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const fits = await page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth + 1,
    );
    expect(fits, 'no horizontal overflow at 390x844').toBe(true);
}

test.describe('PLM Engineering Change Orders desktop 1440x900', () => {
    test.use({ viewport: DESKTOP });

    test('loads ECO list, KPI cards, and create dialog without console errors', async ({
        page,
    }) => {
        const errors = await preparePage(page);
        await openPlmEco(page);
        await toggleCreateDialog(page);
        expect(errors, errors.join('\n')).toEqual([]);
    });
});

test.describe('PLM Engineering Change Orders mobile 390x844', () => {
    test.use({ viewport: MOBILE });

    test('loads ECO list with zero horizontal overflow and toggles create dialog', async ({
        page,
    }) => {
        const errors = await preparePage(page);
        await openPlmEco(page);
        await expectNoHorizontalOverflow(page);
        await toggleCreateDialog(page);
        await expectNoHorizontalOverflow(page);
        expect(errors, errors.join('\n')).toEqual([]);
    });
});
