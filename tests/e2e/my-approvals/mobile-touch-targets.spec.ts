import { expect, test, type Locator } from '@playwright/test';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';

const MIN_TOUCH_TARGET = 44;
const MAX_VISUAL_HEIGHT = 16;

type HitRect = { left: number; right: number; top: number; bottom: number };

async function getHitRect(locator: Locator): Promise<HitRect> {
    return locator.evaluate((element) => {
        const rect = element.getBoundingClientRect();
        const after = getComputedStyle(element, '::after');
        const hasAfter = after.content !== 'none' && after.content !== 'normal';

        if (!hasAfter) {
            return {
                left: rect.left,
                right: rect.right,
                top: rect.top,
                bottom: rect.bottom,
            };
        }

        return {
            left: rect.left + (parseFloat(after.left) || 0),
            right: rect.right - (parseFloat(after.right) || 0),
            top: rect.top + (parseFloat(after.top) || 0),
            bottom: rect.bottom - (parseFloat(after.bottom) || 0),
        };
    });
}

async function expectNoControlOverlap(locator: Locator, label: string) {
    const hit = await getHitRect(locator);
    const overlaps = await locator.evaluate((element, hitRect) => {
        const controls = Array.from(
            document.querySelectorAll<HTMLElement>(
                'button, a[href], input, select, textarea, [role="button"], [role="link"]',
            ),
        ).filter((candidate) => {
            if (
                candidate === element ||
                element.contains(candidate) ||
                candidate.contains(element)
            ) {
                return false;
            }

            const style = getComputedStyle(candidate);

            return (
                style.display !== 'none' &&
                style.visibility !== 'hidden' &&
                style.pointerEvents !== 'none'
            );
        });

        return controls.flatMap((candidate) => {
            const candidateRect = candidate.getBoundingClientRect();
            const intersects =
                candidateRect.left < hitRect.right - 0.5 &&
                candidateRect.right > hitRect.left + 0.5 &&
                candidateRect.top < hitRect.bottom - 0.5 &&
                candidateRect.bottom > hitRect.top + 0.5;

            return intersects
                ? [
                      {
                          tag: candidate.tagName,
                          text: candidate.textContent?.trim().slice(0, 40),
                          label: candidate.getAttribute('aria-label'),
                      },
                  ]
                : [];
        });
    }, hit);

    expect(
        overlaps,
        `${label} area sentuh tidak boleh menutupi kontrol lain`,
    ).toEqual([]);
}

async function expectHitArea(
    locator: Locator,
    label: string,
    viewportWidth: number,
) {
    await expect(locator, `${label} harus terlihat`).toBeVisible();
    const hit = await getHitRect(locator);
    const width = hit.right - hit.left;
    const height = hit.bottom - hit.top;
    const inset = 1;
    const left = hit.left + inset;
    const right = hit.right - inset;
    const top = hit.top + inset;
    const bottom = hit.bottom - inset;
    const midX = (hit.left + hit.right) / 2;
    const midY = (hit.top + hit.bottom) / 2;
    const quarterX = hit.left + width * 0.25;
    const threeQuarterX = hit.left + width * 0.75;
    const points = [
        [quarterX, top],
        [midX, top],
        [threeQuarterX, top],
        [left, midY],
        [right, midY],
        [quarterX, bottom],
        [midX, bottom],
        [threeQuarterX, bottom],
    ];

    expect(
        width,
        `${label} lebar area sentuh >= ${MIN_TOUCH_TARGET}px`,
    ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
    expect(
        height,
        `${label} tinggi area sentuh >= ${MIN_TOUCH_TARGET}px`,
    ).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
    expect(
        hit.left,
        `${label} area sentuh tidak keluar kiri`,
    ).toBeGreaterThanOrEqual(0);
    expect(
        hit.right,
        `${label} area sentuh tidak keluar kanan`,
    ).toBeLessThanOrEqual(viewportWidth);

    const owned = await locator.evaluate(
        (element, pts: number[][]) =>
            pts.map(([x, y]) => {
                const target = document.elementFromPoint(x, y);

                return target !== null && element.contains(target);
            }),
        points,
    );

    owned.forEach((isOwned, index) => {
        expect(
            isOwned,
            `${label} titik sentuh #${index + 1} harus mengenai kontrol ini`,
        ).toBe(true);
    });
}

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

            await expectHitArea(viewDoc, 'Lihat Dokumen', viewport.width);
            await expectNoControlOverlap(viewDoc, 'Lihat Dokumen');
            await expectHitArea(showMore, 'Selengkapnya', viewport.width);
            await expectNoControlOverlap(showMore, 'Selengkapnya');

            const showMoreBox = await showMore.boundingBox();
            expect(
                showMoreBox,
                'Selengkapnya harus punya kotak',
            ).not.toBeNull();
            if (showMoreBox) {
                expect(
                    showMoreBox.height,
                    'tinggi kotak visual Selengkapnya tetap (tidak menambah tinggi header)',
                ).toBeLessThanOrEqual(MAX_VISUAL_HEIGHT);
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

test.describe('Report header touch target 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
    });

    test('Selengkapnya pada laporan cukup besar tanpa menutupi kontrol lain', async ({
        page,
    }) => {
        await page.goto('/reports/general-ledger');

        const showMore = page.getByRole('button', { name: 'Selengkapnya' });
        await expect(
            showMore,
            'kontrol Selengkapnya laporan tampil',
        ).toBeVisible();

        await expectHitArea(showMore, 'Selengkapnya laporan', 390);
        await expectNoControlOverlap(showMore, 'Selengkapnya laporan');

        const overflow = await page.evaluate(() => ({
            scrollWidth: document.documentElement.scrollWidth,
            clientWidth: document.documentElement.clientWidth,
        }));
        expect(
            overflow.scrollWidth,
            'halaman laporan tidak boleh overflow horizontal',
        ).toBeLessThanOrEqual(overflow.clientWidth + 1);
    });
});
