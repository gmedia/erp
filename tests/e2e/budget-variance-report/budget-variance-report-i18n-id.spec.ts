import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';
import { ensureBudgetExists } from './helpers';

const LOCALE_KEY = 'app_locale';

const ID_STATUS_LABELS = ['Sesuai Anggaran', 'Peringatan', 'Melebihi Anggaran'];

const EN_STATUS_LABELS = ['Within Budget', 'Warning', 'Over Budget'];

test.describe('Budget Variance Report (locale id)', () => {
    test.setTimeout(180000);

    test('shows Indonesian headers, account types, and status badges', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });

        // Data disiapkan pada locale default (en) supaya helper tetap valid.
        await login(page, undefined, undefined, { requireDashboard: false });
        await ensureBudgetExists(page);

        await page.addInitScript((key) => {
            localStorage.setItem(key, 'id');
        }, LOCALE_KEY);

        await page.goto('/reports/budget-variance');
        await page.waitForURL('**/reports/budget-variance', { timeout: 15000 });

        await expect(
            page.getByRole('heading', {
                name: 'Laporan Selisih Anggaran',
                exact: true,
            }),
        ).toBeVisible({ timeout: 15000 });

        // Chip filter default tidak boleh mengulang label ("Anggaran Anggaran").
        const budgetChip = page.getByTestId('report-active-filter-budget_id');
        await expect(budgetChip).toBeVisible({ timeout: 15000 });
        await expect(budgetChip).toContainText(/Anggaran Operasional/);
        await expect(budgetChip).not.toContainText(/Anggaran\s+Anggaran/i);

        await page.getByTestId('filter-button').click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByText('Filter', { exact: true }).first(),
        ).toBeVisible();

        const budgetTrigger = dialog.getByRole('combobox').first();
        await expect(budgetTrigger).toBeVisible();
        await budgetTrigger.click();

        const searchInput = page
            .locator('input[placeholder="Search..."]')
            .first();
        await expect(searchInput).toBeVisible({ timeout: 10000 });
        await searchInput.fill('Anggaran Operasional');

        const budgetOption = page
            .getByRole('button', { name: /^Anggaran Operasional \d{4}$/ })
            .first();
        await expect(budgetOption).toBeVisible({ timeout: 15000 });
        await budgetOption.click({ force: true });

        const reportResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                r.url().includes('/api/reports/budget-variance') &&
                !r.url().includes('/export'),
            { timeout: 30000 },
        );
        await dialog.getByRole('button', { name: 'Terapkan filter' }).click();
        await expectResponseOk(await reportResponse);

        const table = page.locator('table').first();
        await expect(table).toBeVisible({ timeout: 15000 });
        await expect(table.locator('tbody tr').first()).toBeVisible({
            timeout: 15000,
        });

        // Kolom periode (#670 butir 3) tampil di tabel.
        await expect(
            table.getByText('Periode', { exact: true }).first(),
        ).toBeVisible();
        const firstPeriodCell = table
            .locator('tbody tr')
            .first()
            .locator('td')
            .nth(3);
        await expect(firstPeriodCell).toContainText('–');

        // Header kolom memakai locale id.
        for (const sortableHeader of [
            'Kode Akun',
            'Nama Akun',
            'Dialokasikan',
            'Realisasi',
            'Tersedia',
            'Varians %',
            'Status',
        ]) {
            await expect(
                table.getByRole('button', {
                    name: sortableHeader,
                    exact: true,
                }),
            ).toBeVisible();
        }

        await expect(
            table.getByText('Jenis', { exact: true }).first(),
        ).toBeVisible();
        // Kolom nominal rata kanan (Dialokasikan, Realisasi, Tersedia, Varians %).
        const firstRow = table.locator('tbody tr').first();
        const numericColumns: Array<[number, string]> = [
            [4, 'Dialokasikan'],
            [5, 'Realisasi'],
            [6, 'Tersedia'],
            [7, 'Varians %'],
        ];

        for (const [index, header] of numericColumns) {
            const headerSpan = table
                .getByRole('button', { name: header, exact: true })
                .locator('span')
                .first();
            await expect
                .poll(() =>
                    headerSpan.evaluate(
                        (element) => window.getComputedStyle(element).textAlign,
                    ),
                )
                .toBe('right');

            const cell = firstRow.locator('td').nth(index);
            await expect(cell).toBeVisible();
            await expect
                .poll(() =>
                    cell
                        .locator('div')
                        .first()
                        .evaluate(
                            (element) =>
                                window.getComputedStyle(element).textAlign,
                        ),
                )
                .toBe('right');
        }

        // Kolom Status tetap utuh dan tidak terpotong di 1440 px.
        const statusCell = firstRow.locator('td').nth(8);
        await expect(statusCell).toBeVisible();
        const statusBox = await statusCell.boundingBox();
        const viewportWidth = await page.evaluate(() => window.innerWidth);
        expect(statusBox).not.toBeNull();
        expect(statusBox!.x + statusBox!.width).toBeLessThanOrEqual(
            viewportWidth + 1,
        );

        // Enum tipe akun mentah ("expense") tidak boleh tampil.
        await expect(
            table.getByRole('cell', { name: 'expense', exact: true }),
        ).toHaveCount(0);
        await expect(
            table.getByRole('cell', { name: 'Beban', exact: true }).first(),
        ).toBeVisible();

        // Badge status memakai locale id, bukan teks Inggris.
        for (const englishLabel of EN_STATUS_LABELS) {
            await expect(
                table.getByText(englishLabel, { exact: true }),
            ).toHaveCount(0);
        }

        let translatedBadges = 0;

        for (const label of ID_STATUS_LABELS) {
            translatedBadges += await table
                .getByText(label, { exact: true })
                .count();
        }

        expect(translatedBadges).toBeGreaterThan(0);
    });
});
