import { expect, test } from '@playwright/test';
import { login } from '../helpers';

// Issue #690: Journal Entries memakai kartu di ponsel, jadi Description tampil
// sebagai subjudul kartu. Tetap harus terpotong rapi dan tidak membuat halaman
// bergeser horizontal.
test.describe('Journal Entries mobile Description (#504/#690)', () => {
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('description tampil sebagai subjudul kartu yang terpotong rapi', async ({
        page,
    }) => {
        const listResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                r.url().includes('/api/journal-entries') &&
                !r.url().includes('/export'),
        );
        await page.goto('/journal-entries');
        await page.waitForURL('**/journal-entries', { timeout: 15000 });
        await listResponse;

        await expect(page.getByTestId('mobile-card').first()).toBeVisible();
        await expect(page.locator('table')).toHaveCount(0);

        const subtitle = page.getByTestId('mobile-card-subtitle').first();
        await expect(subtitle).toBeVisible();
        const text = (await subtitle.innerText()).trim();
        expect(text.length).toBeGreaterThan(0);

        const style = await subtitle.evaluate((el) => {
            const s = getComputedStyle(el);
            return {
                overflow: s.overflow,
                textOverflow: s.textOverflow,
                whiteSpace: s.whiteSpace,
            };
        });
        expect(style.overflow).toBe('hidden');
        expect(style.textOverflow).toBe('ellipsis');
        expect(style.whiteSpace).toBe('nowrap');

        const viewport = await page.evaluate(
            () => document.documentElement.clientWidth,
        );
        const scrollWidth = await page.evaluate(
            () => document.documentElement.scrollWidth,
        );
        expect(scrollWidth).toBeLessThanOrEqual(viewport + 1);

        const action = page
            .getByTestId('mobile-card-actions')
            .first()
            .locator('button');
        await expect(action).toBeVisible();
        const box = await action.boundingBox();
        expect(box).not.toBeNull();
        if (box) {
            expect(box.width).toBeGreaterThanOrEqual(44);
            expect(box.height).toBeGreaterThanOrEqual(44);
        }
    });
});
