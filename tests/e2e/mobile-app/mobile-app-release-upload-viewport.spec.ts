import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';
import { buildMinimalApk } from '../mobile-app-apk';

const VIEWPORTS = [
    { name: 'desktop', width: 1280, height: 800 },
    { name: 'ponsel', width: 390, height: 844 },
] as const;

function uniqueRelease(): { versionName: string; versionCode: number } {
    const stamp = Date.now();

    return {
        versionName: `8.8.${stamp.toString().slice(-6)}`,
        versionCode: Math.floor(stamp / 1000),
    };
}

async function openUploadDialog(page: Page) {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/mobile-app-releases' &&
            response.request().method() === 'GET',
    );
    await page.goto('/mobile-app-releases');
    await expectResponseOk(await listResponse);
    await expect(
        page.getByRole('heading', { name: 'Rilis Aplikasi Mobile' }),
    ).toBeVisible();

    await page.getByTestId('mobile-app-upload-open').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    return dialog;
}

test.describe('Issue #836: unggah APK lewat chunk upload', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const viewport of VIEWPORTS) {
        test(`${viewport.name} ${viewport.width}px: pilih APK, unggah, rilis tersimpan`, async ({
            page,
        }) => {
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            const { versionName, versionCode } = uniqueRelease();
            const dialog = await openUploadDialog(page);

            const completeResponse = page.waitForResponse(
                (response) =>
                    /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
                    response.request().method() === 'POST',
            );
            await page.locator('#mobile_app_apk').setInputFiles({
                name: 'mobile-app-test.apk',
                mimeType: 'application/vnd.android.package-archive',
                buffer: buildMinimalApk(),
            });
            await expectResponseOk(await completeResponse);
            await expect(
                dialog.getByText('mobile-app-test.apk', { exact: false }),
            ).toBeVisible();

            await dialog
                .locator('input[name="version_name"]')
                .fill(versionName);
            await dialog
                .locator('input[name="version_code"]')
                .fill(String(versionCode));
            await dialog
                .locator('input[name="min_supported_version_code"]')
                .fill('1');

            const createResponse = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname ===
                        '/api/mobile-app-releases' &&
                    response.request().method() === 'POST',
            );
            await page.getByTestId('mobile-app-upload-submit').click();
            await expectResponseOk(await createResponse);
            await expect(dialog).not.toBeVisible({ timeout: 15000 });

            const releaseItem =
                viewport.width < 768
                    ? page.getByTestId('mobile-card')
                    : page.getByTestId('mobile-app-release-row');
            await expect(
                releaseItem.filter({ hasText: versionName }),
            ).toBeVisible();
        });
    }

    test('ponsel 390px: progres unggah tampil saat potongan tertunda', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const dialog = await openUploadDialog(page);

        let releaseChunk: () => void = () => {};
        const chunkGate = new Promise<void>((resolve) => {
            releaseChunk = resolve;
        });
        let held = false;
        await page.route(
            /\/api\/uploads\/[^/]+\/chunks\/\d+$/,
            async (route) => {
                if (!held) {
                    held = true;
                    await chunkGate;
                }
                await route.continue();
            },
        );

        await page.locator('#mobile_app_apk').setInputFiles({
            name: 'mobile-app-test.apk',
            mimeType: 'application/vnd.android.package-archive',
            buffer: buildMinimalApk(),
        });

        try {
            await expect(dialog.getByRole('progressbar')).toBeVisible();
            await expect(
                dialog.getByText('Mengunggah', { exact: false }),
            ).toBeVisible();
            await expect(
                dialog
                    .locator('[aria-live="polite"]')
                    .getByRole('button', { name: 'Batal', exact: true }),
            ).toBeVisible();
            if (process.env.E2E_SHOTS_DIR) {
                await page.screenshot({
                    path: `${process.env.E2E_SHOTS_DIR}/unggah-progres-ponsel-390-id.png`,
                });
            }
        } finally {
            releaseChunk();
        }

        await expect(
            dialog.getByText('mobile-app-test.apk', { exact: false }),
        ).toBeVisible({ timeout: 15000 });
    });
});
