import { expect, test, type Locator, type Page } from '@playwright/test';

import { login } from '../helpers';
import {
    createEssEdgeAccounts,
    createEssFixture,
    createEssNoBranchAccount,
    ESS_PASSWORD,
    uniqueToken,
    type EssFixture,
} from './fixture';

const ROUTE = '/ess';
const ULID_PATTERN = /^[0-9a-hjkmnp-tv-z]{26}$/i;

async function openEss(page: Page, email: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, email, ESS_PASSWORD);
    await page.goto(ROUTE);
}

async function openEssAs(page: Page): Promise<EssFixture> {
    const fixture = createEssFixture(uniqueToken());
    await openEss(page, fixture.email);
    await expect(
        page.getByRole('heading', { name: 'Layanan Mandiri Karyawan' }),
    ).toBeVisible();

    return fixture;
}

async function openTab(page: Page, name: string): Promise<void> {
    await page.getByRole('tab', { name, exact: true }).click();
}

/** Ketik tanggal regional dd/mm/yyyy pada kolom tanggal di dalam dialog. */
async function typeDate(
    dialog: Locator,
    label: string,
    day: string,
): Promise<void> {
    const input = dialog.getByRole('textbox', { name: label, exact: true });
    await input.fill(day);
    await input.blur();
}

function leaveDate(year: number, month: number, day: number): string {
    return `${String(day).padStart(2, '0')}/${String(month).padStart(2, '0')}/${year}`;
}

async function openRowDetail(page: Page, row: Locator): Promise<void> {
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
}

function postData(body: string | null): Record<string, unknown> {
    return JSON.parse(body ?? '{}') as Record<string, unknown>;
}

