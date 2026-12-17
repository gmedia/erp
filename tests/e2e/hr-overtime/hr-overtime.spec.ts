import { expect, type Page, test } from '@playwright/test';
import { DEFAULT_E2E_PASSWORD, E2E_DELEGATE_EMAIL } from '../helpers';

/**
 * E2E Overtime (T3A-PR7-OT, #1052).
 *
 * Setiap test MANDIRI: data dibuat lewat API dengan tanggal unik per test,
 * tidak bergantung pada urutan atau data test lain. URL API memakai `ulid`
 * (Rule 10). Dialog di-scope dengan `getByRole('dialog', { name })`.
 */

const TOKEN_KEY = 'api_token';

async function adminToken(page: Page): Promise<string> {
    await page.goto('/hr/overtime');
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

interface OvertimeItem {
    id: number;
    ulid: string;
    request_number: string;
    status: string;
    multiplier_hours: string;
}

/** Tanggal unik per test (tahun 2031) agar tidak bentrok antar test. */
function uniqueDate(offsetDays: number): string {
    const d = new Date(Date.UTC(2031, 0, 1));
    d.setUTCDate(d.getUTCDate() + offsetDays);
    return d.toISOString().slice(0, 10);
}

async function createDraft(
    page: Page,
    token: string,
    overrides: Partial<{
        overtime_date: string;
        start_time: string;
        end_time: string;
        day_type: string;
        reason: string;
    }> = {},
): Promise<OvertimeItem> {
    const me = await page.request.get('/api/me', { headers: bearer(token) });
    expect(me.ok()).toBeTruthy();
    const meJson = (await me.json()) as {
        employee?: {
            id: number;
            current_employment?: { branch_id?: number };
        };
    };
    const employeeId = meJson.employee?.id;
    const branchId = meJson.employee?.current_employment?.branch_id;
    expect(employeeId, 'employee admin harus ada').toBeTruthy();
    expect(branchId, 'branch admin harus ada').toBeTruthy();

    const response = await page.request.post('/api/overtime-requests', {
        headers: bearer(token),
        data: {
            employee_id: employeeId,
            branch_id: branchId,
            overtime_date: overrides.overtime_date ?? uniqueDate(0),
            start_time: overrides.start_time ?? '08:00',
            end_time: overrides.end_time ?? '10:00',
            is_overnight: false,
            day_type: overrides.day_type ?? 'workday',
            reason: overrides.reason ?? 'Penyelesaian laporan bulanan',
        },
    });
    expect(response.status(), await response.text()).toBeLessThan(300);
    const json = (await response.json()) as { data: OvertimeItem };
    return json.data;
}

async function submitDraft(
    page: Page,
    token: string,
    item: OvertimeItem,
): Promise<void> {
    const res = await page.request.post(
        `/api/overtime-requests/${item.ulid}/submit`,
        { headers: bearer(token) },
    );
    expect(res.ok(), await res.text()).toBeTruthy();
}

async function loginAsApprover(page: Page): Promise<string> {
    const response = await page.request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: {
            email: E2E_DELEGATE_EMAIL,
            password: DEFAULT_E2E_PASSWORD,
            device_name: 'playwright-hr-overtime',
        },
    });
    expect(response.ok()).toBeTruthy();
    const body = (await response.json()) as { token?: string };
    expect(body.token).toBeTruthy();
    return body.token as string;
}

async function openRequestsTab(page: Page): Promise<void> {
    await page.goto('/hr/overtime');
    await expect(
        page.getByRole('tab', { name: 'Pengajuan Lembur' }),
    ).toBeVisible();
}

async function clickRowAction(
    page: Page,
    requestNumber: string,
    item: 'View' | 'Edit',
): Promise<void> {
    const row = page.getByRole('row').filter({ hasText: requestNumber });
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: item }).click();
}

