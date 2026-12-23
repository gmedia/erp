import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { login } from '../helpers';
import {
    BILLING_EXPECTED,
    BILLING_PASSWORD,
    createBillingFixture,
    uniqueBillingToken,
    type BillingFixture,
} from './billing-fixture';

/**
 * E2E Penagihan, Pengakuan PSAK 115, dan Laporan Profitabilitas Proyek (T4C-PR6, #1120).
 *
 * Setiap test MANDIRI: fixture (cabang, pelanggan, proyek, timesheet disetujui, milestone tercapai, biaya
 * aktual) dibuat sendiri dengan token unik. URL memakai `ulid`; dialog dan panel di-scope dengan
 * `getByRole(..., { name })`; tidak ada nama cabang yang di-hardcode.
 */

const SHOTS_DIR = process.env.E2E_SHOTS_DIR;

async function useIndonesian(page: Page, appearance?: 'dark'): Promise<void> {
    await page.addInitScript((mode) => {
        localStorage.setItem('app_locale', 'id');
        if (mode) localStorage.setItem('appearance', mode);
    }, appearance);
}

async function loginAs(page: Page, fixture: BillingFixture): Promise<void> {
    await login(page, fixture.userEmail, BILLING_PASSWORD, {
        requireDashboard: false,
    });
}

async function openProject(page: Page, fixture: BillingFixture): Promise<void> {
    await page.goto(`/projects/${fixture.projectUlid}`);
    await expect(page.getByTestId('project-number-badge')).toHaveText(
        fixture.projectNumber,
    );
}

async function shot(page: Page, file: string): Promise<void> {
    if (!SHOTS_DIR) return;
    mkdirSync(SHOTS_DIR, { recursive: true });
    await page.screenshot({ path: `${SHOTS_DIR}/${file}` });
}

test.describe('Penagihan Proyek', () => {
    test.beforeEach(async ({ page }) => {
        await useIndonesian(page);
    });

    test('wizard Waktu & Bahan menagih jam disetujui, membuat faktur draf, dan menautkan ke Faktur Pelanggan', async ({
        page,
    }) => {
        const fixture = createBillingFixture(
            uniqueBillingToken(),
            'time_and_material',
        );
        await loginAs(page, fixture);
        await openProject(page, fixture);

        await page.getByTestId('open-billing-wizard').click();
        const dialog = page.getByRole('dialog', { name: 'Tagih Proyek' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId('billing-wizard-mode')).toHaveText(
            'Waktu & Bahan',
        );
        // User project.bill tanpa tax_master tidak memicu 403 /api/tax-groups: tidak ada banner galat.
        await expect(dialog.getByRole('alert')).toHaveCount(0);
        await expect(
            dialog.getByRole('checkbox', { name: /2026-02-02|02\/02\/2026/ }),
        ).toBeChecked();
        await expect(dialog.getByTestId('billing-wizard-total')).toContainText(
            '2.000.000',
        );
        await shot(page, 'project-billing-wizard-desktop-light.png');

        const billed = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/projects/${fixture.projectUlid}/bill`) &&
                r.request().method() === 'POST',
        );
        await dialog.getByTestId('billing-wizard-submit').click();
        const response = await billed;
        expect(response.status()).toBe(201);
        const invoice = (
            (await response.json()) as { data: { invoice_number: string } }
        ).data;

        await expect(dialog.getByTestId('billing-wizard-result')).toBeVisible();
        const link = dialog.getByTestId('billing-wizard-invoice-link');
        await expect(link).toHaveText(invoice.invoice_number);
        await expect(link).toHaveAttribute(
            'href',
            `/customer-invoices?search=${encodeURIComponent(invoice.invoice_number)}`,
        );

        // Penagihan kedua tidak menemukan item layak tagih (anti double-billing).
        await dialog.getByRole('button', { name: 'Tutup' }).click();
        await page.getByTestId('open-billing-wizard').click();
        const again = page.getByRole('dialog', { name: 'Tagih Proyek' });
        await expect(
            again.getByText('Tidak ada jam timesheet disetujui'),
        ).toBeVisible();
        await expect(again.getByTestId('billing-wizard-submit')).toBeDisabled();
    });

    test('wizard Milestone menagih termin tercapai dan menampilkan tautan faktur', async ({
        page,
    }) => {
        const fixture = createBillingFixture(uniqueBillingToken(), 'milestone');
        await loginAs(page, fixture);
        await openProject(page, fixture);

        await page.getByTestId('open-billing-wizard').click();
        const dialog = page.getByRole('dialog', { name: 'Tagih Proyek' });
        await expect(dialog.getByTestId('billing-wizard-mode')).toHaveText(
            'Termin (Milestone)',
        );
        await expect(
            dialog.getByRole('checkbox', {
                name: `Termin Awal ${fixture.token}`,
            }),
        ).toBeChecked();
        await expect(dialog.getByTestId('billing-wizard-total')).toContainText(
            '5.000.000',
        );

        const billed = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/projects/${fixture.projectUlid}/bill`) &&
                r.request().method() === 'POST',
        );
        await dialog.getByTestId('billing-wizard-submit').click();
        expect((await billed).status()).toBe(201);
        await expect(
            dialog.getByTestId('billing-wizard-invoice-link'),
        ).toHaveAttribute('href', /^\/customer-invoices\?search=INV-/);
    });

    test('ponsel 390px: wizard muat di layar tanpa scroll horizontal dan tombol buat faktur terjangkau', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const fixture = createBillingFixture(uniqueBillingToken(), 'milestone');
        await loginAs(page, fixture);
        await openProject(page, fixture);

        await page.getByTestId('open-billing-wizard').click();
        const dialog = page.getByRole('dialog', { name: 'Tagih Proyek' });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('checkbox', {
                name: `Termin Awal ${fixture.token}`,
            }),
        ).toBeChecked();

        const box = await dialog.boundingBox();
        expect(box, 'dialog harus terukur').not.toBeNull();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.x + box!.width).toBeLessThanOrEqual(390);

        const submit = dialog.getByTestId('billing-wizard-submit');
        await submit.scrollIntoViewIfNeeded();
        await expect(submit).toBeInViewport();
        await expect(submit).toBeEnabled();

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);
    });
});

