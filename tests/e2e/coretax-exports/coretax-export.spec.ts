import { expect, Page, test } from '@playwright/test';
import { apiGet, sendJson } from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * Ekspor Coretax (T1A-PR8, #986) dan gerbang U6. Setiap test memakai template seed yang
 * BELUM disetujui U6 (`consultant_approved_at = null`), dengan satu template per test
 * approval, sehingga test tidak bergantung pada urutan atau data test lain.
 *
 * Catatan: persetujuan U6 bersifat permanen di DB testing. Itu sebabnya test approval hanya
 * memakai template `CTX-BUPOT-PPH-CSV-2026` dan tidak ada test lain yang memerlukannya
 * dalam keadaan belum disetujui.
 */

const TEMPLATE_GATED = 'CTX-VAT-IN-CSV-2026';
const TEMPLATE_APPROVE = 'CTX-BUPOT-PPH-CSV-2026';
const CURRENT_YEAR = new Date().getFullYear();

interface TemplateRow {
    ulid: string;
    code: string;
    export_type: string;
    is_u6_approved: boolean;
}

async function loginIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function findTemplate(page: Page, code: string): Promise<TemplateRow> {
    const list = await apiGet<{ data: TemplateRow[] }>(
        page,
        '/api/coretax-export-templates',
    );
    const template = list.data.find((row) => row.code === code);
    expect(template, `template ${code} harus ada dari seeder`).toBeDefined();

    return template as TemplateRow;
}

test.describe('Ekspor Coretax: gerbang U6', () => {
    test('tab Templat & U6 menampilkan status belum disetujui', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('tab', { name: 'Templat & U6' }).click();
        await expect(page.getByText(TEMPLATE_GATED).first()).toBeVisible();
        await expect(
            page.getByText('U6 belum disetujui').first(),
        ).toBeVisible();
    });

    test('produksi diblokir saat templat belum U6 (API 422)', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const template = await findTemplate(page, TEMPLATE_GATED);
        expect(template.is_u6_approved).toBe(false);

        const branches = await apiGet<{ data: Array<{ id: number }> }>(
            page,
            '/api/branches?per_page=1',
        );
        const branchId = branches.data[0].id;

        const { status, json } = await sendJson(
            page,
            'POST',
            '/api/coretax-exports',
            {
                branch_id: branchId,
                export_type: template.export_type,
                coretax_export_template_id: template.ulid,
                tax_period_month: 1,
                tax_period_year: CURRENT_YEAR,
                is_simulation: false,
            },
        );

        expect(status).toBe(422);
        expect(json.error_code).toBe('coretax_export.template_u6_required');
    });

    test('dialog batch mengunci mode produksi dan menampilkan peringatan U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await page.getByRole('option', { name: 'PPN masukan (CSV)' }).click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: /Faktur Pajak Masukan \(CSV\)/ })
            .first()
            .click();

        await expect(
            dialog.getByText('Templat belum disetujui (U6)'),
        ).toBeVisible();
        await expect(
            dialog.getByText(
                'Mode produksi terkunci sampai templat disetujui (U6).',
            ),
        ).toBeVisible();
    });
});

test.describe('Ekspor Coretax: batch simulasi', () => {
    test('batch simulasi berhasil dibuat walau templat belum U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const template = await findTemplate(page, TEMPLATE_GATED);
        const branches = await apiGet<{ data: Array<{ id: number }> }>(
            page,
            '/api/branches?per_page=1',
        );
        const branchId = branches.data[0].id;

        const { status, json } = await sendJson(
            page,
            'POST',
            '/api/coretax-exports',
            {
                branch_id: branchId,
                export_type: template.export_type,
                coretax_export_template_id: template.ulid,
                tax_period_month: 2,
                tax_period_year: CURRENT_YEAR,
                is_simulation: true,
            },
        );

        expect(status).toBe(202);
        expect((json.data as { is_simulation: boolean }).is_simulation).toBe(
            true,
        );
    });

    test('switch simulasi terkunci aktif saat templat belum U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await page.getByRole('option', { name: 'PPN masukan (CSV)' }).click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: /Faktur Pajak Masukan \(CSV\)/ })
            .first()
            .click();

        const simulationSwitch = dialog.getByRole('switch', {
            name: 'Simulasi',
        });
        await expect(simulationSwitch).toBeChecked();
        await expect(simulationSwitch).toBeDisabled();
    });

    test('batch simulasi dibuat lewat dialog UI dan muncul di daftar', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Cabang' }).click();
        await page.getByRole('listitem').first().getByRole('button').click();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await page.getByRole('option', { name: 'PPN masukan (CSV)' }).click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: /Faktur Pajak Masukan \(CSV\)/ })
            .first()
            .click();

        await dialog
            .getByRole('combobox', { name: 'Bulan masa pajak' })
            .click();
        await page.getByRole('option').first().click();

        await dialog
            .getByRole('combobox', { name: 'Tahun masa pajak' })
            .click();
        await page
            .getByRole('option', { name: String(CURRENT_YEAR), exact: true })
            .click();

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/coretax-exports') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();

        const response = await createResponse;
        expect(response.status()).toBe(202);
        await expect(dialog).toBeHidden();
    });
});

test.describe('Ekspor Coretax: persetujuan U6 templat', () => {
    test('dialog Setujui U6 menyimpan jejak konsultan', async ({ page }) => {
        await loginIndonesian(page);
        const template = await findTemplate(page, TEMPLATE_APPROVE);
        expect(template.is_u6_approved).toBe(false);

        await page.goto('/coretax-exports');
        await page.getByRole('tab', { name: 'Templat & U6' }).click();

        const card = page
            .locator('div.rounded-md.border', { hasText: TEMPLATE_APPROVE })
            .first();
        await expect(card).toBeVisible();
        await card.getByRole('button', { name: 'Setujui U6' }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Setujui templat ekspor (U6)',
        });
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Nama konsultan').fill('Konsultan Uji');
        await dialog.getByLabel('Referensi lisensi').fill('LIS-E2E-0001');
        await dialog.getByRole('button', { name: 'Kirim' }).click();

        await expect
            .poll(
                async () =>
                    (await findTemplate(page, TEMPLATE_APPROVE)).is_u6_approved,
            )
            .toBe(true);
    });
});
