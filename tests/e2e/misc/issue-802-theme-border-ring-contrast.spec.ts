import { expect, test, type Page, type Response } from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login } from '../helpers';

/**
 * #802: di ponsel, border input/select dan tombol outline harus terlihat untuk
 * semua preset tema (kontras >= 3:1), dan ring fokus tidak boleh terpotong oleh
 * viewport ScrollArea di dialog Filter. Desktop tidak berubah (dijaga #582).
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
  const MIN_CONTRAST = 3;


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

/** Rasio kontras WCAG antara dua warna rgb()/rgba(). */
async function contrastRatio(
    page: Page,
    fg: string,
    bg: string,
): Promise<number> {
    return page.evaluate(
        ([a, b]) => {
            const ctx = document.createElement('canvas').getContext('2d');
            if (!ctx) return 0;
            const toRgb = (c: string) => {
                ctx.clearRect(0, 0, 1, 1);
                ctx.fillStyle = c;
                ctx.fillRect(0, 0, 1, 1);
                const [r, g, bl, alpha] = ctx.getImageData(0, 0, 1, 1).data;
                return { r, g, b: bl, alpha: alpha / 255 };
            };
            const lum = (c: { r: number; g: number; b: number }) => {
                const lin = (v: number) => {
                    const s = v / 255;
                    return s <= 0.03928
                        ? s / 12.92
                        : Math.pow((s + 0.055) / 1.055, 2.4);
                };
                return (
                    0.2126 * lin(c.r) + 0.7152 * lin(c.g) + 0.0722 * lin(c.b)
                );
            };
            const l1 = lum(toRgb(a));
            const l2 = lum(toRgb(b));
            return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
        },
        [fg, bg],
    );
}

for (const preset of THEMES) {
    test.describe(`border & ring ponsel #802 tema ${preset}`, () => {
        test.use({ viewport: MOBILE, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await setThemePreset(page, preset);
        });

        test.afterEach(async ({ page }) => {
            await setThemePreset(page, 'neutral').catch(() => undefined);
        });

        test('input cari dan tombol outline punya border terlihat dan ring tidak terpotong', async ({
            page,
        }) => {
            const listResponse = page.waitForResponse(
                (r: Response) =>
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

            const borderOf = (locator: ReturnType<Page['locator']>) =>
                locator.first().evaluate((el) => {
                    const cs = getComputedStyle(el);
                    return {
                        color: cs.borderTopColor,
                        width: cs.borderTopWidth,
                        bg: getComputedStyle(
                            el.closest('[role="dialog"]') ?? document.body,
                        ).backgroundColor,
                    };
                });

            const field = await borderOf(
                page.locator('[role="dialog"] input[data-slot="input"]'),
            );
            expect(field.color).not.toBe('rgba(0, 0, 0, 0)');
            expect(parseFloat(field.width)).toBeGreaterThan(0);
            expect(
                await contrastRatio(page, field.color, field.bg),
            ).toBeGreaterThanOrEqual(MIN_CONTRAST);

            const outline = page
                .locator('[role="dialog"] button[data-slot="button"]')
                .filter({ hasText: /Atur ulang|Hapus semua/ })
                .first();
            await expect(outline).toBeVisible();
            const btn = await borderOf(outline);
            expect(btn.color).not.toBe('rgba(0, 0, 0, 0)');
            expect(parseFloat(btn.width)).toBeGreaterThan(0);
            expect(
                await contrastRatio(page, btn.color, btn.bg),
            ).toBeGreaterThanOrEqual(MIN_CONTRAST);

            // Ring fokus harus berada di dalam viewport ScrollArea.
            await expect
                .poll(async () =>
                    page.evaluate(() => {
                        const el = document.activeElement as HTMLElement | null;
                        const vp = document.querySelector(
                            '[data-slot="filter-modal-scroll"] [data-slot="scroll-area-viewport"]',
                        ) as HTMLElement | null;
                        if (!el || !vp) return false;
                        const r = el.getBoundingClientRect();
                        const v = vp.getBoundingClientRect();
                        const ringLeft = r.left - 2;
                        return ringLeft >= v.left;
                    }),
                )
                .toBe(true);

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/filter-${preset}-${MOBILE.width}.png`,
            });
        });
    });
}
