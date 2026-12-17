import { expect, test, type Page, type Route } from '@playwright/test';
import { login } from '../helpers';

const DOWNLOAD_PAGE_URL = 'https://example.com/mobile-app';

interface MobileReleaseFixture {
    version_name: string;
    version_code: number;
    min_supported_version_code: number;
    download_page_url: string;
}

const OPTIONAL_UPDATE_RELEASE: MobileReleaseFixture = {
    version_name: '2.0.0',
    version_code: 101,
    min_supported_version_code: 1,
    download_page_url: DOWNLOAD_PAGE_URL,
};

interface NativeTestWindow extends Window {
    __ERP_MOBILE_UPDATE_E2E__?: { forceNative: boolean; versionCode: number };
    __OPENED_URLS__?: Array<{ url: string; target: string }>;
}

async function prepareNativeApp(
    page: Page,
    versionCode: number,
): Promise<void> {
    await page.addInitScript(
        ({ installedVersionCode }) => {
            const testWindow = window as NativeTestWindow;

            testWindow.__ERP_MOBILE_UPDATE_E2E__ = {
                forceNative: true,
                versionCode: installedVersionCode,
            };
            testWindow.__OPENED_URLS__ = [];

            localStorage.setItem('app_locale', 'id');
            localStorage.setItem('appearance', 'light');

            window.open = ((url?: string | URL, target?: string) => {
                testWindow.__OPENED_URLS__?.push({
                    url: String(url ?? ''),
                    target: target ?? '',
                });

                return null;
            }) as typeof window.open;
        },
        { installedVersionCode: versionCode },
    );
}

async function fulfillRelease(
    route: Route,
    release: MobileReleaseFixture,
): Promise<void> {
    await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: release }),
    });
}

async function mockLatestRelease(
    page: Page,
    release: MobileReleaseFixture,
): Promise<{ calls: () => number }> {
    let requestCount = 0;

    await page.route('**/api/mobile-app/latest', async (route) => {
        requestCount += 1;

        await fulfillRelease(route, release);
    });

    return { calls: () => requestCount };
}

