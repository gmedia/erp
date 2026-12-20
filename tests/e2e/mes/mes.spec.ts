import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

/**
 * E2E Shop-Floor Tablet MES (/mes, T9B-PR8/#1688, demo data #1698).
 *
 * Memverifikasi antrean order dan sesi demo hasil seeder, stasiun operator
 * 1-tap, pindai GS1-128 dengan lot batch realistis, ukuran sentuh tombol
 * utama, serta nol overflow horizontal pada desktop 1440x900, tablet 768x1024,
 * dan ponsel 390x844 tanpa error konsol/halaman.
 */

const PAGE_PATH = '/mes';
const GS1_SCAN = '(01)08991234567891(17)270200(10)LOT-BUSA-2612(30)24';
const SEEDED_ORDER_NUMBERS = ['PRD-2026-0002', 'PRD-2026-0009'] as const;
const PRIMARY_ACTION_TEST_IDS = [
    'mes-gs1-scan-button',
    'mes-pause-button',
    'mes-good-output-button',
    'mes-scrap-button',
    'mes-complete-operation-button',
    'mes-finalize-order-button',
] as const;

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

async function expectSeededQueueAndSession(page: Page): Promise<void> {
    const queueList = page.getByTestId('mes-queue-list');

    for (const orderNumber of SEEDED_ORDER_NUMBERS) {
        await expect(queueList).toContainText(orderNumber);
    }

    const selectableOrder = queueList
        .locator(
            'tr:visible, [data-slot="card"]:not([data-testid="mes-queue-list"]):visible',
        )
        .filter({ hasText: 'PRD-2026-0002' });

    await expect(selectableOrder).toBeVisible();
    await selectableOrder.getByRole('button').click();

    await expect(page.getByTestId('mes-operator-station')).toContainText(
        'PRD-2026-0002',
    );

    const sessionSummary = page.getByTestId('mes-session-summary');
    await expect(sessionSummary).toBeVisible();
    await expect(sessionSummary).toContainText('Active');

    await expect(page.getByTestId('mes-event-timeline')).toContainText(
        'LOT-BUSA-2612',
    );
    await expect(page.getByTestId('mes-event-row').first()).toBeVisible();
}

async function expectPrimaryTouchSizing(page: Page): Promise<void> {
    for (const testId of PRIMARY_ACTION_TEST_IDS) {
        const button = page.getByTestId(testId);
        await expect(button, `${testId} is visible`).toBeVisible();
        const buttonBox = await button.boundingBox();

        expect(
            buttonBox?.height ?? 0,
            `${testId} height is at least 56px`,
        ).toBeGreaterThanOrEqual(56);
    }
}

async function expectGs1Preview(page: Page): Promise<void> {
    const scanInput = page.getByTestId('mes-gs1-scan-input');
    await scanInput.fill(GS1_SCAN);
    await expect(page.getByTestId('mes-gs1-preview')).toBeVisible();
    await expect(page.getByTestId('mes-gs1-validity')).toContainText(
        'GS1-128 valid',
    );
    await expect(page.getByTestId('mes-gs1-gtin')).toContainText(
        '08991234567891',
    );
    await expect(page.getByTestId('mes-gs1-lot')).toContainText(
        'LOT-BUSA-2612',
    );
    await expect(page.getByTestId('mes-gs1-expiry')).toContainText(
        '28/02/2027',
    );
    await expect(page.getByTestId('mes-gs1-quantity')).toContainText('24');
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

test.describe('Shop-Floor MES demo queue and station', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'en'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const viewport of VIEWPORTS) {
        test(`renders seeded queue, session, GS1-128 scan, and touch actions at ${viewport.name}`, async ({
            page,
        }) => {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            const consoleErrors = collectConsoleErrors(page);

            await openMes(page);
            await expectSeededQueueAndSession(page);
            await expectPrimaryTouchSizing(page);
            await expectNoHorizontalOverflow(page, viewport.name);

            await expectGs1Preview(page);
            await expectNoHorizontalOverflow(page, viewport.name);

            expect(consoleErrors, consoleErrors.join('\n')).toEqual([]);
        });
    }
});
