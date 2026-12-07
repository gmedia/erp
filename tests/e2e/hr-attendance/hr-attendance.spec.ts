import { expect, type Page, test } from '@playwright/test';
import { apiGet, sendJson } from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * E2E Absensi, Shift, Hari Libur, dan drawer Profil HR (T3A-PR7a, #1058).
 *
 * Setiap test MANDIRI: data dibuat lewat API dengan kode/tanggal unik, tanpa
 * bergantung pada urutan atau data test lain. URL API memakai `ulid`
 * (aturan 10); dialog di-scope dengan `getByRole('dialog', { name })`.
 */

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`.toUpperCase();
}

/**
 * Tanggal unik per test di tahun 2032 (hari kerja, jauh dari data demo). `band` memisahkan
 * rentang tiap test agar kunci (karyawan, tanggal) maupun (tanggal, cabang) tidak bentrok.
 */
function uniqueDate(band: number): string {
    const offset = band * 40 + Math.floor(Math.random() * 30);
    const date = new Date(Date.UTC(2032, 0, 1));
    date.setUTCDate(date.getUTCDate() + offset);
    return date.toISOString().slice(0, 10);
}

async function loginIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openTab(page: Page, tab: string): Promise<void> {
    await page.goto('/hr/attendance');
    await page.getByRole('tab', { name: tab }).click();
}

/** Pencarian toolbar terkirim saat Enter; daftar diurutkan per tanggal sehingga data 2032 ada di halaman akhir. */
async function searchFor(page: Page, placeholder: RegExp, value: string) {
    const input = page.getByPlaceholder(placeholder);
    const responded = page.waitForResponse(
        (r) => r.request().method() === 'GET' && r.url().includes('search='),
    );
    await input.fill(value);
    await input.press('Enter');
    expect((await responded).ok()).toBeTruthy();
}

async function pickFirstAsyncOption(page: Page) {
    await page.locator('ul[aria-busy="false"] button').first().click();
}

async function rowAction(page: Page, rowText: string, item: string) {
    const row = page.getByRole('row').filter({ hasText: rowText });
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: item }).click();
}

async function createShift(page: Page, code: string, name: string) {
    const { status, json } = await sendJson(page, 'POST', '/api/work-shifts', {
        code,
        name,
        start_time: '09:00',
        end_time: '18:00',
        break_minutes: 60,
        late_grace_minutes: 10,
        early_leave_grace_minutes: 10,
    });
    expect(status, JSON.stringify(json)).toBe(201);
    return json.data as { id: number; ulid: string };
}

test.describe('HR Absensi - halaman dan menu', () => {
    test('halaman menampilkan tiga tab dan 15 baris per halaman', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/hr/attendance');

        await expect(
            page.getByRole('heading', { name: 'Absensi' }),
        ).toBeVisible();
        await expect(page.getByRole('tab', { name: 'Absensi' })).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Jadwal Shift' }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Hari Libur' }),
        ).toBeVisible();
        await expect(page.getByTestId('attendance-summary')).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(
            page.getByRole('combobox').filter({ hasText: /^15$/ }).first(),
        ).toBeVisible();
        await expect(
            page.getByText(/Menampilkan 1 sampai 15 dari/),
        ).toBeVisible();
    });
});

test.describe('HR Absensi - tab Jadwal Shift', () => {
    test('buat, ubah, dan hapus shift memakai ULID', async ({ page }) => {
        await loginIndonesian(page);
        const suffix = uniqueSuffix();
        const code = `E2E-${suffix}`;
        await openTab(page, 'Jadwal Shift');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const addDialog = page.getByRole('dialog', { name: 'Tambah Shift' });
        await expect(addDialog).toBeVisible();
        await addDialog.locator('input[name="code"]').fill(code);
        await addDialog
            .locator('input[name="name"]')
            .fill(`Shift Gudang ${suffix}`);
        await addDialog.locator('input[name="start_time"]').fill('22:00');
        await addDialog.locator('input[name="end_time"]').fill('06:00');
        const created = page.waitForResponse(
            (r) =>
                r.url().includes('/api/work-shifts') &&
                r.request().method() === 'POST',
        );
        await addDialog.getByRole('button', { name: 'Tambah' }).click();
        const createdBody = (await (await created).json()) as {
            data: { ulid: string; is_overnight: boolean };
        };
        expect(
            createdBody.data.is_overnight,
            'lintas hari diturunkan dari jam',
        ).toBe(true);
        await expect(addDialog).toBeHidden();

        await searchFor(page, /Cari kode atau nama shift/, code);
        await rowAction(page, code, 'Edit');
        const editDialog = page.getByRole('dialog', { name: 'Ubah Shift' });
        await expect(editDialog).toBeVisible();
        await editDialog
            .locator('input[name="name"]')
            .fill(`Shift Gudang Baru ${suffix}`);
        const updated = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/work-shifts/${createdBody.data.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Perbarui' }).click();
        expect((await updated).ok()).toBeTruthy();
        await expect(editDialog).toBeHidden();
        await expect(
            page
                .getByRole('row')
                .filter({ hasText: `Shift Gudang Baru ${suffix}` }),
        ).toBeVisible();

        await rowAction(page, code, 'Delete');
        const deleted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/work-shifts/${createdBody.data.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: /Hapus/ })
            .click();
        expect((await deleted).ok()).toBeTruthy();
    });

    test('shift duplikat menampilkan galat validasi', async ({ page }) => {
        await loginIndonesian(page);
        const suffix = uniqueSuffix();
        const code = `DUP-${suffix}`;
        await createShift(page, code, `Shift Duplikat ${suffix}`);
        await openTab(page, 'Jadwal Shift');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Shift' });
        await dialog.locator('input[name="code"]').fill(code);
        await dialog.locator('input[name="name"]').fill('Nama Lain');
        await dialog.getByRole('button', { name: 'Tambah' }).click();

        await expect(dialog).toBeVisible();
    });
});

test.describe('HR Absensi - tab Hari Libur', () => {
    test('buat, ubah, dan hapus hari libur nasional memakai ULID', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const suffix = uniqueSuffix();
        const name = `Libur Perusahaan ${suffix}`;
        const holidayDate = uniqueDate(1);
        await openTab(page, 'Hari Libur');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const addDialog = page.getByRole('dialog', {
            name: 'Tambah Hari Libur',
        });
        await expect(addDialog).toBeVisible();
        await addDialog
            .getByPlaceholder(/Pilih tanggal|Pick a date|dd/i)
            .first()
            .fill(holidayDate.split('-').reverse().join('/'));
        await addDialog.locator('input[name="name"]').fill(name);
        const created = page.waitForResponse(
            (r) =>
                r.url().includes('/api/public-holidays') &&
                r.request().method() === 'POST',
        );
        await addDialog.getByRole('button', { name: 'Tambah' }).click();
        const createdBody = (await (await created).json()) as {
            data: { ulid: string };
        };
        await expect(addDialog).toBeHidden();

        await searchFor(page, /Cari nama hari libur/, name);
        await rowAction(page, name, 'Edit');
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Hari Libur',
        });
        await expect(editDialog).toBeVisible();
        await editDialog.locator('input[name="name"]').fill(`${name} Revisi`);
        const updated = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/public-holidays/${createdBody.data.ulid}`,
                    ) && r.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Perbarui' }).click();
        expect((await updated).ok()).toBeTruthy();
        await expect(editDialog).toBeHidden();

        await searchFor(page, /Cari nama hari libur/, `${name} Revisi`);
        await rowAction(page, `${name} Revisi`, 'Delete');
        const deleted = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/public-holidays/${createdBody.data.ulid}`,
                    ) && r.request().method() === 'DELETE',
        );
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: /Hapus/ })
            .click();
        expect((await deleted).ok()).toBeTruthy();
    });

    test('libur nasional seeded tampil di tab', async ({ page }) => {
        await loginIndonesian(page);
        await openTab(page, 'Hari Libur');
        await searchFor(page, /Cari nama hari libur/, 'Kemerdekaan');
        await expect(
            page
                .getByRole('row')
                .filter({ hasText: 'Hari Kemerdekaan Republik Indonesia' }),
        ).toBeVisible();
    });
});

test.describe('HR Absensi - tab Absensi', () => {
    test('buat, ubah, dan hapus absensi lewat dialog memakai ULID', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const attendanceDate = uniqueDate(2);
        await openTab(page, 'Absensi');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const addDialog = page.getByRole('dialog', { name: 'Tambah Absensi' });
        await expect(addDialog).toBeVisible();

        await addDialog.getByRole('combobox', { name: 'Karyawan' }).click();
        await pickFirstAsyncOption(page);
        await addDialog
            .getByPlaceholder(/Pilih tanggal|dd/i)
            .first()
            .fill(attendanceDate.split('-').reverse().join('/'));
        await addDialog.locator('input[name="clock_in"]').fill('08:05');
        await addDialog.locator('input[name="clock_out"]').fill('17:10');

        const created = page.waitForResponse(
            (r) =>
                r.url().includes('/api/attendance-records') &&
                r.request().method() === 'POST',
        );
        await addDialog.getByRole('button', { name: 'Tambah' }).click();
        const response = await created;
        expect(response.status(), await response.text()).toBe(201);
        const createdBody = (await response.json()) as {
            data: { ulid: string };
        };
        await expect(addDialog).toBeHidden();

        // Hapus lewat API ber-ULID: memverifikasi route key sekaligus membersihkan data.
        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        const noNumeric = await page.request.get(
            `/api/attendance-records/${createdBody.data.ulid}`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
            },
        );
        expect(noNumeric.ok()).toBeTruthy();
        const removed = await page.request.delete(
            `/api/attendance-records/${createdBody.data.ulid}`,
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${token}`,
                },
            },
        );
        expect(removed.ok()).toBeTruthy();
    });

    test('input massal menyimpan absensi seluruh karyawan cabang', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const attendanceDate = uniqueDate(3);
        await openTab(page, 'Absensi');

        await page.getByRole('button', { name: 'Input Massal' }).click();
        const dialog = page.getByRole('dialog', {
            name: 'Input Absensi Massal',
        });
        await expect(dialog).toBeVisible();
        await dialog
            .getByPlaceholder(/Pilih tanggal|dd/i)
            .first()
            .fill(attendanceDate.split('-').reverse().join('/'));

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('/api/attendance-records/bulk') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Simpan untuk semua karyawan' })
            .click();
        const response = await saved;
        expect(response.status(), await response.text()).toBe(201);
        const body = (await response.json()) as { count: number };
        expect(body.count).toBeGreaterThan(0);
        await expect(dialog).toBeHidden();

        // Bersihkan data yang dibuat test ini (lewat ULID) agar tidak menumpuk di DB E2E.
        const created = await apiGet<{ data: { ulid: string }[] }>(
            page,
            `/api/attendance-records?start_date=${attendanceDate}&end_date=${attendanceDate}&per_page=100`,
        );
        expect(created.data).toHaveLength(body.count);
        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        for (const row of created.data) {
            const removed = await page.request.delete(
                `/api/attendance-records/${row.ulid}`,
                {
                    headers: {
                        Accept: 'application/json',
                        Authorization: `Bearer ${token}`,
                    },
                },
            );
            expect(removed.ok()).toBeTruthy();
        }
    });

    test('filter status mengirim parameter ke API dan kartu rekap tampil', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await openTab(page, 'Absensi');

        await page.getByRole('button', { name: 'Filter' }).click();
        const filterDialog = page.getByRole('dialog', { name: 'Filter' });
        // Select filter tanpa nama aksesibel: urutan di dialog = Bulan, Status, lalu AsyncSelect.
        await filterDialog.getByRole('combobox').nth(1).click();
        await page.getByRole('option', { name: 'Terlambat' }).click();

        const filtered = page.waitForResponse(
            (r) =>
                r.url().includes('/api/attendance-records') &&
                !r.url().includes('monthly-summary') &&
                r.url().includes('status=late'),
        );
        await filterDialog
            .getByRole('button', { name: 'Terapkan Filter' })
            .click();
        expect((await filtered).ok()).toBeTruthy();
        await expect(page.getByTestId('attendance-summary')).toContainText(
            'Hadir',
        );
    });
});

