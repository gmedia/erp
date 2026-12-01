import { expect, test } from '@playwright/test';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';

const MIN_TOUCH_TARGET = 44;
const MIN_TEXT_CONTRAST = 4.5;
const MIN_TAB_GAP = 2;

function luminance(rgb: [number, number, number]): number {
    const [r, g, b] = rgb.map((c) => {
        const v = c / 255;

        return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(
    a: [number, number, number],
    b: [number, number, number],
): number {
    const la = luminance(a);
    const lb = luminance(b);

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

function parseRgb(value: string): [number, number, number] {
    const match = value.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/);
    if (!match) {
        throw new Error(`Tidak bisa membaca warna: ${value}`);
    }

    return [Number(match[1]), Number(match[2]), Number(match[3])];
}

const VIEWPORTS = [
    { width: 360, height: 800, theme: 'light' as const },
    { width: 390, height: 844, theme: 'dark' as const },
];

for (const viewport of VIEWPORTS) {
    test.describe(`My Approvals tab bar ${viewport.width}px ${viewport.theme}`, () => {
        test.use({
            viewport: { width: viewport.width, height: viewport.height },
            colorScheme: viewport.theme,
            hasTouch: true,
        });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, DEFAULT_E2E_EMAIL, undefined, {
                requireDashboard: false,
            });
            await page.goto('/my-approvals');
            await page.waitForLoadState('networkidle').catch(() => undefined);
        });

        test('tab spacing, active background, no overflow, dan kontras Tolak', async ({
            page,
        }) => {
            const list = page.locator('[data-slot="tabs-list"]').first();
            await expect(list).toBeVisible({ timeout: 15000 });

            const activeTab = page
                .locator('[data-slot="tabs-trigger"][data-state="active"]')
                .first();
            await expect(activeTab).toBeVisible();

            const reject = page
                .getByRole('button', { name: /^(Tolak|Reject)$/i })
                .first();
            await expect(
                reject,
                'tombol Tolak pada kartu Menunggu harus tampil',
            ).toBeVisible({ timeout: 15000 });

            const measured = await page.evaluate(() => {
                const toRgb = (value: string): string => {
                    const canvas = document.createElement('canvas');
                    canvas.width = 1;
                    canvas.height = 1;
                    const ctx = canvas.getContext('2d');
                    if (!ctx) {
                        return value;
                    }
                    ctx.fillStyle = value;
                    ctx.fillRect(0, 0, 1, 1);
                    const [r, g, b] = ctx.getImageData(0, 0, 1, 1).data;

                    return `rgb(${r}, ${g}, ${b})`;
                };

                const doc = document.documentElement;
                const listEl = document.querySelector(
                    '[data-slot="tabs-list"]',
                ) as HTMLElement;
                const triggers = Array.from(
                    document.querySelectorAll(
                        '[data-slot="tabs-trigger"]',
                    ) as NodeListOf<HTMLElement>,
                );
                const triggerData = triggers.map((el) => {
                    const rect = el.getBoundingClientRect();
                    const style = getComputedStyle(el);

                    return {
                        state: el.getAttribute('data-state'),
                        left: rect.left,
                        right: rect.right,
                        height: rect.height,
                        bg: toRgb(style.backgroundColor),
                        scrollWidth: el.scrollWidth,
                        clientWidth: el.clientWidth,
                    };
                });

                const rejectEl = Array.from(
                    document.querySelectorAll('button'),
                ).find((button) =>
                    /^(Tolak|Reject)$/i.test(button.textContent?.trim() ?? ''),
                );
                let rejectInfo: {
                    fg: string;
                    bg: string;
                    height: number;
                } | null = null;
                if (rejectEl) {
                    const style = getComputedStyle(rejectEl);
                    const rect = rejectEl.getBoundingClientRect();
                    rejectInfo = {
                        fg: toRgb(style.color),
                        bg: toRgb(style.backgroundColor),
                        height: rect.height,
                    };
                }

                return {
                    docScrollWidth: doc.scrollWidth,
                    docClientWidth: doc.clientWidth,
                    listBg: toRgb(getComputedStyle(listEl).backgroundColor),
                    triggers: triggerData,
                    reject: rejectInfo,
                };
            });

            expect(
                measured.docScrollWidth,
                'halaman tidak boleh overflow horizontal',
            ).toBeLessThanOrEqual(measured.docClientWidth + 1);

            for (const [index, trigger] of measured.triggers.entries()) {
                expect(
                    trigger.height,
                    `tab #${index + 1} tinggi area sentuh >= ${MIN_TOUCH_TARGET}px`,
                ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
                expect(
                    trigger.scrollWidth,
                    `tab #${index + 1} tidak memotong isi (badge tidak berdesakan)`,
                ).toBeLessThanOrEqual(trigger.clientWidth + 1);
            }

            for (let index = 1; index < measured.triggers.length; index++) {
                const gap =
                    measured.triggers[index].left -
                    measured.triggers[index - 1].right;
                expect(
                    gap,
                    `jarak antar tab #${index} dan #${index + 1} >= ${MIN_TAB_GAP}px`,
                ).toBeGreaterThanOrEqual(MIN_TAB_GAP);
            }

            const active = measured.triggers.find(
                (trigger) => trigger.state === 'active',
            );
            expect(active, 'harus ada tab aktif').not.toBeUndefined();
            expect(
                active?.bg,
                'latar tab aktif harus berbeda dari track',
            ).not.toBe(measured.listBg);

            expect(
                measured.reject,
                'tombol Tolak harus terukur',
            ).not.toBeNull();
            if (measured.reject) {
                const ratio = contrastRatio(
                    parseRgb(measured.reject.fg),
                    parseRgb(measured.reject.bg),
                );
                expect(
                    ratio,
                    `kontras teks Tolak (${viewport.theme}) >= ${MIN_TEXT_CONTRAST}:1`,
                ).toBeGreaterThanOrEqual(MIN_TEXT_CONTRAST);
                expect(
                    measured.reject.height,
                    'tombol Tolak tinggi area sentuh >= 44px',
                ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
            }
        });
    });
}
