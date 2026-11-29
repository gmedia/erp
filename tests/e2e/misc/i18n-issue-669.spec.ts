import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

const LOCALE_KEY = 'app_locale';

const SOCIAL_POLICY = {
    socialLoginEnabled: true,
    passwordLoginEnabled: true,
    personalAccountsEnabled: false,
    providers: ['google', 'microsoft'],
};

const REGIONAL_INDICATOR = /[\u{1F1E6}-\u{1F1FF}]/u;

async function useIndonesianLocale(page: Page): Promise<void> {
    await page.addInitScript((key) => {
        localStorage.setItem(key, 'id');
    }, LOCALE_KEY);
}

test.describe('issue 669 login (locale id)', () => {
    test.use({ storageState: { cookies: [], origins: [] } });

    test('login page shows Indonesian social buttons, separator and password placeholder', async ({
        page,
    }) => {
        await page.route('**/api/social/policy', (route) =>
            route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify(SOCIAL_POLICY),
            }),
        );
        await useIndonesianLocale(page);
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/login', { waitUntil: 'domcontentloaded' });

        await expect(page.getByPlaceholder('Kata sandi')).toBeVisible({
            timeout: 15000,
        });
        await expect(
            page.getByRole('button', { name: 'Lanjutkan dengan Google' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Lanjutkan dengan Microsoft' }),
        ).toBeVisible();
        await expect(page.getByText('atau', { exact: true })).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Continue with Google' }),
        ).toHaveCount(0);

        await page.screenshot({
            path: '/tmp/opencode/x669-login-id-390.png',
        });
    });
});

test.describe('issue 669 admin settings (locale id)', () => {
    test('general settings renders Indonesian title, tabs, labels and save button', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        await page.setViewportSize({ width: 1440, height: 900 });
        await login(page);
        await page.goto('/admin-settings', { waitUntil: 'domcontentloaded' });

        await expect(
            page.getByRole('heading', { level: 1, name: 'Pengaturan Admin' }),
        ).toBeVisible({ timeout: 15000 });
        const settingsNav = page.locator('aside').filter({
            has: page.locator('a[href="/admin-settings?group=accounting"]'),
        });
        await expect(
            settingsNav.getByRole('link', { name: 'Umum', exact: true }),
        ).toBeVisible();
        await expect(
            settingsNav.getByRole('link', { name: 'Akuntansi', exact: true }),
        ).toBeVisible();
        await expect(
            settingsNav.getByRole('link', {
                name: 'Kesehatan Sistem',
                exact: true,
            }),
        ).toBeVisible();
        await expect(
            page.getByText('Nama Perusahaan', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Alamat Perusahaan', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Telepon Perusahaan', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Email Perusahaan', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Logo Perusahaan (SVG)', { exact: true }),
        ).toBeVisible();
        await expect(page.getByTestId('save-general-settings')).toHaveText(
            'Simpan',
        );

        await page.screenshot({
            path: '/tmp/opencode/x669-admin-settings-id-1440.png',
        });
    });
});

test.describe('issue 669 language switcher (locale id)', () => {
    test('language switcher renders font-independent SVG flags at mobile width', async ({
        page,
    }) => {
        await useIndonesianLocale(page);
        await page.setViewportSize({ width: 390, height: 844 });
        await login(page);

        await page.getByRole('button', { name: 'Toggle Sidebar' }).click();

        const switcher = page
            .getByRole('button', { name: /English|Indonesia/ })
            .first();
        await expect(switcher).toBeVisible({ timeout: 15000 });
        await expect(
            switcher.locator('[data-testid="locale-flag-id"]'),
        ).toBeVisible();

        const triggerText = await switcher.textContent();
        expect(REGIONAL_INDICATOR.test(triggerText ?? '')).toBe(false);

        await switcher.click();

        const menu = page.getByRole('menu');
        await expect(
            menu.locator('[data-testid="locale-flag-id"]'),
        ).toBeVisible();
        await expect(
            menu.locator('[data-testid="locale-flag-en"]'),
        ).toBeVisible();
        expect(REGIONAL_INDICATOR.test((await menu.textContent()) ?? '')).toBe(
            false,
        );

        await page.screenshot({
            path: '/tmp/opencode/x669-language-switcher-id-390.png',
        });
    });
});
