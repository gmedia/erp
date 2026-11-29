import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const LOCALE_KEY = 'app_locale';

async function waitForFinancialDashboardData(
    page: Parameters<typeof test.beforeEach>[0]['page'],
) {
    const response = await page.waitForResponse(
        (candidate) =>
            candidate.url().includes('/api/financial-dashboard') &&
            candidate.request().method() === 'GET',
        { timeout: 15000 },
    );
    await expectResponseOk(response);
}

test.describe('Financial Dashboard (locale id)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript((key) => {
            localStorage.setItem(key, 'id');
        }, LOCALE_KEY);

        await login(page);
    });

    test('shows Indonesian labels, month names, and compact amounts', async ({
        page,
    }) => {
        const dataPromise = waitForFinancialDashboardData(page);
        await page.goto('/financial-dashboard');
        await dataPromise;

        await expect(
            page.getByRole('heading', {
                name: 'Dasbor Keuangan',
                exact: true,
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', {
                name: 'Financial Dashboard',
                exact: true,
            }),
        ).toHaveCount(0);

        const cards = [
            'Pendapatan',
            'Beban',
            'Laba Bersih',
            'Total Aset',
            'Total Liabilitas',
            'Ekuitas',
            'Saldo Kas',
        ];

        for (const cardLabel of cards) {
            await expect(
                page.getByText(cardLabel, { exact: true }).first(),
            ).toBeVisible({ timeout: 10000 });
        }

        await expect(page.getByText('Semua Cabang').first()).toBeVisible();
        await expect(
            page.getByText('Pendapatan vs Beban', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Ringkasan Arus Kas', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Beban Terbesar', { exact: true }),
        ).toBeVisible();

        for (const month of ['Mei', 'Agu', 'Okt', 'Des']) {
            await expect(
                page.getByText(month, { exact: true }).first(),
            ).toBeVisible();
        }

        const meiBox = await page
            .getByText('Mei', { exact: true })
            .first()
            .boundingBox();
        const desBox = await page
            .getByText('Des', { exact: true })
            .first()
            .boundingBox();

        expect(meiBox).not.toBeNull();
        expect(desBox).not.toBeNull();
        expect(
            Math.abs((meiBox?.y ?? 0) - (desBox?.y ?? 0)),
        ).toBeLessThanOrEqual(2);

        await expect(page.getByText(/\d+,\d (rb|jt)/).first()).toBeVisible();
    });
});
