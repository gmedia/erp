import { expect, test, type Page } from '@playwright/test';

import { expectResponseOk, login } from '../helpers';
import {
    createConsolidationFixture,
    destroyConsolidationFixture,
    type ConsolidationFixture,
} from './support/consolidation-fixture';

const TOKEN = `${Date.now().toString(36)}${Math.floor(Math.random() * 1000)}`;

let fixture: ConsolidationFixture;

test.describe.configure({ mode: 'serial' });

test.beforeAll(() => {
    fixture = createConsolidationFixture(TOKEN);
});

test.afterAll(() => {
    destroyConsolidationFixture(TOKEN);
});

async function openRun(page: Page, ulid: string): Promise<void> {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });
    await login(page, undefined, undefined, { requireDashboard: false });

    const detail = page.waitForResponse(
        (r) =>
            r.url().includes(`/api/consolidation-runs/${ulid}`) &&
            !r.url().includes('/export') &&
            r.request().method() === 'GET',
        { timeout: 30000 },
    );
    await page.goto(`/reports/consolidation?run=${ulid}`);
    await expectResponseOk(await detail);
    await expect(
        page.getByRole('heading', { name: 'Laporan Keuangan Konsolidasi' }),
    ).toBeVisible();
}

async function pickAsyncOption(
    page: Page,
    dialogName: string,
    comboboxName: string,
    search: string,
): Promise<void> {
    const dialog = page.getByRole('dialog', { name: dialogName });
    await dialog.getByRole('combobox', { name: comboboxName }).click();
    const searchInput = page
        .locator('input[placeholder="Search..."]:visible')
        .last();
    await searchInput.fill(search);
    const option = page
        .locator('ul[aria-busy="false"]:visible button:visible')
        .filter({ hasText: search })
        .first();
    await expect(option).toBeVisible({ timeout: 15000 });
    await option.click();
}

function toRegionalDate(iso: string): string {
    const [year, month, day] = iso.split('-');

    return `${day}/${month}/${year}`;
}

