import { _android as android, expect, test, type Page } from '@playwright/test';
import {
    ADMIN_EMAIL,
    ADMIN_PASSWORD,
    APP_PKG,
    currentPage,
    launchApp,
    loginInWebView,
    type AppSession,
} from './android-helpers';

/**
 * E2E Android layout mobile v3.9.2 di WebView APK (`/assistant` dan 4 laporan keuangan).
 * Penting: seed awal memiliki Asisten nonaktif (toolbar chat tidak dirender bila off) dan
 * mode `guide_only` memakai panel panduan, sehingga beforeAll mengaktifkan mode `llm` lewat
 * API admin (tanpa mengirim pesan ke LLM) dan afterAll memulihkan setting awal.
 */

type Device = Parameters<typeof launchApp>[0];

const API_URL = process.env.E2E_ANDROID_API_URL ?? '';

interface AssistantSettingSnapshot {
    assistant_enabled: boolean;
    assistant_mode: string;
}

let previousAssistantSettings: AssistantSettingSnapshot | null = null;

function apiHeaders(token?: string): Record<string, string> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }
    return headers;
}

async function adminToken(): Promise<string> {
    const response = await fetch(`${API_URL}/api/login`, {
        method: 'POST',
        headers: {
            ...apiHeaders(),
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({
            email: ADMIN_EMAIL,
            password: ADMIN_PASSWORD,
            device_name: 'e2e-android-mobile-layout',
        }),
    });

    expect(response.status, 'login API admin gagal').toBe(200);
    const body = (await response.json()) as { token?: string };
    expect(body.token, 'token admin tidak diterima').toBeTruthy();
    return body.token!;
}

async function putAdminSettings(
    token: string,
    payload: Record<string, unknown>,
): Promise<void> {
    const response = await fetch(`${API_URL}/api/admin-settings`, {
        method: 'PUT',
        headers: {
            ...apiHeaders(token),
            'Content-Type': 'application/json',
        },
        body: JSON.stringify(payload),
    });

    expect(
        response.status,
        `update admin-settings gagal: ${response.status} ${await response.text()}`,
    ).toBe(200);
}

async function readAssistantSettings(
    token: string,
): Promise<AssistantSettingSnapshot> {
    const response = await fetch(`${API_URL}/api/admin-settings`, {
        method: 'GET',
        headers: apiHeaders(token),
    });
    expect(response.status, 'GET admin-settings gagal').toBe(200);

    const body = (await response.json()) as {
        settings?: Record<string, Record<string, unknown>>;
    };
    const groups = Object.values(body.settings ?? {});
    const group = groups.find(
        (g) =>
            g &&
            typeof g === 'object' &&
            'assistant_enabled' in g &&
            'assistant_mode' in g,
    ) as Record<string, unknown> | undefined;

    return {
        assistant_enabled: Boolean(group?.assistant_enabled),
        assistant_mode:
            typeof group?.assistant_mode === 'string' &&
            group.assistant_mode !== ''
                ? group.assistant_mode
                : 'off',
    };
}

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

test.beforeAll(async () => {
    const token = await adminToken();
    previousAssistantSettings = await readAssistantSettings(token);
    await putAdminSettings(token, {
        assistant_enabled: true,
        assistant_mode: 'llm',
    });

    const enabledNow = await readAssistantSettings(token);
    expect(enabledNow.assistant_enabled).toBe(true);
    expect(enabledNow.assistant_mode).toBe('llm');
});

test.afterAll(async () => {
    if (!previousAssistantSettings) {
        return;
    }
    try {
        const token = await adminToken();
        await putAdminSettings(token, { ...previousAssistantSettings });
    } catch (error) {
        console.warn(`Pemulihan setting asisten gagal: ${String(error)}`);
    }
});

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
