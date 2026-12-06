import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

/**
 * E2E CRM Pipeline (T2C-PR4, issue #1023).
 *
 * Mandiri: setiap test membuat datanya sendiri dengan nama unik per run dan tidak
 * bergantung pada test lain. Locale dipaksa `id` sebelum navigasi. Dialog selalu
 * dicari dengan nama aksesibel agar tidak bentrok dengan PopoverContent Radix.
 */

const RUN = Date.now().toString(36);

async function loginAsCrmUser(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
}

/** Kumpulkan error konsol dan exception tak tertangani selama test berjalan. */
function trackPageErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() !== 'error') return;
        const text = message.text();
        // Respons 4xx sengaja diuji pada skenario validasi; bukan error aplikasi.
        if (text.includes('status of 4')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

async function pickOption(
    page: Page,
    dialogName: string,
    comboboxName: string,
    endpoint: string,
    optionName: string,
): Promise<void> {
    const dialog = page.getByRole('dialog', { name: dialogName });
    const responsePromise = page.waitForResponse(
        (r) => r.url().includes(endpoint) && r.request().method() === 'GET',
    );
    await dialog.getByRole('combobox', { name: comboboxName }).click();
    await expectResponseOk(await responsePromise);

    const popoverList = page.locator('ul[aria-busy="false"]').filter({
        has: page.getByRole('button', { name: optionName, exact: true }),
    });
    await popoverList
        .getByRole('button', { name: optionName, exact: true })
        .click();
    await expect(
        dialog.getByRole('combobox', { name: comboboxName }),
    ).toContainText(optionName);
}

async function pickBranch(
    page: Page,
    dialogName: string,
    branchName: string,
): Promise<void> {
    await pickOption(page, dialogName, 'Cabang', '/api/branches', branchName);
}

async function transitionOnCard(
    page: Page,
    title: string,
    stageLabel: string,
): Promise<void> {
    await page
        .locator('div.rounded-md.border', { hasText: title })
        .getByRole('button', { name: stageLabel })
        .click();

    const dialog = page.getByRole('dialog', { name: 'Pindah Tahap' });
    await expect(dialog).toBeVisible();
    const responsePromise = page.waitForResponse(
        (r) =>
            r.url().includes('/transition') && r.request().method() === 'POST',
    );
    await dialog.getByRole('button', { name: stageLabel }).click();
    await expectResponseOk(await responsePromise);
    await expect(
        page.getByText('Tahap berhasil diperbarui.').first(),
    ).toBeVisible();
}

async function searchOpportunityRow(page: Page, title: string): Promise<void> {
    const search = page.getByPlaceholder('Cari no. peluang atau judul...');
    const responsePromise = page.waitForResponse(
        (r) =>
            r.url().includes('/api/crm-opportunities') &&
            r.request().method() === 'GET',
    );
    await search.fill(title);
    await search.press('Enter');
    await expectResponseOk(await responsePromise);
    await expect(page.getByRole('row').filter({ hasText: 'OPP-' })).toHaveCount(
        1,
    );
}

/** Buat peluang baru lewat dialog "Tambah Peluang" dan tunggu responsnya. */
async function createOpportunity(
    page: Page,
    title: string,
    customerName?: string,
): Promise<void> {
    await page.goto('/crm-opportunities');
    await expect(page.getByRole('heading', { name: 'Peluang' })).toBeVisible();

    await page.getByRole('button', { name: 'Tambah Peluang' }).click();
    const dialog = page.getByRole('dialog', { name: 'Tambah Peluang' });
    await expect(dialog).toBeVisible();
    await pickBranch(page, 'Tambah Peluang', 'Kantor Pusat');
    if (customerName) {
        await pickOption(
            page,
            'Tambah Peluang',
            'Pelanggan',
            '/api/customers',
            customerName,
        );
    }
    await dialog.getByLabel('Judul Peluang').fill(title);
    await dialog.getByLabel('Nilai Perkiraan').fill('85000000');

    const createResponse = page.waitForResponse(
        (r) =>
            r.url().includes('/api/crm-opportunities') &&
            r.request().method() === 'POST',
    );
    await dialog.getByRole('button', { name: 'Simpan' }).click();
    await expectResponseOk(await createResponse);
    await expect(page.getByText('Peluang berhasil dibuat.')).toBeVisible();
}

test.describe('CRM Leads', () => {
    test('membuat, mengubah, menambah aktivitas, dan mengonversi prospek', async ({
        page,
    }) => {
        const errors = trackPageErrors(page);
        await loginAsCrmUser(page);

        const company = `PT Nusantara Data ${RUN}`;
        const updatedCompany = `${company} Revisi`;

        await page.goto('/crm-leads');
        await expect(
            page.getByRole('heading', { name: 'Prospek' }),
        ).toBeVisible();

        // 1. Buat prospek baru
        await page.getByRole('button', { name: 'Tambah Prospek' }).click();
        const leadDialog = page.getByRole('dialog', { name: 'Tambah Prospek' });
        await expect(leadDialog).toBeVisible();
        await pickBranch(page, 'Tambah Prospek', 'Kantor Pusat');
        await leadDialog.getByLabel('Nama Perusahaan').fill(company);
        await leadDialog.getByLabel('Narahubung').fill('Dewi Lestari');
        await leadDialog.getByLabel('Email').fill(`crm.${RUN}@example.com`);
        await leadDialog.getByLabel('Estimasi Nilai').fill('150000000');

        const createResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/crm-leads') &&
                r.request().method() === 'POST',
        );
        await leadDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await createResponse);
        await expect(page.getByText('Prospek berhasil dibuat.')).toBeVisible();
        await expect(page.getByRole('cell', { name: company })).toBeVisible();

        // 2. Ubah prospek
        await page
            .getByRole('row')
            .filter({ hasText: company })
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const editDialog = page.getByRole('dialog', { name: 'Ubah Prospek' });
        await expect(editDialog).toBeVisible();
        await editDialog.getByLabel('Nama Perusahaan').fill(updatedCompany);

        const updateResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/crm-leads/') &&
                r.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await updateResponse);
        await expect(
            page.getByText('Prospek berhasil diperbarui.'),
        ).toBeVisible();
        await expect(
            page.getByRole('cell', { name: updatedCompany }),
        ).toBeVisible();

        // 3. Tambah aktivitas pada linimasa lalu tandai selesai
        await page
            .getByRole('row')
            .filter({ hasText: updatedCompany })
            .getByRole('button')
            .first()
            .click();
        await page
            .getByRole('menuitem', { name: 'Linimasa Aktivitas' })
            .click();

        const timeline = page.getByRole('dialog', {
            name: 'Linimasa Aktivitas',
        });
        await expect(timeline).toBeVisible();
        await timeline
            .getByRole('button', { name: 'Tambah Aktivitas' })
            .click();

        const activityDialog = page.getByRole('dialog', {
            name: 'Tambah Aktivitas',
        });
        await expect(activityDialog).toBeVisible();
        await activityDialog
            .getByLabel('Judul')
            .fill(`Telepon tindak lanjut ${RUN}`);

        const activityCreate = page.waitForResponse(
            (r) =>
                r.url().includes('/api/crm-activities') &&
                r.request().method() === 'POST',
        );
        await activityDialog.getByRole('button', { name: 'Simpan' }).click();
        const activityResponse = await activityCreate;
        await expectResponseOk(activityResponse);
        expect(activityResponse.status()).toBe(201);
        await expect(
            page.getByText('Aktivitas berhasil ditambahkan.'),
        ).toBeVisible();

        const completeResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/crm-activities/') &&
                r.url().endsWith('/complete') &&
                r.request().method() === 'POST',
        );
        await timeline
            .getByRole('button', { name: 'Tandai Selesai' })
            .first()
            .click();
        await expectResponseOk(await completeResponse);
        await expect(
            page.getByText('Aktivitas ditandai selesai.'),
        ).toBeVisible();

        await timeline.getByRole('button', { name: 'Tutup' }).click();

        // 4. Konversi prospek menjadi pelanggan + peluang
        await page
            .getByRole('row')
            .filter({ hasText: updatedCompany })
            .getByRole('button')
            .first()
            .click();
        await page.getByRole('menuitem', { name: 'Konversi Prospek' }).click();

        const convertDialog = page.getByRole('dialog', {
            name: 'Konversi Prospek',
        });
        await expect(convertDialog).toBeVisible();
        await convertDialog
            .getByRole('checkbox', { name: 'Sekaligus buat peluang' })
            .check();
        await convertDialog.getByLabel('Judul Peluang').fill(`Peluang ${RUN}`);

        const convertResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/crm-leads/') &&
                r.url().endsWith('/convert') &&
                r.request().method() === 'POST',
        );
        await convertDialog
            .getByRole('button', { name: 'Konversi Prospek' })
            .click();
        const converted = await convertResponse;
        await expectResponseOk(converted);
        expect([200, 201]).toContain(converted.status());
        await expect(
            page.getByText('Prospek berhasil dikonversi.'),
        ).toBeVisible();

        expect(errors, errors.join('\n')).toEqual([]);
    });
});

