import { expect, test } from '@playwright/test';
import { login } from '../helpers';

const LOCALE_KEY = 'app_locale';

async function waitForAgingDashboardData(
    page: Parameters<typeof test.beforeEach>[0]['page'],
) {
    await page.waitForSelector('[data-slot="card"]', { timeout: 30000 });
}

test.describe('Aging Dashboard (locale id)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript((key) => {
            localStorage.setItem(key, 'id');
        }, LOCALE_KEY);

        await login(page);
    });

    test('shows Indonesian labels, buckets, table headers, and percentages', async ({
        page,
    }) => {
        await page.goto('/aging-dashboard');
        await waitForAgingDashboardData(page);

        await expect(
            page.getByRole('heading', {
                name: 'Dasbor Umur Piutang & Utang',
                exact: true,
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Aging Dashboard',
                exact: true,
            }),
        ).toHaveCount(0);

        const cards = [
            'Total Piutang',
            'Piutang Jatuh Tempo',
            'Total Utang',
            'Utang Jatuh Tempo',
        ];

        for (const cardLabel of cards) {
            await expect(
                page.getByText(cardLabel, { exact: true }).first(),
            ).toBeVisible({ timeout: 10000 });
        }

        await expect(page.getByText('Semua Cabang').first()).toBeVisible();
        await expect(
            page.getByText('Piutang (AR)', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Utang (AP)', { exact: true }),
        ).toBeVisible();

        const buckets = [
            'Belum Jatuh Tempo',
            '1-30 Hari',
            '31-60 Hari',
            '61-90 Hari',
            'Lebih dari 90 Hari',
        ];

        for (const bucket of buckets) {
            await expect(
                page.getByText(bucket, { exact: true }).first(),
            ).toBeVisible();
        }

        await expect(
            page.getByText('Pelanggan Paling Jatuh Tempo', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Pemasok Paling Jatuh Tempo', { exact: true }),
        ).toBeVisible();

        await expect(page.getByText(/\d+,\d%/).first()).toBeVisible();

        const customerCard = page
            .locator('[data-slot="card"]')
            .filter({ hasText: 'Pelanggan Paling Jatuh Tempo' })
            .first();
        const headers = customerCard.locator('thead th');
        await expect(headers.nth(0)).toHaveText('Pelanggan');
        await expect(headers.nth(1)).toHaveText('Jumlah Jatuh Tempo');
        await expect(headers.last()).toHaveText('Hari Terlambat');
    });
});

test.describe('Aging Dashboard (locale id, 1600px)', () => {
    test.use({ viewport: { width: 1600, height: 900 } });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript((key) => {
            localStorage.setItem(key, 'id');
        }, LOCALE_KEY);

        await login(page);
    });

    test('keeps Hari Terlambat visible without horizontal table scroll', async ({
        page,
    }) => {
        await page.goto('/aging-dashboard');
        await waitForAgingDashboardData(page);

        for (const title of [
            'Pelanggan Paling Jatuh Tempo',
            'Pemasok Paling Jatuh Tempo',
        ]) {
            const card = page
                .locator('[data-slot="card"]')
                .filter({ hasText: title })
                .first();
            await expect(card).toBeVisible({ timeout: 10000 });

            const headers = card.locator('thead th');
            const lastHeader = headers.last();
            await expect(lastHeader).toHaveText('Hari Terlambat');
            await expect(lastHeader).toBeVisible();

            const metrics = await card.evaluate((element) => {
                const scroller = element.querySelector(
                    '[data-slot="table-container"] > div',
                );
                const header = element.querySelector('thead th:last-child');

                if (!scroller || !header) {
                    return null;
                }

                const cardBox = element.getBoundingClientRect();
                const headerBox = header.getBoundingClientRect();

                return {
                    clientWidth: scroller.clientWidth,
                    scrollWidth: scroller.scrollWidth,
                    headerRight: headerBox.right,
                    cardRight: cardBox.right,
                };
            });

            expect(metrics).not.toBeNull();
            expect(metrics!.scrollWidth).toBe(metrics!.clientWidth);
            expect(metrics!.headerRight).toBeLessThanOrEqual(
                metrics!.cardRight + 1,
            );
        }
    });
});
