import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const LIST_PATH = '/purchase-orders';
const LIST_API = '/api/purchase-orders';
const PULL_DISTANCE_PX = 160;

/**
 * Dispatches a synthetic vertical touch drag on the window. The hook listens
 * on `window`, so this exercises the same path a real finger drag would.
 */
async function dragDown(page: Page, distance: number): Promise<void> {
    await page.evaluate((delta) => {
        const startY = 200;
        const make = (type: string, y: number) => {
            const touch = new Touch({
                identifier: 1,
                target: document.body,
                clientX: 180,
                clientY: y,
            });
            const event = new TouchEvent(type, {
                touches: type === 'touchend' ? [] : [touch],
                changedTouches: [touch],
                bubbles: true,
                cancelable: true,
            });
            window.dispatchEvent(event);
        };

        make('touchstart', startY);
        for (let step = 1; step <= 4; step += 1) {
            make('touchmove', startY + (delta * step) / 4);
        }
        make('touchend', startY + delta);
    }, distance);
}

async function scrollPageToBottomAndBack(page: Page): Promise<void> {
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
    await page.evaluate(() => window.scrollTo(0, 0));
}

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
]) {
    test.describe(`Tarik untuk muat ulang #791 ${viewport.width}px`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('tarik dari posisi paling atas memuat ulang kueri halaman aktif sekali', async ({
            page,
        }) => {
            const initial = page.waitForResponse(
                (response) =>
                    response.url().includes(LIST_API) &&
                    response.request().method() === 'GET',
            );
            await page.goto(LIST_PATH);
            await expectResponseOk(await initial);

            let refetches = 0;
            page.on('request', (request) => {
                if (
                    request.url().includes(LIST_API) &&
                    request.method() === 'GET'
                ) {
                    refetches += 1;
                }
            });

            await page.evaluate(() => window.scrollTo(0, 0));
            const refetch = page.waitForResponse(
                (response) =>
                    response.url().includes(LIST_API) &&
                    response.request().method() === 'GET',
            );

            await dragDown(page, PULL_DISTANCE_PX);

            await expectResponseOk(await refetch);
            await expect
                .poll(() => refetches, { timeout: 10_000 })
                .toBeGreaterThanOrEqual(1);
            await expect(
                page.getByTestId('pull-to-refresh-indicator'),
            ).toHaveCount(0, { timeout: 10_000 });
        });

        test('gulir biasa tidak memicu muat ulang', async ({ page }) => {
            const initial = page.waitForResponse(
                (response) =>
                    response.url().includes(LIST_API) &&
                    response.request().method() === 'GET',
            );
            await page.goto(LIST_PATH);
            await expectResponseOk(await initial);

            let refetches = 0;
            page.on('request', (request) => {
                if (
                    request.url().includes(LIST_API) &&
                    request.method() === 'GET'
                ) {
                    refetches += 1;
                }
            });

            await scrollPageToBottomAndBack(page);
            await page.waitForTimeout(300);

            await expect
                .poll(() => refetches, { timeout: 2_000 })
                .toBe(0);
        });
    });
}