test.describe('Mobile update prompt', () => {
    test.use({ viewport: { width: 390, height: 844 }, colorScheme: 'light' });

    test('web build does not request the latest release', async ({ page }) => {
        const latest = await mockLatestRelease(page, {
            version_name: '2.0.0',
            version_code: 200,
            min_supported_version_code: 1,
            download_page_url: DOWNLOAD_PAGE_URL,
        });

        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
            localStorage.setItem('appearance', 'light');
        });

        await login(page);
        await page.goto('/dashboard');
        await page.waitForTimeout(1000);

        expect(latest.calls()).toBe(0);
        await expect(page.getByTestId('mobile-update-banner')).toHaveCount(0);
        await expect(
            page.getByTestId('mobile-update-mandatory-dialog'),
        ).toHaveCount(0);
    });

    test('native app stays quiet when the installed version is current', async ({
        page,
    }) => {
        await prepareNativeApp(page, 100);
        const latest = await mockLatestRelease(page, {
            version_name: '2.0.0',
            version_code: 100,
            min_supported_version_code: 1,
            download_page_url: DOWNLOAD_PAGE_URL,
        });

        await login(page);

        await expect.poll(latest.calls).toBe(1);
        await expect(page.getByTestId('mobile-update-banner')).toHaveCount(0);
        await expect(
            page.getByTestId('mobile-update-mandatory-dialog'),
        ).toHaveCount(0);
    });

    test('native app shows a dismissible banner for an optional update', async ({
        page,
    }) => {
        await prepareNativeApp(page, 100);
        await mockLatestRelease(page, {
            version_name: '2.0.0',
            version_code: 101,
            min_supported_version_code: 1,
            download_page_url: DOWNLOAD_PAGE_URL,
        });

        await login(page);

        const banner = page.getByTestId('mobile-update-banner');
        await expect(banner).toBeVisible();
        await expect(
            banner.getByText('Versi baru 2.0.0 tersedia'),
        ).toBeVisible();

        const dismissBox = await page
            .getByTestId('mobile-update-banner-dismiss')
            .boundingBox();
        expect(dismissBox?.width ?? 0).toBeGreaterThanOrEqual(44);
        expect(dismissBox?.height ?? 0).toBeGreaterThanOrEqual(44);

        await page.getByTestId('mobile-update-banner-action').click();
        await expect
            .poll(() =>
                page.evaluate(
                    () => (window as NativeTestWindow).__OPENED_URLS__ ?? [],
                ),
            )
            .toEqual([{ url: DOWNLOAD_PAGE_URL, target: '_system' }]);

        await page.getByTestId('mobile-update-banner-dismiss').click();
        await expect(banner).toHaveCount(0);
        await expect(
            page.getByTestId('mobile-update-mandatory-dialog'),
        ).toHaveCount(0);
    });

    test('native app blocks the user with a mandatory update dialog', async ({
        page,
    }) => {
        await prepareNativeApp(page, 100);
        await mockLatestRelease(page, {
            version_name: '3.0.0',
            version_code: 300,
            min_supported_version_code: 200,
            download_page_url: DOWNLOAD_PAGE_URL,
        });

        await login(page);

        const dialog = page.getByTestId('mobile-update-mandatory-dialog');
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByText('Versi aplikasi ini tidak lagi didukung.'),
        ).toBeVisible();
        await expect(page.getByTestId('mobile-update-banner')).toHaveCount(0);

        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();

        await page.mouse.click(4, 4);
        await expect(dialog).toBeVisible();

        await page.getByTestId('mobile-update-mandatory-action').click();
        await expect
            .poll(() =>
                page.evaluate(
                    () => (window as NativeTestWindow).__OPENED_URLS__ ?? [],
                ),
            )
            .toEqual([{ url: DOWNLOAD_PAGE_URL, target: '_system' }]);
        await expect(dialog).toBeVisible();
    });

    test('native app retries the release check after an aborted request', async ({
        page,
    }) => {
        // Log in as a web build first so only the dashboard loads below run the check.
        await login(page);
        await prepareNativeApp(page, 100);

        let requestCount = 0;

        await page.route('**/api/mobile-app/latest', async (route) => {
            requestCount += 1;

            if (requestCount === 1) {
                // Same outcome as a navigation cancelling the in-flight request.
                await route.abort('aborted');

                return;
            }

            await fulfillRelease(route, OPTIONAL_UPDATE_RELEASE);
        });

        await page.goto('/dashboard');
        await expect.poll(() => requestCount).toBe(1);

        await page.reload();

        await expect(page.getByTestId('mobile-update-banner')).toBeVisible();
        expect(requestCount).toBe(2);
    });

    test('native app sends a single release request while a check is pending', async ({
        page,
    }) => {
        await login(page);
        await prepareNativeApp(page, 100);

        let requestCount = 0;
        let respond: () => void = () => undefined;
        const responseGate = new Promise<void>((resolve) => {
            respond = resolve;
        });

        await page.route('**/api/mobile-app/latest', async (route) => {
            requestCount += 1;

            await responseGate;
            await fulfillRelease(route, OPTIONAL_UPDATE_RELEASE);
        });

        await page.goto('/dashboard');
        await expect.poll(() => requestCount).toBe(1);

        // The app returns to the foreground while the first check is pending.
        await page.evaluate(async () => {
            for (let index = 0; index < 3; index += 1) {
                document.dispatchEvent(new Event('visibilitychange'));
            }

            await new Promise((resolve) => setTimeout(resolve, 100));
        });
        respond();

        await expect(page.getByTestId('mobile-update-banner')).toBeVisible();
        expect(requestCount).toBe(1);
    });
});
