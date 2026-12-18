import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * Smoke E2E Finite Capacity Scheduling UI (/finite-crp, T9B-PR2, #1680).
 *
 * Memverifikasi halaman memuat daftar run tanpa error konsol, tombol simulasi
 * tersedia, tabel run tampil, dan dialog simulasi dapat dibuka pada viewport
 * desktop maupun mobile.
 */

const PAGE_PATH = '/finite-crp';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

function collectErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() !== 'error') return;

        const text = message.text();

        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('the server responded with a status of 422')) return;
        if (text.includes('AxiosError')) return;
        if (text.includes('Download the React DevTools')) return;

        errors.push(`console: ${text}`);
    });

    return errors;
}

async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openFiniteCrp(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/finite-crp' &&
            response.request().method() === 'GET',
    );

    await page.goto(PAGE_PATH);

    expect((await listResponse).status()).toBe(200);

    await expect(
        page.getByRole('heading', {
            level: 1,
            name: 'Finite Capacity Scheduling',
        }),
    ).toBeVisible();
    await expect(page.getByTestId('finite-crp-simulate-button')).toBeVisible();
    await expect(page.getByTestId('finite-crp-runs-table')).toBeVisible();
}

for (const [label, viewport] of [
    ['desktop', DESKTOP],
    ['mobile', MOBILE],
] as const) {
    test.describe(`Finite CRP ${label} ${viewport.width}x${viewport.height}`, () => {
        test.use({ viewport, colorScheme: 'light' });

        test('loads /finite-crp cleanly with simulate button and runs table', async ({
            page,
        }) => {
            const errors = collectErrors(page);

            await preparePage(page);
            await openFiniteCrp(page);

            await expect(
                page.getByTestId('finite-crp-kpi-total-runs'),
            ).toBeVisible();
            await expect(
                page.getByTestId('finite-crp-kpi-latest-status'),
            ).toBeVisible();
            await expect(
                page.getByTestId('finite-crp-kpi-work-centers'),
            ).toBeVisible();
            await expect(
                page.getByTestId('finite-crp-kpi-max-utilization'),
            ).toBeVisible();

            const table = page.getByTestId('finite-crp-runs-table');
            await expect(table).toBeVisible();
            await expect(
                table.getByRole('columnheader', { name: 'Run', exact: true }),
            ).toBeVisible();

            if (viewport.width === MOBILE.width) {
                const fits = await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth <=
                        window.innerWidth + 1,
                );

                expect(fits, 'no horizontal overflow at 390x844').toBe(true);
            }

            await page.getByTestId('finite-crp-simulate-button').click();
            const dialog = page.getByRole('dialog');

            await expect(dialog).toBeVisible();
            await expect(
                dialog.getByRole('heading', {
                    name: 'Simulate Finite Schedule',
                }),
            ).toBeVisible();
            await expect(
                dialog.getByTestId('finite-crp-start-date'),
            ).toBeVisible();
            await expect(
                dialog.getByTestId('finite-crp-end-date'),
            ).toBeVisible();
            await expect(
                dialog.getByTestId('finite-crp-simulate-submit'),
            ).toBeVisible();

            await dialog
                .getByRole('button', { name: 'Cancel', exact: true })
                .click();
            await expect(dialog).toBeHidden();

            expect(errors, errors.join('\n')).toEqual([]);
        });
    });
}