test.describe('HR Profil karyawan - drawer PII (UU PDP)', () => {
    async function openProfileDrawer(page: Page, employeeName: string) {
        await page.goto('/employees');
        await page.getByPlaceholder(/Cari karyawan/).fill(employeeName);
        const row = page.getByRole('row').filter({ hasText: employeeName });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Profil HR' }).click();
        const drawer = page.getByRole('dialog', { name: /Profil HR/ });
        await expect(drawer).toBeVisible();
        return drawer;
    }

    test('PII tampil ter-masking dan data sensitif bisa ditampilkan lalu disembunyikan', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const drawer = await openProfileDrawer(page, 'Rina Kartika');

        await expect(drawer.getByTestId('pii-masked-nik')).toHaveText(
            /^\*+\d{4}$/,
        );
        await expect(
            drawer.getByTestId('pii-masked-bank_account_number'),
        ).toHaveText(/^\*+\d{4}$/);

        const revealResponse = page.waitForResponse(
            (r) =>
                r.url().includes('hr-profile') && r.url().includes('reveal=1'),
        );
        await drawer
            .getByRole('button', { name: 'Tampilkan Data Sensitif' })
            .click();
        expect((await revealResponse).ok()).toBeTruthy();
        await expect(drawer.locator('input[name="nik"]')).toHaveValue(
            '3174065501900001',
        );
        await expect(drawer.getByTestId('pii-masked-nik')).toHaveCount(0);

        await drawer
            .getByRole('button', { name: 'Sembunyikan Data Sensitif' })
            .click();
        await expect(drawer.getByTestId('pii-masked-nik')).toBeVisible();
        await expect(drawer.locator('input[name="nik"]')).toHaveValue('');
    });

    test('simpan profil HR tanpa mengubah PII yang ter-masking', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const drawer = await openProfileDrawer(page, 'Rina Kartika');

        await drawer.locator('input[name="bank_branch"]').fill('KCP Thamrin');
        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('hr-profile') &&
                r.request().method() === 'PUT',
        );
        await drawer.getByRole('button', { name: 'Simpan' }).click();
        const response = await saved;
        expect(response.ok(), await response.text()).toBeTruthy();
        const sent = response.request().postDataJSON() as Record<
            string,
            unknown
        >;
        expect(sent, 'PII kosong tidak boleh terkirim').not.toHaveProperty(
            'nik',
        );
        expect(sent).toHaveProperty('bank_branch', 'KCP Thamrin');
        await expect(drawer).toBeHidden();
    });

    test('state drawer tidak bocor saat berpindah karyawan', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const first = await openProfileDrawer(page, 'Rina Kartika');
        await expect(
            first.locator('input[name="bank_account_holder"]'),
        ).toHaveValue('Rina Kartika');
        await first.getByRole('button', { name: 'Batal' }).click();
        await expect(first).toBeHidden();

        const second = await openProfileDrawer(page, 'Hendra Wijaya');
        await expect(
            second.locator('input[name="bank_account_holder"]'),
        ).toHaveValue('Hendra Wijaya');
    });
});
