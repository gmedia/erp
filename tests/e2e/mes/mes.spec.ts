import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

/**
 * Smoke E2E Shop-Floor Tablet MES (/mes, T9B-PR8, #1688).
 *
 * Memverifikasi antrean, stasiun operator 1-tap, pindai GS1-128, dan nol overflow
 * horizontal pada desktop 1440x900, tablet 768x1024, serta ponsel 390x844.
 */

const PAGE_PATH = '/mes';
const GS1_SAMPLE = '(01)08991234567891(17)270200(10)LOT-26A(30)5';

const VIEWPORTS = [
    { name: 'desktop', width: 1440, height: 900 },
    { name: 'tablet', width: 768, height: 1024 },
    { name: 'mobile', width: 390, height: 844 },
] as const;

function collectConsoleErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (error) => errors.push(`pageerror: ${error}`));
    page.on('console', (message) => {
        if (message.type() === 'error') {
            errors.push(`console: ${message.text()}`);
        }
    });

    return errors;
}

async function openMes(page: Page): Promise<void> {
    const indexResponsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            url.pathname === '/api/mes' && response.request().method() === 'GET'
        );
    });

    await page.goto(PAGE_PATH);
    const indexResponse = await indexResponsePromise;

    expect(indexResponse.status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'Shop-Floor MES' }),
    ).toBeVisible();
    await expect(page.getByTestId('mes-gs1-scan-input')).toBeVisible();
    await expect(page.getByTestId('mes-queue-list')).toBeVisible();
    await expect(page.getByTestId('mes-operator-station')).toBeVisible();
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

test.describe('Shop-Floor MES smoke', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'en'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const viewport of VIEWPORTS) {
        test(`renders 1-tap station and GS1-128 scan bar at ${viewport.name}`, async ({
            page,
        }) => {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            const consoleErrors = collectConsoleErrors(page);

            await openMes(page);
            await expectNoHorizontalOverflow(page, viewport.name);

            const scanInput = page.getByTestId('mes-gs1-scan-input');
            await scanInput.fill(GS1_SAMPLE);
            await expect(page.getByTestId('mes-gs1-preview')).toBeVisible();
            await expect(page.getByTestId('mes-gs1-validity')).toContainText(
                'GS1-128 valid',
            );
            await expect(page.getByTestId('mes-gs1-gtin')).toContainText(
                '08991234567891',
            );
            await expect(page.getByTestId('mes-gs1-lot')).toContainText(
                'LOT-26A',
            );
            await expect(page.getByTestId('mes-gs1-expiry')).toContainText(
                '2027-02-28',
            );
            await expect(page.getByTestId('mes-gs1-quantity')).toContainText(
                '5',
            );

            const scanButton = page.getByTestId('mes-gs1-scan-button');
            await expect(scanButton).toBeVisible();
            const buttonBox = await scanButton.boundingBox();
            expect(
                buttonBox?.height ?? 0,
                'primary operator button height is at least 56px',
            ).toBeGreaterThanOrEqual(56);

            await expectNoHorizontalOverflow(page, viewport.name);
            expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
        });
    }
});
