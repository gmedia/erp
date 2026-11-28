import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const LOCALE_KEY = 'app_locale';

test.describe('Balance Sheet Report (locale id)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript((key) => {
            localStorage.setItem(key, 'id');
        }, LOCALE_KEY);

        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('shows Indonesian report labels, fiscal status, and export button', async ({
        page,
    }) => {
        test.setTimeout(90000);

        const reportResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/balance-sheet') &&
                !r.url().includes('/export'),
            { timeout: 30000 },
        );
        await page.goto('/reports/balance-sheet');
        await expectResponseOk(await reportResponse);

        // Judul laporan memakai locale id, teks Inggris tidak tersisa.
        await expect(
            page.getByRole('heading', { name: 'Laporan Neraca', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('heading', { name: 'Balance Sheet', exact: true }),
        ).toHaveCount(0);

        // Label filter tahun fiskal + pembanding (id).
        await expect(
            page.getByText('Tahun Fiskal', { exact: true }).first(),
        ).toBeVisible();
        const compareLabel = page
            .getByText('Bandingkan tahun fiskal', { exact: true })
            .first();
        await expect(compareLabel).toBeVisible();

        // Label filter tidak boleh patah dua baris (text-xs ≈ 16px per baris).
        const compareBox = await compareLabel.boundingBox();
        expect(compareBox).not.toBeNull();
        expect(compareBox!.height).toBeLessThan(24);

        // Status tahun fiskal ikut locale id ("2026 · Terbuka"), bukan "Open".
        await expect(page.getByText(/·\s*Terbuka/).first()).toBeVisible();
        await expect(page.getByText(/·\s*Open/)).toHaveCount(0);

        // Tombol export memakai locale id.
        await expect(
            page.getByRole('button', { name: 'Ekspor', exact: true }),
        ).toBeVisible();

        // Label ringkasan "Paid-in Capital" diterjemahkan, bukan teks Inggris.
        await expect(
            page.getByText('Modal Disetor', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('Paid-in Capital', { exact: true }),
        ).toHaveCount(0);
    });
});
