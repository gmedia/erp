import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';
import { apiRequest, seedApprovedLoan } from './helpers';

const VEHICLE_LOAN_MY_PATH = '/vehicle-loans/my';

async function fetchLoanCode(page: Page, loanId: number): Promise<string> {
    const response = await apiRequest(
        page,
        'get',
        `/api/vehicle-loans/${loanId}`,
    );
    expect(response.ok()).toBeTruthy();
    const body = (await response.json()) as { data: { code: string } };

    return body.data.code;
}

/**
 * Setiap test mandiri: login, buat permintaan sendiri (approved), lalu buka
 * halaman. Tidak bergantung pada data atau urutan test lain.
 */
async function seedOwnLoanAndOpenMyLoans(
    page: Page,
): Promise<{ loanId: number; code: string }> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);

    const loanId = await seedApprovedLoan(page);
    const code = await fetchLoanCode(page, loanId);

    await page.goto(VEHICLE_LOAN_MY_PATH);
    await expect(
        page.getByRole('heading', { name: 'Peminjaman Saya' }),
    ).toBeVisible();

    return { loanId, code };
}

test.describe('Peminjaman Saya (/vehicle-loans/my)', () => {
    test('tabel desktop menampilkan kode, status, dan tautan aksi @desktop', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const { loanId, code } = await seedOwnLoanAndOpenMyLoans(page);

        const table = page.getByRole('table');
        await expect(table).toBeVisible();

        const row = table.getByRole('row').filter({ hasText: code });
        await expect(row).toBeVisible();
        await expect(row.getByText('Disetujui')).toBeVisible();
        await expect(row.getByRole('link', { name: 'Detail' })).toHaveAttribute(
            'href',
            `/vehicle-loans/${loanId}`,
        );
        await expect(
            row.getByRole('link', { name: 'Lanjutkan Pengambilan' }),
        ).toHaveAttribute('href', '/vehicle-loans/pickup');
    });

    test('ponsel menampilkan kartu dan menyembunyikan tabel @mobile', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const { loanId, code } = await seedOwnLoanAndOpenMyLoans(page);

        await expect(page.getByRole('table')).toBeHidden();

        const card = page
            .locator('div.md\\:hidden > div')
            .filter({ hasText: code });
        await expect(card).toBeVisible();
        await expect(card.getByText('Disetujui')).toBeVisible();
        await expect(
            card.getByRole('link', { name: 'Detail' }),
        ).toHaveAttribute('href', `/vehicle-loans/${loanId}`);
    });

    test('filter status menyembunyikan permintaan yang tidak cocok @desktop', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const { code } = await seedOwnLoanAndOpenMyLoans(page);

        await expect(page.getByRole('table').getByText(code)).toBeVisible();

        await page.locator('#my-loans-status').click();
        await page.getByRole('option', { name: 'Draf' }).click();

        await expect(page.getByRole('table').getByText(code)).toHaveCount(0);
        await expect(page.getByText('Belum ada peminjaman')).toBeVisible();
    });

    test('pencarian kode menampilkan hasil yang cocok saja @desktop', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1280, height: 900 });
        const { code } = await seedOwnLoanAndOpenMyLoans(page);

        await page.locator('#my-loans-search').fill(`${code}-TIDAK-ADA`);

        await expect(page.getByRole('table').getByText(code)).toHaveCount(0);
        await expect(page.getByText('Belum ada peminjaman')).toBeVisible();

        await page.locator('#my-loans-search').fill(code);

        await expect(page.getByRole('table').getByText(code)).toBeVisible();
    });
});
