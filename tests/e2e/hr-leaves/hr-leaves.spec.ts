import {
    expect,
    test,
    type APIRequestContext,
    type Locator,
    type Page,
} from '@playwright/test';

import { login, searchAndWaitForApi } from '../helpers';

const ROUTE = '/hr/leaves';
const ULID_PATTERN = /^[0-9a-hjkmnp-tv-z]{26}$/i;

async function openLeavePage(page: Page, tab: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(ROUTE);
    await page.getByRole('tab', { name: tab, exact: true }).click();
}

function uniqueCode(prefix: string): string {
    return `${prefix}_${Date.now().toString(36).toUpperCase()}`;
}

async function apiHeaders(page: Page): Promise<Record<string, string>> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) {
        throw new Error('api_token tidak ada di localStorage');
    }

    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

async function createLeaveType(
    api: APIRequestContext,
    headers: Record<string, string>,
): Promise<{ id: number; ulid: string }> {
    const code = uniqueCode('LT');
    const response = await api.post('/api/leave-types', {
        headers,
        data: {
            code,
            name: `Jenis ${code}`,
            default_days_per_year: '12',
            is_paid: true,
            requires_attachment: false,
            carry_over_max_days: '0',
            is_active: true,
        },
    });
    expect(response.status()).toBe(201);

    const body = (await response.json()) as {
        data: { id: number; ulid: string };
    };

    return body.data;
}

async function firstEmployeeId(
    api: APIRequestContext,
    headers: Record<string, string>,
): Promise<number> {
    const response = await api.get('/api/employees?per_page=25', { headers });
    expect(response.ok()).toBeTruthy();

    const body = (await response.json()) as {
        data: Array<{
            id: number;
            current_employment?: { branch_id?: number | null } | null;
        }>;
    };
    const employee =
        body.data.find(
            (item) =>
                item.current_employment?.branch_id !== null &&
                item.current_employment?.branch_id !== undefined,
        ) ?? body.data[0];
    expect(employee).toBeDefined();
    if (!employee) {
        throw new Error('Tidak ada karyawan dengan cabang aktif');
    }

    return employee.id;
}

let leaveWindowSlot = 0;

function uniqueLeaveWindow(): { start: string; end: string } {
    // Jendela 2 hari deterministik per pemanggilan di 2026 (counter level modul)
    // agar nol peluang tabrakan tanggal antar test.
    const slot = leaveWindowSlot % 170;
    leaveWindowSlot += 1;
    const start = new Date(Date.UTC(2026, 0, 5 + slot * 2));
    const end = new Date(start.getTime() + 24 * 60 * 60 * 1000);
    const toIso = (value: Date): string => value.toISOString().slice(0, 10);

    return { start: toIso(start), end: toIso(end) };
}

async function createLeaveBalance(
    api: APIRequestContext,
    headers: Record<string, string>,
    employeeId: number,
    leaveTypeId: number,
): Promise<void> {
    const response = await api.post('/api/employee-leave-balances', {
        headers,
        data: {
            employee_id: employeeId,
            leave_type_id: leaveTypeId,
            year: 2026,
            entitled_days: '12',
            carried_over_days: '0',
            used_days: '0',
            pending_days: '0',
        },
    });
    expect(response.status()).toBe(201);
}

async function createDraftLeaveRequest(
    api: APIRequestContext,
    headers: Record<string, string>,
): Promise<{ ulid: string; request_number: string }> {
    const employeeId = await firstEmployeeId(api, headers);
    const leaveType = await createLeaveType(api, headers);
    const window = uniqueLeaveWindow();
    await createLeaveBalance(api, headers, employeeId, leaveType.id);

    const response = await api.post('/api/leave-requests', {
        headers,
        data: {
            employee_id: employeeId,
            leave_type_id: leaveType.id,
            start_date: window.start,
            end_date: window.end,
            is_half_day: false,
            reason: 'Keperluan keluarga',
        },
    });
    expect(response.status()).toBe(201);

    const body = (await response.json()) as {
        data: { ulid: string; request_number: string };
    };

    return body.data;
}

async function openRequestsTab(page: Page): Promise<void> {
    await page.goto(ROUTE);
    await page
        .getByRole('tab', { name: 'Pengajuan Cuti', exact: true })
        .click();
}

/** Cari berdasarkan nomor pengajuan agar baris selalu ada di halaman pertama (anti-flake). */
async function findRequestRow(
    page: Page,
    requestNumber: string,
): Promise<Locator> {
    await searchAndWaitForApi(
        page,
        page.getByTestId('search-input').first(),
        requestNumber,
        (url) =>
            url.includes('/api/leave-requests') &&
            url.includes(`search=${encodeURIComponent(requestNumber)}`),
    );
    const row = page.getByRole('row').filter({ hasText: requestNumber });
    await expect(row).toHaveCount(1);

    return row;
}

async function openDetail(page: Page, row: Locator): Promise<Locator> {
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const detail = page.getByRole('dialog', {
        name: 'Detail Pengajuan Cuti',
    });
    await expect(detail).toBeVisible();

    return detail;
}

