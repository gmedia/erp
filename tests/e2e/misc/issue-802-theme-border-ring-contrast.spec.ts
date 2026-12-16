import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login } from '../helpers';

/**
 * #802 / #1543: di ponsel, kontrol mengikuti bahasa visual datar §0.2 —
 * input dan tombol outline memakai isian token tanpa border terlihat, dan
 * ring fokus tidak boleh terpotong oleh viewport ScrollArea di dialog Filter.
 */

const EVIDENCE_DIR = 'e2e/e2e-full/issue-802-theme-border-ring-contrast';

const THEMES = [
    'neutral',
    'blue',
    'green',
    'maroon',
    'orange',
    'purple',
    'teal',
] as const;

const MOBILE = { width: 390, height: 844 };

async function setThemePreset(page: Page, preset: string): Promise<void> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    const response = await page.request.put('/api/admin-settings', {
        data: { theme_preset: preset },
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        },
    });
    expect(
        response.ok(),
        `set theme ${preset} (${response.status()})`,
    ).toBeTruthy();
    await page.reload({ waitUntil: 'domcontentloaded' });
}

async function openFilterDialog(page: Page): Promise<void> {
    await page.getByRole('button', { name: 'Filter', exact: true }).click();
    const dialog = page.getByRole('dialog').first();
    await expect(dialog).toBeVisible();
    await dialog.evaluate(async (node) => {
        await Promise.all(node.getAnimations().map((a) => a.finished));
    });
}

/** Warna latar token Tailwind untuk kelas tertentu (mis. `bg-secondary`). */
async function tokenColor(page: Page, className: string): Promise<string> {
    return page.evaluate((cls) => {
        const probe = document.createElement('span');
        probe.className = cls;
        document.body.appendChild(probe);
        const color = getComputedStyle(probe).backgroundColor;
        probe.remove();
        return color;
    }, className);
}

test.describe('border & ring ponsel #802', () => {
    test.use({ viewport: MOBILE, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test.afterEach(async ({ page }) => {
        await setThemePreset(page, 'neutral').catch(() => undefined);
    });

    for (const preset of THEMES) {
        test(`tema ${preset}: kontrol datar tanpa border terlihat dan ring tidak terpotong`, async ({
            page,
        }) => {
            await page.goto('/employees', { waitUntil: 'domcontentloaded' });
            await setThemePreset(page, preset);
            const listResponse = page.waitForResponse(
                (r) =>
                    r.url().includes('/api/employees') &&
                    r.request().method() === 'GET',
            );
            await page.goto('/employees', { waitUntil: 'domcontentloaded' });
            await expectResponseOk(await listResponse);

            await openFilterDialog(page);

            await page
                .getByRole('dialog')
                .first()
                .getByRole('heading')
                .first()
                .click();
            await page.keyboard.press('Tab');
            await expect
                .poll(() =>
                    page.evaluate(
                        () =>
                            document.activeElement?.matches(
                                '[role="dialog"] input[data-slot="input"]',
                            ) === true &&
                            document.activeElement.matches(':focus-visible'),
                    ),
                )
                .toBe(true);

            const styleOf = (locator: ReturnType<Page['locator']>) =>
                locator.first().evaluate((el) => {
                    const cs = getComputedStyle(el);
                    return {
                        color: cs.borderTopColor,
                        width: cs.borderTopWidth,
                        bg: cs.backgroundColor,
                    };
                });

            const field = await styleOf(
                page.locator('[role="dialog"] input[data-slot="input"]'),
            );
            expect(field.color).toBe('rgba(0, 0, 0, 0)');
            expect(field.width).toBe('1px');
            expect(field.bg).toBe(await tokenColor(page, 'bg-secondary'));

            const outline = page
                .locator('[role="dialog"] button[data-slot="button"]')
                .filter({ hasText: /Atur ulang|Hapus semua/ })
                .first();
            await expect(outline).toBeVisible();
            const btn = await styleOf(outline);
            expect(btn.width).toBe('0px');
            expect(btn.bg).toBe(await tokenColor(page, 'bg-background'));

            await expect
                .poll(async () =>
                    page.evaluate(() => {
                        const el = document.activeElement as HTMLElement | null;
                        const vp = document.querySelector(
                            '[data-slot="filter-modal-scroll"] [data-slot="scroll-area-viewport"]',
                        ) as HTMLElement | null;
                        if (!el || !vp) return false;
                        return (
                            el.getBoundingClientRect().left - 2 >=
                            vp.getBoundingClientRect().left
                        );
                    }),
                )
                .toBe(true);

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/filter-${preset}-${MOBILE.width}.png`,
            });
        });
    }
});
