import { expect, test, type Locator, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login } from '../helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/issue-787';
const HEADER = 'main[data-slot="sidebar-inset"] > header';

interface HeaderMetrics {
    height: number;
    paddingTop: number;
    paddingBottom: number;
    backgroundColor: string;
    position: string;
}

async function readHeaderMetrics(page: Page): Promise<HeaderMetrics> {
    return page.locator(HEADER).evaluate((element) => {
        const style = getComputedStyle(element);
        const rect = element.getBoundingClientRect();
        return {
            height: rect.height,
            paddingTop: parseFloat(style.paddingTop),
            paddingBottom: parseFloat(style.paddingBottom),
            backgroundColor: style.backgroundColor,
            position: style.position,
        };
    });
}

async function gotoEmployees(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/employees') &&
            response.request().method() === 'GET',
    );
    await page.goto('/employees');
    await expectResponseOk(await listResponse);
    await expect(
        page.locator('tbody tr, [data-testid="mobile-card"]').first(),
    ).toBeVisible();
}

async function expectStickyAfterScroll(page: Page): Promise<void> {
    await page.evaluate(() => window.scrollTo(0, 900));
    await expect
        .poll(() => page.evaluate(() => window.scrollY))
        .toBeGreaterThan(0);

    const header: Locator = page.locator(HEADER);
    await expect(header).toBeVisible();
    const box = await header.boundingBox();
    expect(box).not.toBeNull();
    expect(Math.abs(box!.y)).toBeLessThanOrEqual(1);
}

test.describe('Issue #787 safe area and sticky header', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('viewport memakai viewport-fit=cover', async ({ page }) => {
        await gotoEmployees(page);
        const content = await page
            .locator('meta[name="viewport"]')
            .getAttribute('content');
        expect(content).toContain('viewport-fit=cover');
    });

    test('390: header tetap terlihat setelah gulir', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await gotoEmployees(page);

        const before = await readHeaderMetrics(page);
        expect(before.position).toBe('sticky');
        expect(before.paddingTop).toBe(0);
        expect(before.height).toBeCloseTo(64, 1);
        expect(before.backgroundColor).not.toBe('rgba(0, 0, 0, 0)');
        await expect(
            page.locator('nav[aria-label="breadcrumb"]').first(),
        ).toBeVisible();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/header-390-web.png`,
            fullPage: false,
        });

        await expectStickyAfterScroll(page);
        await page.screenshot({
            path: `${EVIDENCE_DIR}/header-390-scrolled.png`,
            fullPage: false,
        });
    });

    test('360: header tetap terlihat setelah gulir', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 800 });
        await gotoEmployees(page);
        await expectStickyAfterScroll(page);

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/header-360-scrolled.png`,
            fullPage: false,
        });
    });

    test('390: inset aman memperpanjang header dan sheet sidebar', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await gotoEmployees(page);
        await page.addStyleTag({
            content:
                ':root{--safe-area-top:24px;--safe-area-bottom:16px;' +
                '--safe-area-left:12px;--safe-area-right:12px}',
        });

        await expect
            .poll(() => readHeaderMetrics(page).then((m) => m.height))
            .toBeCloseTo(88, 1);
        await expect
            .poll(() => readHeaderMetrics(page).then((m) => m.paddingTop))
            .toBeCloseTo(24, 1);
        const header = await readHeaderMetrics(page);
        expect(header.backgroundColor).not.toBe('rgba(0, 0, 0, 0)');

        await expect
            .poll(() =>
                page
                    .locator('main[data-slot="sidebar-inset"]')
                    .evaluate((element) =>
                        parseFloat(getComputedStyle(element).paddingBottom),
                    ),
            )
            .toBeCloseTo(16, 1);

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/header-390-inset.png`,
            fullPage: false,
        });

        await page.locator('[data-slot="sidebar-trigger"]').click();
        const sheetContent = page.locator(
            '[data-slot="sidebar"][data-mobile="true"] > div',
        );
        await expect(sheetContent).toBeVisible();
        await expect
            .poll(async () => (await sheetContent.boundingBox())?.x ?? -1)
            .toBeGreaterThanOrEqual(-0.5);
        const readSheetPadding = (edge: 'paddingTop' | 'paddingBottom') =>
            sheetContent.evaluate(
                (element, prop) => parseFloat(getComputedStyle(element)[prop]),
                edge,
            );
        await expect
            .poll(() => readSheetPadding('paddingTop'))
            .toBeCloseTo(24, 1);
        await expect
            .poll(() => readSheetPadding('paddingBottom'))
            .toBeCloseTo(16, 1);

        await page.screenshot({
            path: `${EVIDENCE_DIR}/sidebar-390-inset.png`,
            fullPage: false,
        });
    });

    test('desktop 1280: tinggi header tidak berubah', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        await gotoEmployees(page);

        const header = await readHeaderMetrics(page);
        expect(header.position).toBe('sticky');
        expect(header.paddingTop).toBe(0);
        expect(header.height).toBeCloseTo(64, 1);
        expect(header.backgroundColor).not.toBe('rgba(0, 0, 0, 0)');

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/header-desktop-1280.png`,
            fullPage: false,
        });
    });
});