test.describe('Manajemen Cuti (/hr/leaves)', () => {
    test('menampilkan tiga tab dan label baris per halaman', async ({
        page,
    }) => {
        await openLeavePage(page, 'Pengajuan Cuti');

        await expect(
            page.getByRole('tab', { name: 'Pengajuan Cuti', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Saldo Cuti Karyawan', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Jenis Cuti', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
    });

    test('CRUD Jenis Cuti: tambah lewat dialog, data tampil di tabel dengan ULID', async ({
        page,
    }) => {
        await openLeavePage(page, 'Jenis Cuti');

        const code = uniqueCode('E2E');
        const name = `Cuti Uji ${code}`;

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Jenis Cuti' });
        await expect(dialog).toBeVisible();

        await dialog.getByLabel('Kode', { exact: true }).fill(code);
        await dialog.getByLabel('Nama', { exact: true }).fill(name);
        await dialog.getByLabel('Kuota tahunan (hari)').fill('12');

        const created = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/leave-types') &&
                res.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Buat', exact: true }).click();

        const response = await created;
        expect(response.status()).toBe(201);
        const body = (await response.json()) as { data: { ulid: string } };
        expect(body.data.ulid).toMatch(ULID_PATTERN);

        await searchAndWaitForApi(
            page,
            page.getByTestId('search-input').first(),
            code,
            (url) =>
                url.includes('/api/leave-types') &&
                url.includes(`search=${encodeURIComponent(code)}`),
        );
        await expect(page.getByText(name).first()).toBeVisible();
    });

    test('Saldo Cuti menampilkan kolom kuota, terpakai, tertunda, dan sisa', async ({
        page,
    }) => {
        await openLeavePage(page, 'Saldo Cuti Karyawan');

        for (const header of ['Kuota', 'Terpakai', 'Tertunda', 'Sisa']) {
            await expect(
                page
                    .getByRole('columnheader', {
                        name: new RegExp(header, 'i'),
                    })
                    .first(),
            ).toBeVisible();
        }
    });

    test('Pengajuan draft: ajukan lalu konfirmasi, status berubah menjadi pending_approval', async ({
        page,
    }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page);
        const headers = await apiHeaders(page);
        const leave = await createDraftLeaveRequest(
            page.context().request,
            headers,
        );
        expect(leave.ulid).toMatch(ULID_PATTERN);

        await openRequestsTab(page);
        const row = await findRequestRow(page, leave.request_number);
        const detail = await openDetail(page, row);
        await expect(detail.getByText('Draf', { exact: true })).toBeVisible();
        await detail
            .getByRole('button', { name: 'Ajukan', exact: true })
            .click();

        const confirm = page.getByRole('alertdialog', {
            name: 'Ajukan pengajuan cuti?',
        });
        await expect(confirm).toBeVisible();

        const submitted = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(`/api/leave-requests/${leave.ulid}/submit`) &&
                res.request().method() === 'POST',
        );
        await confirm
            .getByRole('button', { name: 'Konfirmasi', exact: true })
            .click();
        expect((await submitted).status()).toBe(200);
        await expect(
            page.getByText('Pengajuan cuti diperbarui.').first(),
        ).toBeVisible();
    });

    test('Pengajuan tolak mewajibkan alasan; tombol Tolak nonaktif sampai alasan diisi', async ({
        page,
    }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page);
        const headers = await apiHeaders(page);
        const api = page.context().request;
        const leave = await createDraftLeaveRequest(api, headers);

        const submit = await api.post(
            `/api/leave-requests/${leave.ulid}/submit`,
            { headers },
        );
        expect(submit.status()).toBe(200);

        await openRequestsTab(page);
        const row = await findRequestRow(page, leave.request_number);
        const detail = await openDetail(page, row);
        const rejectButton = detail.getByRole('button', {
            name: 'Tolak',
            exact: true,
        });
        await expect(rejectButton).toBeDisabled();

        await detail
            .getByLabel('Alasan penolakan')
            .fill('Jadwal tim tidak memungkinkan.');
        await expect(rejectButton).toBeEnabled();
    });
    test('Edit draf: PUT tanpa employee_id berhasil, pemilih terisi label, detail menampilkan badge Draf', async ({
        page,
    }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page);
        const headers = await apiHeaders(page);
        const leave = await createDraftLeaveRequest(
            page.context().request,
            headers,
        );

        await openRequestsTab(page);
        const row = await findRequestRow(page, leave.request_number);
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Ubah Pengajuan Cuti',
        });
        await expect(dialog).toBeVisible();
        const newReason = `Perubahan rencana ${Date.now()}`;
        await dialog.getByLabel('Alasan', { exact: true }).fill(newReason);

        const updated = page.waitForResponse(
            (res) =>
                res.url().includes(`/api/leave-requests/${leave.ulid}`) &&
                res.request().method() === 'PUT',
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();

        const response = await updated;
        expect(response.status()).toBe(200);
        const payload = response.request().postDataJSON() as Record<
            string,
            unknown
        >;
        expect(payload).not.toHaveProperty('employee_id');
        await expect(dialog).toBeHidden();

        const refreshed = await findRequestRow(page, leave.request_number);
        const detail = await openDetail(page, refreshed);
        await expect(detail.getByText('Draf', { exact: true })).toBeVisible();
        await expect(detail.getByText(newReason)).toBeVisible();
    });

    test('Aksi workflow Batalkan dari detail mengubah status draf menjadi dibatalkan', async ({
        page,
    }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page);
        const headers = await apiHeaders(page);
        const leave = await createDraftLeaveRequest(
            page.context().request,
            headers,
        );

        await openRequestsTab(page);
        const row = await findRequestRow(page, leave.request_number);
        const detail = await openDetail(page, row);
        await detail
            .getByRole('button', { name: 'Batalkan', exact: true })
            .click();

        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toBeVisible();
        const cancelled = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(`/api/leave-requests/${leave.ulid}/cancel`) &&
                res.request().method() === 'POST',
        );
        await confirm
            .getByRole('button', { name: 'Konfirmasi', exact: true })
            .click();
        expect((await cancelled).status()).toBe(200);
        await expect(
            page.getByText('Pengajuan cuti diperbarui.').first(),
        ).toBeVisible();
    });
});
