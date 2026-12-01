import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

test.describe('Visual #363 review fixes', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('users 390: daftar memakai kartu tanpa geser horizontal', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const usersResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/users') &&
                r.request().method() === 'GET',
        );
        await page.goto('/users');
        await expectResponseOk(await usersResponse);

        const card = page.getByTestId('mobile-card').first();
        await expect(card).toBeVisible();
        await expect(page.locator('table')).toHaveCount(0);

        const overflow = await page.evaluate(() => {
            const list = document.querySelector(
                '[data-testid="mobile-card-list"]',
            );
            return {
                document:
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
                list: list ? list.scrollWidth - list.clientWidth : 0,
            };
        });
        expect(overflow.document).toBeLessThanOrEqual(1);
        expect(overflow.list).toBeLessThanOrEqual(1);

        const title = card.getByTestId('mobile-card-title');
        const subtitle = card.getByTestId('mobile-card-subtitle');
        await expect(title).toBeVisible();
        await expect(subtitle).toBeVisible();
        expect((await title.innerText()).trim().length).toBeGreaterThan(0);
        expect((await subtitle.innerText()).trim()).toContain('@');
    });

    test('my-approvals: chip Pending memakai token warning', async ({
        page,
    }) => {
        await page.goto('/my-approvals');
        await expect(page.getByRole('tab', { name: 'Pending' })).toBeVisible();

        const chip = page
            .locator('[data-slot="badge"]', { hasText: 'Pending' })
            .first();
        const hasChip = (await chip.count()) > 0;
        test.skip(!hasChip, 'Tidak ada permintaan pending untuk user ini');

        const bg = await chip.evaluate(
            (el) => getComputedStyle(el).backgroundColor,
        );
        const secondaryBg = await page.evaluate(() => {
            const probe = document.createElement('span');
            probe.className = 'bg-secondary';
            document.body.appendChild(probe);
            const value = getComputedStyle(probe).backgroundColor;
            probe.remove();
            return value;
        });
        expect(bg).not.toBe(secondaryBg);
    });

    test('ap-payment-history: status Confirmed (final) tidak memakai warning', async ({
        page,
    }) => {
        const historyResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/ap-payment-history') &&
                r.request().method() === 'GET',
        );
        await page.goto('/reports/ap-payment-history');
        await expectResponseOk(await historyResponse);
        await expect(page.locator('table')).toBeVisible();

        const chip = page
            .locator('table [data-slot="badge"]', { hasText: 'Confirmed' })
            .first();
        test.skip(
            (await chip.count()) === 0,
            'Tidak ada pembayaran Confirmed di data seed',
        );

        const bg = await chip.evaluate(
            (el) => getComputedStyle(el).backgroundColor,
        );
        const warningBg = await page.evaluate(() => {
            const probe = document.createElement('span');
            probe.className = 'bg-warning-soft';
            document.body.appendChild(probe);
            const value = getComputedStyle(probe).backgroundColor;
            probe.remove();
            return value;
        });
        expect(bg).not.toBe(warningBg);
    });

    test('trial-balance 390: kolom Credit terjangkau', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const trialBalanceResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/trial-balance') &&
                r.request().method() === 'GET',
            {
                timeout: 30000,
            },
        );
        await page.goto('/reports/trial-balance');
        await expectResponseOk(await trialBalanceResponse);

        const creditCell = page
            .locator('table thead th', { hasText: 'Credit' })
            .first();
        await expect(creditCell).toBeAttached();

        const { reachableAfterScroll, scrollable } = await creditCell.evaluate(
            (th) => {
                const scroller = th.closest('.overflow-x-auto') as HTMLElement;
                scroller.scrollLeft = scroller.scrollWidth;
                const scrollerRect = scroller.getBoundingClientRect();
                const thRect = th.getBoundingClientRect();
                return {
                    reachableAfterScroll:
                        thRect.right <= scrollerRect.right + 1 &&
                        thRect.left >= scrollerRect.left - 1,
                    scrollable: scroller.scrollWidth > scroller.clientWidth,
                };
            },
        );
        expect(scrollable).toBe(true);
        expect(reachableAfterScroll).toBe(true);
    });
});