test.describe('Portal ESS (/ess)', () => {
    test('menampilkan lima tab dan label baris per halaman bawaan 15', async ({
        page,
    }) => {
        await openEssAs(page);

        for (const name of [
            'Absensi Saya',
            'Cuti Saya',
            'Lembur Saya',
            'Slip Gaji Saya',
            'Timesheet Saya',
        ]) {
            await expect(
                page.getByRole('tab', { name, exact: true }),
            ).toBeVisible();
        }

        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(
            page.getByTestId('page-size-select').first(),
        ).toContainText('15');
    });

    test('Absensi Saya: absen masuk lalu pulang tanpa mengirim employee_id', async ({
        page,
    }) => {
        await openEssAs(page);
        const card = page.getByTestId('ess-clock-card');
        const clockIn = card.getByRole('button', {
            name: 'Absen masuk',
            exact: true,
        });
        const clockOut = card.getByRole('button', {
            name: 'Absen pulang',
            exact: true,
        });

        await expect(
            card.getByText('Anda belum absen masuk hari ini.'),
        ).toBeVisible();
        await expect(clockIn).toBeEnabled();
        await expect(clockOut).toBeDisabled();

        const clockedIn = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/ess/attendance/clock-in') &&
                res.request().method() === 'POST',
        );
        await clockIn.click();
        const inResponse = await clockedIn;
        expect(inResponse.status()).toBe(201);
        expect(postData(inResponse.request().postData())).not.toHaveProperty(
            'employee_id',
        );

        await expect(card.getByText(/sudah absen masuk/)).toBeVisible();
        await expect(clockIn).toBeDisabled();
        await expect(clockOut).toBeEnabled();

        const clockedOut = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/ess/attendance/clock-out') &&
                res.request().method() === 'POST',
        );
        await clockOut.click();
        expect((await clockedOut).status()).toBe(200);

        await expect(
            card.getByText('Anda sudah absen masuk dan pulang hari ini.'),
        ).toBeVisible();
        await expect(clockOut).toBeDisabled();
        // Riwayat bulan berjalan memuat catatan hari ini.
        await expect(
            page.getByRole('row').filter({ hasText: 'Hadir' }).first(),
        ).toBeVisible();
    });

    test('Cuti Saya: kartu saldo, dialog ajukan memakai unggah chunk, lalu ajukan dan batalkan', async ({
        page,
    }) => {
        const fixture = await openEssAs(page);
        await openTab(page, 'Cuti Saya');

        await expect(page.getByTestId('ess-leave-balance-card')).toHaveCount(2);
        await expect(
            page
                .getByTestId('ess-leave-balance-card')
                .filter({ hasText: fixture.leaveTypeName }),
        ).toContainText('12');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Ajukan Cuti' });
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('input[type="file"]')).toHaveCount(1);

        await dialog.getByRole('combobox', { name: 'Jenis cuti' }).click();
        await page
            .getByRole('option', { name: fixture.leaveTypeName, exact: true })
            .click();
        await typeDate(dialog, 'Tanggal mulai', leaveDate(fixture.year, 3, 10));
        await typeDate(
            dialog,
            'Tanggal selesai',
            leaveDate(fixture.year, 3, 11),
        );
        await dialog.getByLabel('Alasan').fill('Keperluan keluarga');

        const created = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/ess/leave-requests') &&
                res.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Kirim pengajuan', exact: true })
            .click();
        const createdResponse = await created;
        expect(createdResponse.status()).toBe(201);
        expect(
            postData(createdResponse.request().postData()),
        ).not.toHaveProperty('employee_id');
        const body = (await createdResponse.json()) as {
            data: { ulid: string; request_number: string };
        };
        expect(body.data.ulid).toMatch(ULID_PATTERN);

        const row = page
            .getByRole('row')
            .filter({ hasText: body.data.request_number });
        await expect(row).toHaveCount(1);
        await expect(row.getByText('Draf', { exact: true })).toBeVisible();

        await openRowDetail(page, row);
        const detail = page.getByRole('dialog', {
            name: 'Detail Pengajuan Cuti',
        });
        await expect(detail).toBeVisible();
        await detail
            .getByRole('button', { name: 'Ajukan persetujuan', exact: true })
            .click();
        const confirmSubmit = page.getByRole('alertdialog', {
            name: 'Ajukan pengajuan ini?',
        });
        const submitted = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(
                        `/api/ess/leave-requests/${body.data.ulid}/submit`,
                    ) && res.request().method() === 'POST',
        );
        await confirmSubmit
            .getByRole('button', { name: 'Konfirmasi', exact: true })
            .click();
        expect((await submitted).status()).toBe(200);

        // Status menunggu persetujuan: dapat dibatalkan dari detail.
        await expect(
            row.getByText('Menunggu Persetujuan', { exact: true }),
        ).toBeVisible();
        await openRowDetail(page, row);
        await page
            .getByRole('dialog', { name: 'Detail Pengajuan Cuti' })
            .getByRole('button', { name: 'Batalkan pengajuan', exact: true })
            .click();
        const cancelled = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(
                        `/api/ess/leave-requests/${body.data.ulid}/cancel`,
                    ) && res.request().method() === 'POST',
        );
        await page
            .getByRole('alertdialog', { name: 'Batalkan pengajuan ini?' })
            .getByRole('button', { name: 'Konfirmasi', exact: true })
            .click();
        expect((await cancelled).status()).toBe(200);
        await expect(
            row.getByText('Dibatalkan', { exact: true }),
        ).toBeVisible();
    });

    test('Cuti Saya: jenis cuti wajib lampiran mengirim token unggahan, bukan berkas', async ({
        page,
    }) => {
        const fixture = await openEssAs(page);
        await openTab(page, 'Cuti Saya');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Ajukan Cuti' });
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Jenis cuti' }).click();
        await page
            .getByRole('option', {
                name: fixture.attachmentLeaveTypeName,
                exact: true,
            })
            .click();
        await typeDate(dialog, 'Tanggal mulai', leaveDate(fixture.year, 4, 14));
        await typeDate(
            dialog,
            'Tanggal selesai',
            leaveDate(fixture.year, 4, 14),
        );
        await dialog.getByLabel('Alasan').fill('Kontrol dokter');

        const uploaded = page.waitForResponse(
            (res) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(res.url()) &&
                res.request().method() === 'POST',
        );
        await dialog.locator('input[type="file"]').setInputFiles({
            name: 'surat-dokter.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from('%PDF-1.4\n%contoh lampiran cuti\n%%EOF\n'),
        });
        expect((await uploaded).status()).toBe(200);

        const created = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/ess/leave-requests') &&
                res.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Kirim pengajuan', exact: true })
            .click();
        const response = await created;
        expect(response.status()).toBe(201);

        const payload = postData(response.request().postData());
        expect(typeof payload.attachment_upload_id).toBe('string');
        expect(payload.attachment_upload_id).not.toBe('');
        expect(payload).not.toHaveProperty('employee_id');
        expect(response.request().headers()['content-type']).toContain(
            'application/json',
        );
    });

    test('Lembur Saya: ajukan lembur lalu batalkan draf', async ({ page }) => {
        const fixture = await openEssAs(page);
        await openTab(page, 'Lembur Saya');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Ajukan Lembur' });
        await expect(dialog).toBeVisible();

        await typeDate(
            dialog,
            'Tanggal lembur',
            leaveDate(fixture.year, 3, 10),
        );
        await dialog.getByLabel('Jam mulai').fill('17:00');
        await dialog.getByLabel('Jam selesai').fill('20:00');
        await dialog.getByLabel('Alasan').fill('Penutupan laporan bulanan');

        const created = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/ess/overtime-requests') &&
                res.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Kirim pengajuan', exact: true })
            .click();
        const response = await created;
        expect(response.status()).toBe(201);
        expect(postData(response.request().postData())).not.toHaveProperty(
            'employee_id',
        );
        const body = (await response.json()) as {
            data: { ulid: string; request_number: string };
        };
        expect(body.data.ulid).toMatch(ULID_PATTERN);

        const row = page
            .getByRole('row')
            .filter({ hasText: body.data.request_number });
        await expect(row).toHaveCount(1);
        await expect(row).toContainText('3:00');

        await openRowDetail(page, row);
        const detail = page.getByRole('dialog', {
            name: 'Detail Pengajuan Lembur',
        });
        await expect(detail).toBeVisible();
        await detail
            .getByRole('button', { name: 'Batalkan pengajuan', exact: true })
            .click();
        const cancelled = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(
                        `/api/ess/overtime-requests/${body.data.ulid}/cancel`,
                    ) && res.request().method() === 'POST',
        );
        await page
            .getByRole('alertdialog', { name: 'Batalkan pengajuan ini?' })
            .getByRole('button', { name: 'Konfirmasi', exact: true })
            .click();
        expect((await cancelled).status()).toBe(200);
        await expect(
            row.getByText('Dibatalkan', { exact: true }),
        ).toBeVisible();
    });

    test('Slip Gaji Saya: hanya run final, rincian tersamar (UU PDP) dan dapat dicetak', async ({
        page,
    }) => {
        const fixture = await openEssAs(page);
        await openTab(page, 'Slip Gaji Saya');

        const finalRow = page
            .getByRole('row')
            .filter({ hasText: fixture.paidDocumentNumber });
        await expect(finalRow).toHaveCount(1);
        await expect(
            finalRow.getByText('Dibayar', { exact: true }),
        ).toBeVisible();
        // Run draf tidak pernah tampil bagi karyawan.
        await expect(page.getByText(fixture.draftDocumentNumber)).toHaveCount(
            0,
        );

        const detailResponse = page.waitForResponse(
            (res) =>
                /\/api\/ess\/payslips\/[0-9a-z]{26}$/i.test(res.url()) &&
                res.request().method() === 'GET',
        );
        await openRowDetail(page, finalRow);
        expect((await detailResponse).status()).toBe(200);

        const sheet = page.getByRole('dialog', { name: 'Slip Gaji' });
        await expect(sheet).toBeVisible();
        const detail = sheet.getByTestId('ess-payslip-detail');
        await expect(detail).toContainText('Gaji Pokok');
        await expect(detail).toContainText('Tunjangan Transport');
        await expect(detail).toContainText('JHT (Karyawan)');
        await expect(detail).toContainText('PPh 21');
        await expect(detail).toContainText('Gaji bersih');
        await expect(detail).toContainText(/8[.,]214[.,]192/);
        // NIK hanya empat digit terakhir; tidak ada nomor utuh 16 digit di slip.
        await expect(detail).toContainText(fixture.nikMasked);
        await expect(detail).not.toContainText(/\d{16}/);
        await expect(
            sheet.getByRole('button', { name: 'Cetak', exact: true }),
        ).toBeEnabled();

        const pdfResponse = page.waitForResponse((res) =>
            /\/api\/ess\/payslips\/[0-9a-z]{26}\/pdf$/i.test(res.url()),
        );
        const download = page.waitForEvent('download');
        await sheet
            .getByRole('button', { name: 'Unduh PDF', exact: true })
            .click();
        expect((await pdfResponse).status()).toBe(200);
        expect((await download).suggestedFilename()).toBe(
            `${fixture.paidDocumentNumber}.pdf`,
        );
    });

    test('karyawan tanpa penempatan cabang: tombol absen nonaktif dan tanpa error 422', async ({
        page,
    }) => {
        const email = createEssNoBranchAccount(uniqueToken());
        const failedResponses: string[] = [];
        page.on('response', (res) => {
            if (res.url().includes('/api/ess/') && res.status() >= 400) {
                failedResponses.push(`${res.status()} ${res.url()}`);
            }
        });

        await openEss(page, email);
        const card = page.getByTestId('ess-clock-card');
        await expect(page.getByTestId('ess-no-placement')).toBeVisible();
        await expect(card).toBeVisible();
        await expect(
            card.getByRole('button', { name: 'Absen masuk', exact: true }),
        ).toBeDisabled();
        await expect(
            card.getByRole('button', { name: 'Absen pulang', exact: true }),
        ).toBeDisabled();
        await expect(page.locator('[data-sonner-toast]')).toHaveCount(0);
        expect(failedResponses).toEqual([]);
    });

    test('akun tanpa data karyawan melihat penjelasan, bukan error', async ({
        page,
    }) => {
        const accounts = createEssEdgeAccounts(uniqueToken());
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, accounts.unlinkedEmail, ESS_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto(ROUTE);

        const notLinked = page.getByTestId('ess-not-linked');
        await expect(notLinked).toBeVisible();
        await expect(notLinked).toContainText(
            'Akun Anda belum terhubung ke data karyawan',
        );
        await expect(
            page.getByRole('tab', { name: 'Absensi Saya' }),
        ).toHaveCount(0);
    });

    test('akun berkaryawan tanpa izin ess melihat keterangan tanpa akses', async ({
        page,
    }) => {
        const accounts = createEssEdgeAccounts(uniqueToken());
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, accounts.noAccessEmail, ESS_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto(ROUTE);

        await expect(page.getByTestId('ess-no-access')).toContainText(
            'Anda tidak memiliki akses ke Layanan Mandiri Karyawan',
        );
        await expect(
            page.getByRole('tab', { name: 'Absensi Saya' }),
        ).toHaveCount(0);
    });

    test('tombol bantuan halaman menaut ke panduan hrm-payroll#portal-ess', async ({
        page,
    }) => {
        await openEssAs(page);

        const summary = page.waitForResponse(
            (res) =>
                res.url().includes('/api/user-guide/hrm-payroll/summary') &&
                res.url().includes('section=portal-ess'),
        );
        await page
            .getByRole('button', { name: /bantuan/i })
            .first()
            .click();
        expect((await summary).status()).toBe(200);
    });
});

test.describe('Portal ESS: tampilan ponsel (390x844)', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test('kartu absen muat tanpa geser horizontal, tombol berukuran sentuh, slip berkartu', async ({
        page,
    }) => {
        const fixture = await openEssAs(page);

        const clockIn = page
            .getByTestId('ess-clock-card')
            .getByRole('button', { name: 'Absen masuk', exact: true });
        await expect(clockIn).toBeVisible();
        const box = await clockIn.boundingBox();
        expect(box?.height ?? 0).toBeGreaterThanOrEqual(44);

        await openTab(page, 'Slip Gaji Saya');
        const card = page
            .getByTestId('mobile-card')
            .filter({ hasText: fixture.paidDocumentNumber });
        await expect(card).toHaveCount(1);
        await expect(page.getByRole('table')).toHaveCount(0);

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);

        // Ketuk kartu membuka rincian slip.
        await card.click();
        await expect(
            page
                .getByRole('dialog', { name: 'Slip Gaji' })
                .getByTestId('ess-payslip-detail'),
        ).toBeVisible();
    });
});