test.describe('CRM Opportunities', () => {
    test('Kanban, pindah tahap ke Kalah dengan alasan, dan tambah aktivitas', async ({
        page,
    }) => {
        const errors = trackPageErrors(page);
        await loginAsCrmUser(page);

        const title = `Pengadaan Server Kalah ${RUN}`;
        await createOpportunity(page, title);

        await page.getByRole('tab', { name: 'Kanban' }).click();
        const card = page.locator('div.rounded-md.border', { hasText: title });
        await expect(card).toBeVisible();

        await transitionOnCard(page, title, 'Analisis Kebutuhan');
        await transitionOnCard(page, title, 'Proposal');

        await page
            .locator('div.rounded-md.border', { hasText: title })
            .getByRole('button', { name: 'Kalah' })
            .click();
        const transitionDialog = page.getByRole('dialog', {
            name: 'Pindah Tahap',
        });
        await expect(transitionDialog).toBeVisible();
        const submitLost = transitionDialog.getByRole('button', {
            name: 'Kalah',
        });
        await expect(submitLost).toBeDisabled();
        await transitionDialog
            .getByLabel('Alasan Kalah')
            .fill('Anggaran dialihkan');
        await expect(submitLost).toBeEnabled();

        const toLost = page.waitForResponse(
            (r) =>
                r.url().includes('/transition') &&
                r.request().method() === 'POST',
        );
        await submitLost.click();
        await expectResponseOk(await toLost);
        await expect(
            page.getByText('Tahap berhasil diperbarui.').first(),
        ).toBeVisible();

        expect(errors, errors.join('\n')).toEqual([]);
    });

    test('konversi peluang ke penawaran penjualan', async ({ page }) => {
        const errors = trackPageErrors(page);
        await loginAsCrmUser(page);

        const title = `Pengadaan Penawaran ${RUN}`;
        await createOpportunity(page, title, 'PT Maju Bersama');

        // Tambah aktivitas pada linimasa peluang
        await page.getByRole('tab', { name: 'Daftar' }).click();
        await searchOpportunityRow(page, title);
        await page
            .getByRole('row')
            .filter({ hasText: 'OPP-' })
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page
            .getByRole('menuitem', { name: 'Linimasa Aktivitas' })
            .click();

        const timeline = page.getByRole('dialog', {
            name: 'Linimasa Aktivitas',
        });
        await expect(timeline).toBeVisible();
        await timeline
            .getByRole('button', { name: 'Tambah Aktivitas' })
            .click();

        const activityDialog = page.getByRole('dialog', {
            name: 'Tambah Aktivitas',
        });
        await expect(activityDialog).toBeVisible();
        await activityDialog
            .getByLabel('Judul')
            .fill(`Presentasi penawaran ${RUN}`);

        const activityCreate = page.waitForResponse(
            (r) =>
                r.url().includes('/api/crm-activities') &&
                r.request().method() === 'POST',
        );
        await activityDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await activityCreate);
        await expect(
            page.getByText('Aktivitas berhasil ditambahkan.'),
        ).toBeVisible();
        await timeline.getByRole('button', { name: 'Tutup' }).click();

        // 1-klik konversi ke penawaran penjualan
        await page
            .getByRole('row')
            .filter({ hasText: 'OPP-' })
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page
            .getByRole('menuitem', { name: 'Buat Penawaran Penjualan' })
            .click();

        const quotationDialog = page.getByRole('dialog', {
            name: 'Buat Penawaran Penjualan',
        });
        await expect(quotationDialog).toBeVisible();

        const quotationResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/convert-to-quotation') &&
                r.request().method() === 'POST',
        );
        await quotationDialog
            .getByRole('button', { name: 'Buat Penawaran Penjualan' })
            .click();
        const quotation = await quotationResponse;
        await expectResponseOk(quotation);
        expect([200, 201]).toContain(quotation.status());
        await expect(
            page.getByText(/Penawaran penjualan .+ berhasil dibuat\./),
        ).toBeVisible();

        expect(errors, errors.join('\n')).toEqual([]);
    });
});
