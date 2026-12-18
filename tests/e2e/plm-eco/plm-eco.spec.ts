import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * E2E PLM Engineering Change Orders UI (T9B-PR6/#1687, demo data #1698).
 *
 * Memverifikasi baris ECO hasil seeder tampil di tabel, dialog detail/diff
 * dan dialog pembuatan terbuka bersih, tanpa overflow horizontal pada ponsel
 * 390x844, serta tanpa error konsol/halaman pada desktop 1440x900 dan mobile.
 */

const PAGE_URL = '/plm-eco';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const SEEDED_ECO_NUMBERS = [
    'ECO-2026-0001',
    'ECO-2026-0002',
    'ECO-2026-0003',
    'ECO-2026-0004',
] as const;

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
    const listResponse = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            url.pathname === '/api/plm-eco' &&
            response.request().method() === 'GET' &&
            url.searchParams.get('per_page') === '15'
        );
    });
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

async function expectSeededRows(page: Page): Promise<void> {
    const table = page.getByTestId('plm-eco-table');

    for (const ecoNumber of SEEDED_ECO_NUMBERS) {
        await expect(table).toContainText(ecoNumber);
    }
}

async function openDetailDiffDialog(page: Page): Promise<void> {
    const table = page.getByTestId('plm-eco-table');
    const row = table.locator('tbody tr', { hasText: 'ECO-2026-0002' }).first();
    await expect(row).toBeVisible();
    await row.locator('[data-testid^="plm-eco-actions-"]').click();

    const detailResponse = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            /^\/api\/plm-eco\/[^/]+$/.test(url.pathname) &&
            response.request().method() === 'GET'
        );
    });
    const bomsResponse = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            url.pathname === '/api/boms' &&
            response.request().method() === 'GET'
        );
    });

    await page.getByRole('menuitem', { name: 'View / Diff' }).click();
    expect((await detailResponse).status()).toBe(200);
    expect((await bomsResponse).status()).toBe(200);

    const dialog = page.getByTestId('plm-eco-detail-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('ECO-2026-0002');
    await expect(dialog).toContainText(
        'Penambahan Baut Penguat Dudukan Kursi Kerja',
    );

    await dialog.getByRole('tab', { name: 'BOM Diff' }).click();
    await expect(dialog).toContainText('Added: 1');
    await expect(dialog).toContainText('Unchanged: 3');

    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
}

async function toggleCreateDialog(page: Page): Promise<void> {
    await page.getByTestId('plm-eco-create-button').click();
    const dialog = page.getByTestId('plm-eco-create-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('plm-eco-eco-number')).toBeVisible();
    await expect(dialog.getByTestId('plm-eco-bom-header')).toBeVisible();
    await expect(dialog.getByTestId('plm-eco-submit-button')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
}

async function expectNoHorizontalOverflow(
    page: Page,
    viewportName: string,
): Promise<void> {
    const fits = await page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth + 1,
    );
    expect(fits, `no horizontal overflow at ${viewportName}`).toBe(true);
}

test.describe('PLM Engineering Change Orders desktop 1440x900', () => {
    test.use({ viewport: DESKTOP });

    test('renders seeded ECO rows, opens detail/diff dialog, and toggles create dialog without console errors', async ({
        page,
    }) => {
        const errors = await preparePage(page);
        await openPlmEco(page);
        await expectSeededRows(page);
        await expectNoHorizontalOverflow(page, '1440x900');
        await openDetailDiffDialog(page);
        await toggleCreateDialog(page);
        expect(errors, errors.join('\n')).toEqual([]);
    });
});

test.describe('PLM Engineering Change Orders mobile 390x844', () => {
    test.use({ viewport: MOBILE });

    test('renders seeded ECO rows, opens detail/diff dialog, and toggles create dialog with zero horizontal overflow', async ({
        page,
    }) => {
        const errors = await preparePage(page);
        await openPlmEco(page);
        await expectSeededRows(page);
        await expectNoHorizontalOverflow(page, '390x844');
        await openDetailDiffDialog(page);
        await expectNoHorizontalOverflow(page, '390x844');
        await toggleCreateDialog(page);
        await expectNoHorizontalOverflow(page, '390x844');
        expect(errors, errors.join('\n')).toEqual([]);
    });
});