test.describe('Pengakuan Pendapatan PSAK 115', () => {
    test.beforeEach(async ({ page }) => {
        await useIndonesian(page);
    });

    test('panel mengakui pendapatan periode, menampilkan persentase penyelesaian, dan tautan jurnal', async ({
        page,
    }) => {
        const fixture = createBillingFixture(uniqueBillingToken(), 'milestone');
        await loginAs(page, fixture);
        await openProject(page, fixture);

        await page.getByTestId('open-recognition-drawer').click();
        const drawer = page.getByRole('dialog', {
            name: 'Pengakuan Pendapatan (PSAK 115)',
        });
        await expect(drawer).toBeVisible();
        await expect(drawer.getByTestId('recognition-history')).toContainText(
            'Belum ada pendapatan yang diakui',
        );

        await drawer
            .getByRole('textbox', { name: 'Tanggal pengakuan' })
            .fill('2026-02-28');
        await drawer
            .getByLabel('Estimasi total biaya (opsional)')
            .fill('50000000');

        const recognized = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(
                        `/api/projects/${fixture.projectUlid}/revenue-recognitions`,
                    ) && r.request().method() === 'POST',
        );
        await drawer.getByTestId('recognition-submit').click();
        const response = await recognized;
        expect(response.status()).toBe(201);
        const data = (
            (await response.json()) as {
                data: {
                    completion_percentage: string;
                    period_recognized_revenue: string;
                    actual_cost_to_date: string;
                };
            }
        ).data;

        // 10.000.000 biaya aktual / 50.000.000 estimasi = 20% dari kontrak 100.000.000 = 20.000.000.
        expect(Number(data.completion_percentage)).toBe(
            Number(BILLING_EXPECTED.expectedCompletionPercent),
        );
        expect(data.period_recognized_revenue).toBe(
            BILLING_EXPECTED.expectedRecognized,
        );
        expect(data.actual_cost_to_date).toBe(BILLING_EXPECTED.actualCost);

        const result = drawer.getByTestId('recognition-result');
        await expect(result).toBeVisible();
        // Nomor jurnal tampil di banner konfirmasi (bukan "-"): respons POST memuat relasi journalEntry.
        const resultLink = result.getByTestId('recognition-journal-link');
        await expect(resultLink).toHaveText(/^[A-Z]{2,}-\d{4}-\d+$/);
        await expect(resultLink).toHaveAttribute(
            'href',
            /^\/journal-entries\?search=[A-Z]{2,}-/,
        );
        await expect(
            drawer.getByTestId('recognition-completion'),
        ).toContainText('20,00');
        const journalLink = drawer
            .getByTestId('recognition-journal-link')
            .first();
        await expect(journalLink).toHaveAttribute(
            'href',
            /^\/journal-entries\?search=/,
        );
        await expect(drawer.getByTestId('recognition-row')).toHaveCount(1);

        // Pengakuan ulang pada periode yang sama ditolak backend dengan pesan galat inline.
        const rejected = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(
                        `/api/projects/${fixture.projectUlid}/revenue-recognitions`,
                    ) && r.request().method() === 'POST',
        );
        await drawer.getByTestId('recognition-submit').click();
        expect((await rejected).status()).toBe(422);
        await expect(drawer.getByRole('alert')).toBeVisible();
    });
});