test.describe('HR Overtime — tab Pengajuan Lembur', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test('ubah draf memakai tombol Perbarui dan menyimpan perubahan', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const draft = await createDraft(page, token, {
            overtime_date: uniqueDate(10),
            reason: 'Alasan awal E2E',
        });
        await openRequestsTab(page);
        await clickRowAction(page, draft.request_number, 'Edit');

        const dialog = page.getByRole('dialog', {
            name: 'Ubah Pengajuan Lembur',
        });
        await expect(dialog).toBeVisible();
        await dialog
            .locator('textarea[name="reason"]')
            .fill('Alasan diperbarui E2E');
        await dialog.getByRole('button', { name: 'Perbarui' }).click();

        await expect(dialog).toBeHidden();
        const res = await page.request.get(
            `/api/overtime-requests/${draft.ulid}`,
            { headers: bearer(token) },
        );
        const json = (await res.json()) as { data: { reason: string } };
        expect(json.data.reason).toBe('Alasan diperbarui E2E');
    });

    test('Edit, Batal, lalu Edit baris yang sama tetap menampilkan nilai baris', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const draft = await createDraft(page, token, {
            overtime_date: uniqueDate(12),
            reason: 'Alasan reedit E2E',
        });
        await openRequestsTab(page);

        const dialog = page.getByRole('dialog', {
            name: 'Ubah Pengajuan Lembur',
        });
        await clickRowAction(page, draft.request_number, 'Edit');
        await expect(dialog.locator('textarea[name="reason"]')).toHaveValue(
            'Alasan reedit E2E',
        );
        await dialog.getByRole('button', { name: 'Batal' }).click();
        await expect(dialog).toBeHidden();

        await clickRowAction(page, draft.request_number, 'Edit');
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('textarea[name="reason"]')).toHaveValue(
            'Alasan reedit E2E',
        );
        await expect(dialog.locator('input[name="start_time"]')).toHaveValue(
            '08:00',
        );
    });

    test('ajukan draf; detail menampilkan jam pengali PP 35/2021 akurat', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const draft = await createDraft(page, token, {
            overtime_date: uniqueDate(20),
            start_time: '08:00',
            end_time: '10:00',
            day_type: 'workday',
        });
        expect(Number(draft.multiplier_hours)).toBeCloseTo(3.5, 2);

        await openRequestsTab(page);
        await clickRowAction(page, draft.request_number, 'View');

        const detail = page.getByRole('dialog', {
            name: draft.request_number,
        });
        await expect(detail).toBeVisible();
        await expect(detail.getByText('Jam Pengali')).toBeVisible();
        await expect(detail.getByText('3,50').first()).toBeVisible();

        await detail.getByRole('button', { name: 'Ajukan' }).click();
        const submitConfirm = page.getByRole('alertdialog', {
            name: 'Ajukan pengajuan lembur?',
        });
        await submitConfirm.getByRole('button', { name: 'Ajukan' }).click();
        await expect(submitConfirm).toBeHidden();

        const res = await page.request.get(
            `/api/overtime-requests/${draft.ulid}`,
            { headers: bearer(token) },
        );
        const json = (await res.json()) as { data: { status: string } };
        expect(json.data.status).toBe('pending_approval');
    });

    test('SoD: pengaju tidak boleh menyetujui sendiri; approver terpisah boleh', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const draft = await createDraft(page, token, {
            overtime_date: uniqueDate(30),
        });
        await submitDraft(page, token, draft);

        const selfApprove = await page.request.post(
            `/api/overtime-requests/${draft.ulid}/approve`,
            { headers: bearer(token), data: {} },
        );
        expect(selfApprove.status()).toBe(403);
        const selfApproveBody = (await selfApprove.json()) as {
            error_code: string;
        };
        expect(selfApproveBody.error_code).toBe(
            'hr.overtime_self_approval_forbidden',
        );

        const approverToken = await loginAsApprover(page);
        const approve = await page.request.post(
            `/api/overtime-requests/${draft.ulid}/approve`,
            { headers: bearer(approverToken), data: {} },
        );
        expect(approve.status(), await approve.text()).toBeLessThan(300);
    });

    test('pengajuan yang diajukan bisa dibatalkan dari dialog detail', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const draft = await createDraft(page, token, {
            overtime_date: uniqueDate(40),
        });
        await submitDraft(page, token, draft);

        await openRequestsTab(page);
        await clickRowAction(page, draft.request_number, 'View');

        const detail = page.getByRole('dialog', {
            name: draft.request_number,
        });
        await detail.getByRole('button', { name: 'Batalkan' }).click();
        const cancelConfirm = page.getByRole('alertdialog', {
            name: 'Batalkan pengajuan lembur?',
        });
        await cancelConfirm.getByRole('button', { name: 'Batalkan' }).click();
        await expect(cancelConfirm).toBeHidden();

        const res = await page.request.get(
            `/api/overtime-requests/${draft.ulid}`,
            { headers: bearer(token) },
        );
        const json = (await res.json()) as { data: { status: string } };
        expect(json.data.status).toBe('cancelled');
    });
});

