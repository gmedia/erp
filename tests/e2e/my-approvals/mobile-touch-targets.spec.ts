import { expect, test } from '@playwright/test';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';

const MIN_TOUCH_TARGET = 44;

const VIEWPORTS = [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
];

for (const viewport of VIEWPORTS) {
    test.describe(`My Approvals touch targets ${viewport.width}px locale id`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, DEFAULT_E2E_EMAIL, undefined, {
                requireDashboard: false,
            });
        });

        test('Lihat Dokumen dan Selengkapnya minimal 44x44 tanpa overflow', async ({
            page,
        }) => {
            await page.goto('/my-approvals');

            const viewDoc = page
                .getByRole('link', { name: 'Lihat Dokumen' })
                .first();
            await expect(viewDoc, 'tombol Lihat Dokumen tampil').toBeVisible();

            const showMore = page.getByRole('button', {
                name: 'Selengkapnya',
            });
            await expect(showMore, 'kontrol Selengkapnya tampil').toBeVisible();

            const controls = [
                { label: 'Lihat Dokumen', locator: viewDoc },
                { label: 'Selengkapnya', locator: showMore },
            ];

            for (const { label, locator } of controls) {
                const box = await locator.boundingBox();

                expect(box, `${label} harus punya bounding box`).not.toBeNull();
                if (!box) {
                    continue;
                }

                expect(
                    box.width,
                    `${label} lebar minimal ${MIN_TOUCH_TARGET}px`,
                ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
                expect(
                    box.height,
                    `${label} tinggi minimal ${MIN_TOUCH_TARGET}px`,
                ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
                expect(
                    box.x,
                    `${label} tidak keluar kiri`,
                ).toBeGreaterThanOrEqual(0);
                expect(
                    box.x + box.width,
                    `${label} tidak keluar kanan viewport`,
                ).toBeLessThanOrEqual(viewport.width + 0.5);
            }

            const overflow = await page.evaluate(() => ({
                scrollWidth: document.documentElement.scrollWidth,
                clientWidth: document.documentElement.clientWidth,
            }));

            expect(
                overflow.scrollWidth,
                'halaman tidak boleh overflow horizontal',
            ).toBeLessThanOrEqual(overflow.clientWidth + 1);
        });
    });
}
