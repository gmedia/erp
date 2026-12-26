import { _android as android, expect, test, type Page } from '@playwright/test';
import {
    APP_PKG,
    currentPage,
    launchApp,
    loginInWebView,
    type AppSession,
} from './android-helpers';

/**
 * E2E Android untuk perbaikan UI mobile rilis v3.9.2 di dalam WebView APK asli:
 * - halaman /assistant pada layar ponsel (toolbar mobile, Sheet riwayat, touch target >= 44px,
 *   tanpa overflow horizontal halaman)
 * - empat laporan keuangan (balance-sheet, income-statement, cash-flow, comparative)
 *   pada breakpoint mobile (trigger tahun & tombol filter >= 44px, Sheet filter,
 *   tanpa overflow horizontal halaman)
 */

type Device = Parameters<typeof launchApp>[0];

async function launchIndonesian(device: Device): Promise<AppSession> {
    const session = await launchApp(device);
    await (
        await currentPage(session)
    ).evaluate(() => localStorage.setItem('app_locale', 'id'));

    return session;
}

async function gotoUntilTestId(
    session: AppSession,
    path: string,
    testId: string,
): Promise<Page> {
    await expect
        .poll(
            async () => {
                const navPage = await currentPage(session);
                await navPage
                    .evaluate((target) => {
                        window.history.pushState({}, '', target);
                        window.dispatchEvent(new PopStateEvent('popstate'));
                    }, path)
                    .catch(() => null);

                return navPage
                    .getByTestId(testId)
                    .isVisible()
                    .catch(() => false);
            },
            { timeout: 90000 },
        )
        .toBe(true);

    const page = await currentPage(session);
    await page.waitForLoadState('networkidle').catch(() => null);
    await page
        .evaluate(
            () =>
                new Promise<void>((resolve) => {
                    requestAnimationFrame(() =>
                        requestAnimationFrame(() => resolve()),
                    );
                }),
        )
        .catch(() => null);
    await page.waitForTimeout(1200);

    return page;
}

async function readLayoutMetrics(page: Page): Promise<{
    innerWidth: number;
    docScrollWidth: number;
    bodyScrollWidth: number;
}> {
    return page.evaluate(() => ({
        innerWidth: window.innerWidth,
        docScrollWidth: document.documentElement.scrollWidth,
        bodyScrollWidth: document.body ? document.body.scrollWidth : 0,
    }));
}

test.describe.configure({ mode: 'serial', timeout: 300000 });

test('APK WebView: /assistant mobile tanpa overflow dan Sheet riwayat berfungsi', async () => {
    test.setTimeout(300000);
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const session = await launchIndonesian(device);
    try {
        await loginInWebView(session);
        const page = await gotoUntilTestId(
            session,
            '/assistant',
            'assistant-mobile-toolbar',
        );

        const metrics = await readLayoutMetrics(page);
        expect(
            metrics.innerWidth,
            'APK harus memakai lebar viewport ponsel',
        ).toBeLessThan(768);
        expect(metrics.docScrollWidth).toBeLessThanOrEqual(
            metrics.innerWidth + 2,
        );
        expect(metrics.bodyScrollWidth).toBeLessThanOrEqual(
            metrics.innerWidth + 2,
        );

        const historyButton = page.getByTestId('assistant-mobile-history');
        await expect(historyButton).toBeVisible({ timeout: 30000 });
        const historyBox = await historyButton.boundingBox();
        expect(historyBox).not.toBeNull();
        expect(historyBox!.height).toBeGreaterThanOrEqual(44);

        await historyButton.click();
        const sheet = page.getByTestId('assistant-mobile-history-sheet');
        await expect(sheet).toBeVisible({ timeout: 30000 });

        const sheetMetrics = await readLayoutMetrics(page);
        expect(sheetMetrics.docScrollWidth).toBeLessThanOrEqual(
            sheetMetrics.innerWidth + 2,
        );

        await page.keyboard.press('Escape');
        await expect(sheet).toBeHidden({ timeout: 30000 });
        await expect(page.getByTestId('assistant-chat-input')).toBeVisible({
            timeout: 30000,
        });

        console.log(
            'APK_ASSISTANT_MOBILE_METRICS ' +
                JSON.stringify({
                    ...metrics,
                    historyButtonHeight: Math.round(historyBox!.height),
                    sheetOpenedAndClosed: true,
                }),
        );
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});

test('APK WebView: empat laporan keuangan mobile tanpa overflow dan touch target >= 44px', async () => {
    test.setTimeout(300000);
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const session = await launchIndonesian(device);
    try {
        await loginInWebView(session);
        const slugs = [
            'balance-sheet',
            'income-statement',
            'cash-flow',
            'comparative',
        ];
        const results: Record<string, unknown>[] = [];

        for (const slug of slugs) {
            const page = await gotoUntilTestId(
                session,
                `/reports/${slug}`,
                'financial-mobile-year-trigger',
            );

            const yearTrigger = page.getByTestId(
                'financial-mobile-year-trigger',
            );
            const yearBox = await yearTrigger.boundingBox();
            expect(yearBox).not.toBeNull();
            expect(yearBox!.height).toBeGreaterThanOrEqual(44);
            const ariaLabel = await yearTrigger.getAttribute('aria-label');
            expect(ariaLabel).toBeTruthy();

            const metrics = await readLayoutMetrics(page);
            expect(metrics.innerWidth).toBeLessThan(768);
            expect(metrics.docScrollWidth).toBeLessThanOrEqual(
                metrics.innerWidth + 2,
            );
            expect(metrics.bodyScrollWidth).toBeLessThanOrEqual(
                metrics.innerWidth + 2,
            );

            const filterButton = page.getByTestId(
                'financial-mobile-filter-button',
            );
            await expect(filterButton).toBeVisible({ timeout: 30000 });
            const filterBox = await filterButton.boundingBox();
            expect(filterBox).not.toBeNull();
            expect(filterBox!.height).toBeGreaterThanOrEqual(44);

            let filterSheetChecked = false;
            if (slug === 'balance-sheet') {
                await filterButton.click();
                const filterSheet = page.getByTestId(
                    'financial-mobile-filter-sheet',
                );
                await expect(filterSheet).toBeVisible({ timeout: 30000 });
                await page.keyboard.press('Escape');
                await expect(filterSheet).toBeHidden({ timeout: 30000 });
                await expect(yearTrigger).toBeVisible();
                filterSheetChecked = true;
            }

            results.push({
                slug,
                ...metrics,
                yearTriggerHeight: Math.round(yearBox!.height),
                filterButtonHeight: Math.round(filterBox!.height),
                filterSheetChecked,
            });
        }

        console.log('APK_REPORTS_MOBILE_METRICS ' + JSON.stringify(results));
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});