test.describe('HR Overtime — tab Aturan Tarif Lembur', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test('lapisan seeded PP 35/2021 tampil', async ({ page }) => {
        await page.goto('/hr/overtime');
        await page.getByRole('tab', { name: 'Aturan Tarif Lembur' }).click();

        await expect(
            page.getByRole('cell', { name: '1,50' }).first(),
        ).toBeVisible();
        await expect(
            page.getByRole('cell', { name: '4,00' }).first(),
        ).toBeVisible();
    });

    test('filter Tipe Hari menyaring lapisan tarif', async ({ page }) => {
        await page.goto('/hr/overtime');
        await page.getByRole('tab', { name: 'Aturan Tarif Lembur' }).click();

        await page.getByRole('button', { name: 'Filter' }).click();
        const filterDialog = page.getByRole('dialog', { name: 'Filter' });
        await filterDialog.getByRole('combobox').first().click();
        await page.getByRole('option', { name: 'Hari Libur' }).click();

        const filtered = page.waitForResponse(
            (response) =>
                response.url().includes('/api/overtime-rate-configs') &&
                response.url().includes('day_type=holiday'),
        );
        await filterDialog
            .getByRole('button', { name: 'Terapkan Filter' })
            .click();
        expect((await filtered).ok()).toBeTruthy();

        await expect(page.getByRole('row', { name: /Hari Kerja/ })).toHaveCount(
            0,
        );
    });

    test('buat, ubah, dan hapus lapisan tarif baru', async ({ page }) => {
        const token = await adminToken(page);
        const staleList = await page.request.get(
            '/api/overtime-rate-configs?per_page=100',
            { headers: bearer(token) },
        );
        const stale = (await staleList.json()) as {
            data: { ulid: string; hour_tier_from: number }[];
        };
        for (const row of stale.data.filter((r) => r.hour_tier_from === 12)) {
            await page.request.delete(
                `/api/overtime-rate-configs/${row.ulid}`,
                { headers: bearer(token) },
            );
        }

        await page.goto('/hr/overtime');
        await page.getByRole('tab', { name: 'Aturan Tarif Lembur' }).click();

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const addDialog = page.getByRole('dialog', {
            name: 'Tambah Lapisan Tarif Lembur',
        });
        await expect(addDialog).toBeVisible();
        await addDialog.locator('input[name="hour_tier_from"]').fill('12');
        await addDialog.locator('input[name="multiplier"]').fill('5.00');
        await addDialog.getByRole('button', { name: 'Berlaku Mulai' }).click();
        const calendar = page.locator('[data-slot="calendar"]').last();
        await expect(calendar).toBeVisible();
        await calendar
            .locator('button')
            .filter({ hasText: /^15$/ })
            .first()
            .click({ force: true });
        // Popover menutup sendiri setelah memilih tanggal; Escape bisa menutup dialog induk.
        await expect(calendar).toBeHidden();
        await addDialog.getByRole('switch', { name: 'Aktif' }).click();
        const addResponse = page.waitForResponse(
            (res) =>
                res.url().includes('/api/overtime-rate-configs') &&
                res.request().method() === 'POST',
        );
        await addDialog.getByRole('button', { name: 'Tambah' }).click();
        expect((await addResponse).ok()).toBeTruthy();
        await expect(addDialog).toBeHidden();

        const list = await page.request.get(
            '/api/overtime-rate-configs?per_page=100',
            { headers: bearer(token) },
        );
        const rows = (await list.json()) as {
            data: {
                ulid: string;
                hour_tier_from: number;
                multiplier: string;
            }[];
        };
        const rate = rows.data.find(
            (r) => r.hour_tier_from === 12 && r.multiplier === '5.00',
        );
        expect(rate, 'lapisan baru harus tersimpan').toBeTruthy();

        await page
            .getByRole('row')
            .filter({ hasText: '5,00' })
            .first()
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Lapisan Tarif Lembur',
        });
        await editDialog.locator('input[name="multiplier"]').fill('6.00');
        const editResponse = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(`/api/overtime-rate-configs/${rate!.ulid}`) &&
                res.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Perbarui' }).click();
        expect((await editResponse).ok()).toBeTruthy();
        await expect(editDialog).toBeHidden();

        const edited = await page.request.get(
            `/api/overtime-rate-configs/${rate!.ulid}`,
            { headers: bearer(token) },
        );
        const editedJson = (await edited.json()) as {
            data: { multiplier: string };
        };
        expect(editedJson.data.multiplier).toBe('6.00');

        await page
            .getByRole('row')
            .filter({ hasText: '6,00' })
            .first()
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Hapus lapisan tarif lembur',
        });
        const deleteResponse = page.waitForResponse(
            (res) =>
                res
                    .url()
                    .includes(`/api/overtime-rate-configs/${rate!.ulid}`) &&
                res.request().method() === 'DELETE',
        );
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        expect((await deleteResponse).ok()).toBeTruthy();
        await expect(confirm).toBeHidden();

        const gone = await page.request.get(
            `/api/overtime-rate-configs/${rate!.ulid}`,
            { headers: bearer(token) },
        );
        expect(gone.status()).toBe(404);
    });
});

test.describe('HR Overtime — tampilan mobile 390x844', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('kartu pengajuan tampil tanpa overflow horizontal', async ({
        page,
    }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        const token = await adminToken(page);
        const draft = await createDraft(page, token, {
            overtime_date: uniqueDate(50),
        });
        await openRequestsTab(page);

        const cards = page.getByTestId('mobile-card-list');
        await expect(cards).toBeVisible();
        await expect(cards.getByText(draft.request_number)).toBeVisible();

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);
    });
});