test.describe('Laporan Keuangan Konsolidasi', () => {
    test('menampilkan snapshot kurs imutabel dan breakdown pengendali vs NCI', async ({
        page,
    }) => {
        await openRun(page, fixture.readRunUlid);

        await expect(
            page.getByTestId('consolidation-run-status'),
        ).toBeVisible();

        const snapshots = page.getByTestId(
            'consolidation-rate-snapshots-table',
        );
        await expect(snapshots).toBeVisible();
        await expect(snapshots.locator('tbody tr')).toHaveCount(2);
        const subRow = snapshots.locator('tbody tr', {
            hasText: fixture.subCode,
        });
        await expect(
            subRow.getByTestId('snapshot-functional-currency'),
        ).toHaveText('USD');
        await expect(
            subRow.getByTestId('snapshot-reporting-currency'),
        ).toHaveText('IDR');
        await expect(subRow).toContainText(/16\D?000/);
        await expect(subRow).toContainText(/15\D?500/);
        await expect(subRow).toContainText(/14\D?000/);

        const breakdown = page.getByTestId('consolidation-equity-breakdown');
        await expect(breakdown).toBeVisible();
        await expect(
            page.getByTestId('consolidation-balance-indicator'),
        ).toHaveText('Seimbang');
        await expect(page.getByTestId('metric-total-assets')).toContainText(
            /75\D?500\D?000/,
        );
        await expect(page.getByTestId('metric-nci-equity')).not.toHaveText('-');
        await expect(page.getByTestId('metric-cta')).not.toHaveText('-');
    });

    test('tab Neraca Saldo, Laba Rugi, dan Neraca memuat kolom entitas, eliminasi, dan konsolidasi', async ({
        page,
    }) => {
        await openRun(page, fixture.readRunUlid);

        const trialBalance = page.getByTestId(
            'consolidation-trial_balance-table',
        );
        await expect(trialBalance).toBeVisible();
        await expect(
            trialBalance.getByTestId('consolidation-entity-column'),
        ).toHaveCount(2);
        await expect(
            trialBalance.getByRole('columnheader', { name: 'Eliminasi' }),
        ).toBeVisible();
        await expect(
            trialBalance.getByRole('columnheader', { name: 'Konsolidasi' }),
        ).toBeVisible();
        await expect(
            trialBalance.getByTestId('consolidation-row-33000'),
        ).toBeVisible();
        await expect(
            trialBalance.getByTestId('consolidation-row-34000'),
        ).toBeVisible();
        await expect(
            trialBalance.getByTestId('consolidation-row-total'),
        ).toBeVisible();
        // TB seimbang: baris Total menampilkan 0,00, bukan tanda pisah.
        await expect(
            trialBalance.getByTestId('consolidation-total-total'),
        ).toHaveText('0,00');
        const totals = page.getByTestId('consolidation-tb-totals');
        await expect(totals).toBeVisible();
        await expect(
            totals.getByTestId('consolidation-tb-total-debit'),
        ).not.toHaveText('-');
        await expect(
            totals.getByTestId('consolidation-tb-total-credit'),
        ).not.toHaveText('-');
        await expect(
            totals.getByTestId('consolidation-tb-balance-difference'),
        ).toHaveText('0,00');

        await page.getByRole('tab', { name: 'Laba Rugi', exact: true }).click();
        const income = page.getByTestId('consolidation-income_statement-table');
        await expect(income).toBeVisible();
        await expect(
            income.getByTestId('consolidation-row-net-income-owners'),
        ).toBeVisible();
        await expect(
            income.getByTestId('consolidation-row-net-income-nci'),
        ).toBeVisible();
        await expect(
            income.getByTestId('consolidation-total-net-income-nci'),
        ).not.toHaveText('-');

        await page.getByRole('tab', { name: 'Neraca', exact: true }).click();
        const sheet = page.getByTestId('consolidation-balance_sheet-table');
        await expect(sheet).toBeVisible();
        await expect(
            sheet.getByTestId('consolidation-row-33000'),
        ).toBeVisible();
        await expect(
            sheet.getByTestId('consolidation-row-34000'),
        ).toBeVisible();
        await expect(
            sheet.getByTestId('consolidation-row-liabilities-and-equity'),
        ).toBeVisible();
        await expect(
            sheet.getByTestId('consolidation-total-total-assets'),
        ).toBeVisible();
    });

    test('membuat run konsolidasi baru lewat dialog dan membukanya dengan ulid', async ({
        page,
    }) => {
        await openRun(page, fixture.readRunUlid);

        await page
            .getByRole('button', { name: 'Konsolidasi Baru', exact: true })
            .click();
        const dialogName = 'Run Konsolidasi Baru';
        const dialog = page.getByRole('dialog', { name: dialogName });
        await expect(dialog).toBeVisible();

        await pickAsyncOption(
            page,
            dialogName,
            'Perusahaan induk',
            fixture.parentCode,
        );
        await pickAsyncOption(
            page,
            dialogName,
            'Tahun fiskal',
            fixture.fiscalYearName,
        );
        await dialog
            .getByPlaceholder('Pilih tanggal posisi')
            .fill(toRegionalDate(fixture.createAsOfDate));
        await pickAsyncOption(page, dialogName, 'Mata uang pelaporan', 'IDR');

        const created = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/consolidation-runs') &&
                r.request().method() === 'POST',
            { timeout: 30000 },
        );
        await dialog
            .getByRole('button', { name: 'Jalankan Konsolidasi' })
            .click();
        const response = await created;
        await expectResponseOk(response);
        expect(response.status()).toBe(201);

        const body = (await response.json()) as { data: { ulid: string } };
        expect(body.data.ulid).toHaveLength(26);
        await expect(page).toHaveURL(new RegExp(`run=${body.data.ulid}`));
        await expect(dialog).toBeHidden();
        await expect(
            page.getByTestId('consolidation-rate-snapshots-table'),
        ).toBeVisible();
    });

    test('dialog eliminasi manual: tambah lalu hapus, dengan reset penuh tiap dibuka', async ({
        page,
    }) => {
        await openRun(page, fixture.eliminationRunUlid);

        const dialogName = 'Eliminasi Manual';
        await page
            .getByRole('button', { name: 'Eliminasi Manual', exact: true })
            .click();
        const dialog = page.getByRole('dialog', { name: dialogName });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByTestId('consolidation-manual-eliminations'),
        ).toContainText('Belum ada eliminasi manual');

        await dialog.getByRole('combobox', { name: 'Jenis eliminasi' }).click();
        await page.getByRole('option', { name: 'Lainnya' }).click();
        await pickAsyncOption(page, dialogName, 'Akun debit', '41000');
        await pickAsyncOption(page, dialogName, 'Akun kredit', '51000');
        await dialog.getByLabel('Nominal').fill('100000.00');

        const added = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(
                        `/api/consolidation-runs/${fixture.eliminationRunUlid}/eliminations`,
                    ) && r.request().method() === 'POST',
            { timeout: 30000 },
        );
        await dialog.getByRole('button', { name: 'Tambah Eliminasi' }).click();
        const addResponse = await added;
        await expectResponseOk(addResponse);
        expect(addResponse.status()).toBe(201);

        const list = dialog.getByTestId('consolidation-manual-eliminations');
        await expect(list).toContainText('41000 / 51000');
        await expect(dialog.getByLabel('Nominal')).toHaveValue('');

        const removed = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/consolidation-runs/${fixture.eliminationRunUlid}/eliminations/`,
                    ) && r.request().method() === 'DELETE',
            { timeout: 30000 },
        );
        await dialog.getByRole('button', { name: 'Hapus eliminasi' }).click();
        await expectResponseOk(await removed);
        await expect(list).toContainText('Belum ada eliminasi manual');

        await dialog.getByRole('button', { name: 'Tutup' }).click();
        await expect(dialog).toBeHidden();

        await page
            .getByRole('button', { name: 'Eliminasi Manual', exact: true })
            .click();
        await expect(dialog).toBeVisible();
        await expect(dialog.getByLabel('Nominal')).toHaveValue('');
    });

    test('tombol Hitung Ulang memuat ulang run yang belum terkunci', async ({
        page,
    }) => {
        await openRun(page, fixture.eliminationRunUlid);

        const recomputed = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(
                        `/api/consolidation-runs/${fixture.eliminationRunUlid}/recompute`,
                    ) && r.request().method() === 'POST',
            { timeout: 30000 },
        );
        await page
            .getByRole('button', { name: 'Hitung Ulang', exact: true })
            .click();
        await expectResponseOk(await recomputed);
        await expect(
            page.getByTestId('consolidation-run-status'),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Hitung Ulang', exact: true }),
        ).toBeEnabled();
    });

    test('tombol ekspor Excel dan PDF memanggil endpoint ekspor run', async ({
        page,
    }) => {
        test.setTimeout(90000);
        await openRun(page, fixture.readRunUlid);

        const excel = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/consolidation-runs/${fixture.readRunUlid}/export`,
                    ) &&
                r.url().includes('format=xlsx') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.getByRole('button', { name: 'Ekspor Excel' }).click();
        const excelResponse = await excel;
        await expectResponseOk(excelResponse);
        const excelBody = (await excelResponse.json()) as {
            url: string;
            filename: string;
        };
        expect(excelBody.filename).toMatch(
            /^consolidation_trial_balance_.*\.xlsx$/,
        );

        await page.getByRole('tab', { name: 'Neraca', exact: true }).click();
        const pdf = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/consolidation-runs/${fixture.readRunUlid}/export`,
                    ) &&
                r.url().includes('format=pdf') &&
                r.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.getByRole('button', { name: 'Ekspor PDF' }).click();
        const pdfResponse = await pdf;
        await expectResponseOk(pdfResponse);
        const pdfBody = (await pdfResponse.json()) as { filename: string };
        expect(pdfBody.filename).toMatch(
            /^consolidation_balance_sheet_.*\.pdf$/,
        );
    });

    test('di ponsel laporan tetap tabel dengan scroll horizontal tanpa meluap halaman', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openRun(page, fixture.readRunUlid);

        await expect(
            page.getByTestId('consolidation-trial_balance-table'),
        ).toBeVisible();
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
    });
});