test.describe('Laporan Profitabilitas Proyek', () => {
    test('menampilkan KPI, baris proyek, tautan ke detail, dan tombol ekspor Excel dan CSV', async ({
        page,
    }) => {
        await useIndonesian(page);
        const fixture = createBillingFixture(uniqueBillingToken(), 'milestone');
        await loginAs(page, fixture);

        const loaded = page.waitForResponse(
            (r) =>
                r.url().includes('/api/reports/project-profitability?') &&
                r.request().method() === 'GET',
        );
        await page.goto(
            `/reports/project-profitability?search=${encodeURIComponent(fixture.projectNumber)}`,
        );
        const response = await loaded;
        expect(response.status()).toBe(200);
        const body = (await response.json()) as {
            summary: {
                totals: { total_actual_cost: string; project_count: number };
            };
        };
        expect(body.summary.totals.project_count).toBe(1);
        expect(body.summary.totals.total_actual_cost).toBe(
            BILLING_EXPECTED.actualCost,
        );

        await expect(
            page.getByRole('heading', {
                level: 1,
                name: 'Profitabilitas Proyek',
            }),
        ).toBeVisible();
        const kpis = page.getByTestId('project-profitability-kpis');
        await expect(kpis).toBeVisible();
        await expect(kpis).toContainText('Total Nilai Kontrak');
        await expect(kpis).toContainText('Margin Kotor');
        await expect(
            page.getByTestId('page-size-select').first(),
        ).toContainText('15');

        const link = page.getByTestId('project-profitability-link');
        await expect(link).toHaveText(fixture.projectNumber);
        await expect(link).toHaveAttribute(
            'href',
            `/projects/${fixture.projectUlid}`,
        );
        await shot(page, 'project-profitability-desktop-light.png');

        const excel = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/reports/project-profitability/export') &&
                r.request().method() === 'POST',
        );
        await page.getByTestId('export-button').click();
        const excelResponse = await excel;
        expect(excelResponse.status()).toBe(200);
        expect(
            ((await excelResponse.json()) as { filename: string }).filename,
        ).toMatch(/\.xlsx$/);

        const csv = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/reports/project-profitability/export') &&
                r.request().method() === 'POST',
        );
        await page.getByTestId('export-csv-button').click();
        const csvResponse = await csv;
        expect(csvResponse.status()).toBe(200);
        expect(
            ((await csvResponse.json()) as { filename: string }).filename,
        ).toMatch(/\.csv$/);
    });

    test('mode gelap desktop menampilkan KPI dan tabel terbaca', async ({
        page,
    }) => {
        await useIndonesian(page, 'dark');
        const fixture = createBillingFixture(uniqueBillingToken(), 'milestone');
        await loginAs(page, fixture);

        await page.goto(
            `/reports/project-profitability?search=${encodeURIComponent(fixture.projectNumber)}`,
        );
        await expect(
            page.getByTestId('project-profitability-kpis'),
        ).toBeVisible();
        await expect(
            page.getByTestId('project-profitability-link'),
        ).toBeVisible();
        await expect(page.locator('html')).toHaveClass(/dark/);
        await shot(page, 'project-profitability-desktop-dark.png');
    });

    test('ponsel 390px tetap berupa tabel dan halaman tanpa scroll horizontal', async ({
        page,
    }) => {
        await useIndonesian(page);
        await page.setViewportSize({ width: 390, height: 844 });
        const fixture = createBillingFixture(uniqueBillingToken(), 'milestone');
        await loginAs(page, fixture);

        await page.goto(
            `/reports/project-profitability?search=${encodeURIComponent(fixture.projectNumber)}`,
        );
        await expect(
            page.getByTestId('project-profitability-kpis'),
        ).toBeVisible();
        await expect(
            page.getByTestId('project-profitability-link'),
        ).toBeVisible();
        // Laporan satu-satunya halaman yang tetap TABEL di ponsel; bukan daftar kartu.
        await expect(page.getByRole('table')).toBeVisible();
        await expect(page.getByTestId('mobile-card-list')).toHaveCount(0);
        await expect(page.locator('html')).not.toHaveClass(/dark/);

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(
            overflow,
            'halaman tidak boleh scroll horizontal',
        ).toBeLessThanOrEqual(0);
        await shot(page, 'project-profitability-mobile-light.png');
    });
});
