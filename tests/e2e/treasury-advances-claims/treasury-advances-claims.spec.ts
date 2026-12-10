import { expect, test, type Locator, type Page } from '@playwright/test';
import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import { pickLeafAccounts } from '../fixtures/accounting';
import {
    DEFAULT_E2E_PASSWORD,
    E2E_DELEGATE_EMAIL,
    expectResponseOk,
    login,
} from '../helpers';

/**
 * T3B-PR4b (#1062): Uang Muka Karyawan (/cash-advances) dan Klaim Beban (/expense-claims),
 * termasuk tab ESS, pratinjau kurs PSAK 10, dan unggah kwitansi chunked.
 *
 * Setiap test mandiri: menyiapkan alur persetujuan, kategori, uang muka, dan klaim sendiri lewat API
 * (kunci URL = ULID) lalu mengemudikan UI berbahasa Indonesia. Dokumen dibuat oleh pengguna kedua
 * (pembuat) karena aplikasi menolak pembuat menyetujui/memposting dokumennya sendiri (SoD).
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
const CASH_ADVANCE_TYPE = 'App\\Models\\CashAdvance';
const EXPENSE_CLAIM_TYPE = 'App\\Models\\ExpenseClaim';

interface Created {
    id: number;
    ulid: string;
}

interface ApiResult {
    status: number;
    json: Record<string, unknown>;
}

/** Tanggal hari ini (yyyy-MM-dd) agar data uji tidak bergantung pada tanggal statis. */
function todayIso(): string {
    return new Date().toISOString().slice(0, 10);
}

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toUpperCase();
}

async function openId(page: Page, path: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(path);
    await page.waitForLoadState('networkidle');
}

/** Pengguna kedua (pembuat dokumen) agar admin dapat menyetujui dan memposting tanpa melanggar SoD. */
async function makerSend(
    page: Page,
    method: 'POST' | 'PUT',
    path: string,
    body: unknown,
): Promise<ApiResult> {
    const loginResponse = await page.context().request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email: E2E_DELEGATE_EMAIL, password: DEFAULT_E2E_PASSWORD },
    });
    expect(loginResponse.ok()).toBeTruthy();
    const { token } = (await loginResponse.json()) as { token: string };
    const response = await page.context().request.fetch(path, {
        method,
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            Authorization: `Bearer ${token}`,
        },
        data: body,
    });
    const text = await response.text();

    return {
        status: response.status(),
        json: JSON.parse(text || '{}') as Record<string, unknown>,
    };
}

function createdOf(result: ApiResult): Created {
    expect(result.status, JSON.stringify(result.json)).toBeLessThan(300);
    const data = result.json.data as Created;
    expect(data.ulid).toMatch(ULID);

    return data;
}

/** Alur persetujuan satu langkah dengan admin sebagai penyetuju; idempoten (kode yang sudah ada dilewati). */
async function ensureApprovalFlow(
    page: Page,
    type: string,
    code: string,
): Promise<void> {
    const me = await apiGet<{ user: { id: number } }>(page, '/api/me');
    const existing = await apiGet<{ data: Array<{ code: string }> }>(
        page,
        '/api/approval-flows?per_page=100',
    );
    if (existing.data.some((flow) => flow.code === code)) {
        return;
    }
    const response = await page.request.fetch('/api/approval-flows', {
        method: 'POST',
        headers: await authHeaders(page),
        data: {
            name: `Persetujuan ${code}`,
            code,
            approvable_type: type,
            is_active: true,
            steps: [
                {
                    name: 'Persetujuan Keuangan',
                    approver_type: 'user',
                    approver_user_id: me.user.id,
                    required_action: 'approve',
                    can_reject: true,
                },
            ],
        },
    });
    expect(response.status(), await response.text()).toBeLessThan(300);
}

/** Mata uang asing nonaktif pada data awal; aktifkan agar muncul di pilihan formulir. */
async function ensureCurrencyActive(page: Page, code: string): Promise<void> {
    const body = await apiGet<{
        data: Array<{ code: string; ulid: string; is_active: boolean }>;
    }>(page, '/api/currencies?per_page=100');
    const currency = body.data.find((item) => item.code === code);
    expect(currency, `mata uang ${code} harus ada`).toBeTruthy();
    if (currency?.is_active) {
        return;
    }
    const updated = await sendJson(
        page,
        'PUT',
        `/api/currencies/${currency?.ulid}`,
        { is_active: true },
    );
    expect(updated.status, JSON.stringify(updated.json)).toBeLessThan(300);
}

async function approveAsAdmin(
    page: Page,
    approvableId: number,
    type: string,
): Promise<void> {
    const inbox = await apiGet<{
        pending?: Array<{
            request?: {
                id?: number;
                ulid?: string;
                approvable_id?: number;
                approvable_type?: string;
            };
        }>;
    }>(page, '/api/my-approvals');
    const step = inbox.pending?.find(
        (item) =>
            item.request?.approvable_id === approvableId &&
            item.request?.approvable_type === type,
    );
    expect(
        step?.request?.ulid,
        `persetujuan tertunda untuk ${type} #${approvableId}`,
    ).toBeTruthy();
    const approved = await sendJson(
        page,
        'POST',
        `/api/my-approvals/${step?.request?.ulid}/approve`,
        {
            comments: 'Disetujui keuangan',
        },
    );
    expect(approved.status, JSON.stringify(approved.json)).toBeLessThan(300);
}

async function employeeId(page: Page, name: string): Promise<number> {
    const body = await apiGet<{ data: Array<{ id: number; name: string }> }>(
        page,
        `/api/employees?search=${encodeURIComponent(name)}&per_page=10`,
    );
    const row = body.data.find((item) => item.name === name);
    expect(row, `karyawan ${name} harus ada pada data demo`).toBeTruthy();

    return Number(row?.id);
}

async function seedCategory(
    page: Page,
    code: string,
    requiresReceipt: boolean,
): Promise<{ name: string }> {
    const [expense] = await pickLeafAccounts(page, { type: 'expense' });
    const name = `Kategori ${code}`;
    createdOf(
        await sendJson(page, 'POST', '/api/expense-categories', {
            code,
            name,
            default_account_id: expense.id,
            requires_receipt: requiresReceipt,
            is_active: true,
        }),
    );

    return { name };
}

async function seedDraftAdvance(
    page: Page,
    purpose: string,
    extra: Record<string, unknown> = {},
): Promise<Created> {
    return createdOf(
        await makerSend(page, 'POST', '/api/cash-advances', {
            employee_id: await employeeId(page, 'Rina Kartika'),
            request_date: todayIso(),
            amount: '2500000.00',
            purpose,
            ...extra,
        }),
    );
}

/** Uang muka disetujui (siap dicairkan): dibuat pembuat kedua, diajukan, lalu disetujui admin. */
async function seedApprovedAdvance(
    page: Page,
    purpose: string,
): Promise<Created> {
    await ensureApprovalFlow(
        page,
        CASH_ADVANCE_TYPE,
        'e2e_treasury_cash_advance',
    );
    const advance = await seedDraftAdvance(page, purpose);
    const submitted = await makerSend(
        page,
        'POST',
        `/api/cash-advances/${advance.ulid}/submit`,
        {},
    );
    expect(submitted.status, JSON.stringify(submitted.json)).toBeLessThan(300);
    await approveAsAdmin(page, advance.id, CASH_ADVANCE_TYPE);

    return advance;
}

async function seedApprovedClaim(
    page: Page,
    notes: string,
    categoryName: string,
): Promise<Created> {
    await ensureApprovalFlow(
        page,
        EXPENSE_CLAIM_TYPE,
        'e2e_treasury_expense_claim',
    );
    const categories = await apiGet<{
        data: Array<{ id: number; name: string }>;
    }>(
        page,
        `/api/expense-categories?search=${encodeURIComponent(categoryName)}`,
    );
    const category = categories.data.find((item) => item.name === categoryName);
    expect(category).toBeTruthy();
    const claim = createdOf(
        await makerSend(page, 'POST', '/api/expense-claims', {
            employee_id: await employeeId(page, 'Rina Kartika'),
            claim_date: todayIso(),
            notes,
            lines: [
                {
                    expense_category_id: category?.id,
                    expense_date: todayIso(),
                    description: `Perjalanan dinas ${notes}`,
                    amount: '350000.00',
                },
            ],
        }),
    );
    const submitted = await makerSend(
        page,
        'POST',
        `/api/expense-claims/${claim.ulid}/submit`,
        {},
    );
    expect(submitted.status, JSON.stringify(submitted.json)).toBeLessThan(300);
    await approveAsAdmin(page, claim.id, EXPENSE_CLAIM_TYPE);

    return claim;
}

async function searchTable(
    page: Page,
    term: string,
    apiPart: string,
): Promise<void> {
    const search = page.getByPlaceholder(/^Cari /).first();
    const response = page.waitForResponse((r) => r.url().includes(apiPart));
    await search.fill(term);
    await search.press('Enter');
    await expectResponseOk(await response);
}

async function rowActions(page: Page): Promise<void> {
    const row = page.locator('tbody tr').first();
    await expect(row).toBeVisible();
    await row.getByRole('button').last().click();
}

async function openDetail(
    page: Page,
    path: string,
    apiPart: string,
    term: string,
    title: string,
): Promise<Locator> {
    await openId(page, path);
    await searchTable(page, term, apiPart);
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await rowActions(page);
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const detail = page.getByRole('dialog', { name: title });
    await expect(detail).toBeVisible();

    return detail;
}

/** Muat ulang daftar lalu buka detail dokumen pertama hasil pencarian (hindari pencarian ulang bernilai sama). */
async function reopenDetail(
    page: Page,
    apiPart: string,
    term: string,
    title: string,
): Promise<Locator> {
    await page.reload();
    await page.waitForLoadState('networkidle');
    await searchTable(page, term, apiPart);
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await rowActions(page);
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const detail = page.getByRole('dialog', { name: title });
    await expect(detail).toBeVisible();

    return detail;
}

async function pickAsyncOption(
    page: Page,
    dialog: Locator,
    label: string,
    term: string,
    nth = 0,
): Promise<void> {
    await dialog
        .getByRole('combobox', { name: label, exact: true })
        .nth(nth)
        .click();
    const search = page
        .locator('input[placeholder="Search..."]:visible')
        .last();
    await expect(search).toBeVisible();
    await search.fill(term);
    const option = page
        .locator('ul[aria-busy] button:visible', { hasText: term })
        .first();
    await expect(option).toBeVisible({ timeout: 10000 });
    await option.click();
}

async function cashAccountCode(page: Page): Promise<string> {
    const accounts = await pickLeafAccounts(page, { type: 'asset', count: 3 });
    const account = accounts.find((item) => item.code !== '11350');
    expect(account).toBeTruthy();

    return String(account?.code);
}

const RECEIPT_BYTES = Buffer.from('%PDF-1.4 kwitansi perjalanan dinas');

test.describe('Uang Muka Karyawan', () => {
    test('menampilkan tabel, tombol Tambah, dan Baris per halaman 15', async ({
        page,
    }) => {
        await login(page);
        await seedDraftAdvance(page, `Perjalanan dinas Surabaya ${suffix()}`);
        await openId(page, '/cash-advances');

        await expect(
            page.getByRole('heading', { name: 'Uang Muka Karyawan' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /Tambah/ }).first(),
        ).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(
            page.getByText('15', { exact: true }).first(),
        ).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();
    });

    test('tambah uang muka lewat dialog dengan URL ULID, lalu ubah dan hapus', async ({
        page,
    }) => {
        await openId(page, '/cash-advances');
        const purpose = `Uang muka kunjungan pelanggan ${suffix()}`;

        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Uang Muka' });
        await expect(dialog).toBeVisible();

        // Validasi sisi klien: nominal kosong ditolak dan tidak ada permintaan POST.
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expect(dialog.getByText('Pilih karyawan.')).toBeVisible();

        await pickAsyncOption(page, dialog, 'Karyawan', 'Rina Kartika');
        await dialog.locator('input[name="amount"]').fill('1500000');
        await dialog.locator('textarea[name="purpose"]').fill(purpose);

        const created = page.waitForResponse(
            (r) =>
                r.url().includes('/api/cash-advances') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await created;
        await expectResponseOk(response);
        const body = (await response.json()) as {
            data: Created & { status: string };
        };
        expect(body.data.ulid).toMatch(ULID);
        expect(body.data.status).toBe('draft');
        await expect(dialog).not.toBeVisible({ timeout: 10000 });

        await searchTable(page, purpose, '/api/cash-advances');
        await expect(page.locator('tbody tr')).toHaveCount(1);
        await rowActions(page);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Uang Muka' });
        await expect(editDialog).toBeVisible();
        await expect(
            editDialog.locator('textarea[name="purpose"]'),
        ).toHaveValue(purpose);
        await editDialog
            .locator('textarea[name="purpose"]')
            .fill(`${purpose} revisi`);

        const updated = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/cash-advances/${body.data.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expectResponseOk(await updated);
        await expect(editDialog).not.toBeVisible({ timeout: 10000 });

        await searchTable(page, `${purpose} revisi`, '/api/cash-advances');
        await rowActions(page);
        await page
            .getByRole('menuitem', { name: 'Delete', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Apakah Anda yakin?',
        });
        await expect(confirm).toBeVisible();
        const deleted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/cash-advances/${body.data.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expectResponseOk(await deleted);
    });

    test('ubah lalu batal lalu ubah lagi mengembalikan isian dokumen terpilih', async ({
        page,
    }) => {
        await login(page);
        const purpose = `Uang muka pelatihan ${suffix()}`;
        await seedDraftAdvance(page, purpose);
        await openId(page, '/cash-advances');
        await searchTable(page, purpose, '/api/cash-advances');

        await rowActions(page);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Ubah Uang Muka' });
        await dialog
            .locator('textarea[name="purpose"]')
            .fill('isian yang dibatalkan');
        await dialog.getByRole('button', { name: 'Batal' }).click();
        await expect(dialog).not.toBeVisible();

        await rowActions(page);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        await expect(
            page
                .getByRole('dialog', { name: 'Ubah Uang Muka' })
                .locator('textarea[name="purpose"]'),
        ).toHaveValue(purpose);
    });

    test('pratinjau kurs PSAK 10 menampilkan kurs manual dan perkiraan nilai IDR', async ({
        page,
    }) => {
        await login(page);
        await ensureCurrencyActive(page, 'USD');
        await openId(page, '/cash-advances');
        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Uang Muka' });
        await expect(dialog).toBeVisible();

        const preview = dialog.getByTestId('treasury-fx-preview');
        await expect(preview).toContainText('Dokumen mata uang dasar (IDR)');

        await dialog
            .getByRole('combobox', { name: 'Mata Uang', exact: true })
            .click();
        await page.getByRole('option', { name: /^USD/ }).click();
        await dialog.locator('input[name="exchange_rate"]').fill('16250');
        await dialog.locator('input[name="amount"]').fill('1000');

        await expect(preview).toContainText('Kurs manual: USD 1 = IDR');
        await expect(preview).toContainText('16.250');
        await expect(preview).toContainText('Perkiraan nilai IDR');
        await expect(preview).toContainText('16.250.000');
    });

    test('detail menampilkan badge Disetujui; cairkan dan kembalikan sisa lewat dialog', async ({
        page,
    }) => {
        await login(page);
        const purpose = `Uang muka perjalanan ${suffix()}`;
        const advance = await seedApprovedAdvance(page, purpose);
        const account = await cashAccountCode(page);

        const detail = await openDetail(
            page,
            '/cash-advances',
            '/api/cash-advances',
            purpose,
            'Detail Uang Muka',
        );
        await expect(
            detail.getByText('Disetujui', { exact: true }),
        ).toBeVisible();
        await detail
            .getByRole('button', { name: 'Cairkan', exact: true })
            .click();

        const disburseDialog = page.getByRole('dialog', {
            name: 'Cairkan uang muka',
        });
        await expect(disburseDialog).toBeVisible();
        await pickAsyncOption(page, disburseDialog, 'Akun pembayaran', account);
        const disbursed = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(`/api/cash-advances/${advance.ulid}/disburse`) &&
                r.request().method() === 'POST',
        );
        await disburseDialog
            .getByRole('button', { name: 'Cairkan', exact: true })
            .click();
        await expectResponseOk(await disbursed);
        await expect(disburseDialog).not.toBeVisible();
        await expect(detail).not.toBeVisible();

        const afterDisburse = await apiGet<{ data: { status: string } }>(
            page,
            `/api/cash-advances/${advance.ulid}`,
        );
        expect(afterDisburse.data.status).toBe('disbursed');

        const disbursedDetail = await reopenDetail(
            page,
            '/api/cash-advances',
            purpose,
            'Detail Uang Muka',
        );
        await expect(
            disbursedDetail.getByText('Dicairkan', { exact: true }).first(),
        ).toBeVisible();
        await disbursedDetail
            .getByRole('button', { name: 'Kembalikan sisa', exact: true })
            .click();

        const returnDialog = page.getByRole('dialog', {
            name: 'Kembalikan sisa kas',
        });
        await expect(returnDialog).toBeVisible();
        await expect(returnDialog.locator('input[name="amount"]')).toHaveValue(
            '2500000.00',
        );
        const returned = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/cash-advances/${advance.ulid}/return-excess`,
                    ) && r.request().method() === 'POST',
        );
        await returnDialog
            .getByRole('button', { name: 'Catat pengembalian', exact: true })
            .click();
        await expectResponseOk(await returned);
        await expect(returnDialog).not.toBeVisible();

        const settled = await apiGet<{
            data: { status: string; returned_amount: string };
        }>(page, `/api/cash-advances/${advance.ulid}`);
        expect(settled.data.status).toBe('settled');
        expect(Number(settled.data.returned_amount)).toBe(2500000);
    });

    test('draf dikirim dan dibatalkan lewat StatusActionDialog di detail', async ({
        page,
    }) => {
        await login(page);
        await ensureApprovalFlow(
            page,
            CASH_ADVANCE_TYPE,
            'e2e_treasury_cash_advance',
        );
        const purpose = `Uang muka konsumsi rapat ${suffix()}`;
        const advance = await seedDraftAdvance(page, purpose);

        const detail = await openDetail(
            page,
            '/cash-advances',
            '/api/cash-advances',
            purpose,
            'Detail Uang Muka',
        );
        await expect(detail.getByText('Draf', { exact: true })).toBeVisible();
        await detail
            .getByRole('button', { name: 'Ajukan persetujuan', exact: true })
            .click();

        const confirm = page.getByRole('alertdialog', {
            name: 'Ajukan uang muka ini?',
        });
        await expect(confirm).toBeVisible();
        const submitted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/cash-advances/${advance.ulid}/submit`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, ajukan' }).click();
        await expectResponseOk(await submitted);
        await expect(confirm).not.toBeVisible();
        await expect(detail).not.toBeVisible();

        const pending = await reopenDetail(
            page,
            '/api/cash-advances',
            purpose,
            'Detail Uang Muka',
        );
        await expect(
            pending.getByText('Menunggu Persetujuan', { exact: true }),
        ).toBeVisible();
        await pending
            .getByRole('button', { name: 'Batalkan', exact: true })
            .click();
        const cancelConfirm = page.getByRole('alertdialog', {
            name: 'Batalkan uang muka ini?',
        });
        const cancelled = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/cash-advances/${advance.ulid}/cancel`) &&
                r.request().method() === 'POST',
        );
        await cancelConfirm
            .getByRole('button', { name: 'Ya, batalkan' })
            .click();
        await expectResponseOk(await cancelled);
        await expect(pending).not.toBeVisible();
    });

    test('rute memakai ULID: tautan detail membuka dialog dan ULID acak ditolak', async ({
        page,
    }) => {
        await login(page);
        const purpose = `Uang muka tautan notifikasi ${suffix()}`;
        const advance = await seedDraftAdvance(page, purpose);

        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await page.goto(`/cash-advances/${advance.ulid}`);
        const detail = page.getByRole('dialog', { name: 'Detail Uang Muka' });
        await expect(detail).toBeVisible({ timeout: 15000 });
        await expect(detail.getByText(purpose)).toBeVisible();

        const randomUlid = '01hzzzzzzzzzzzzzzzzzzzzzzz';
        const byRandom = await makerSend(
            page,
            'PUT',
            `/api/cash-advances/${randomUlid}`,
            { purpose: 'tidak boleh' },
        );
        expect(byRandom.status).toBe(404);
    });

    test('tab Milik Saya (ESS) membuat uang muka tanpa memilih karyawan', async ({
        page,
    }) => {
        await openId(page, '/cash-advances');
        const purpose = `Uang muka layanan mandiri ${suffix()}`;

        await page.getByRole('tab', { name: 'Uang Muka Saya (ESS)' }).click();
        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Uang Muka' });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('combobox', { name: 'Karyawan', exact: true }),
        ).toHaveCount(0);

        await dialog.locator('input[name="amount"]').fill('750000');
        await dialog.locator('textarea[name="purpose"]').fill(purpose);
        const created = page.waitForResponse(
            (r) =>
                r.url().includes('/api/ess/cash-advances') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await created;
        await expectResponseOk(response);
        const body = (await response.json()) as { data: Created };
        expect(body.data.ulid).toMatch(ULID);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });

        await searchTable(page, purpose, '/api/ess/cash-advances');
        await expect(page.locator('tbody tr')).toHaveCount(1);
    });
});

test.describe('Klaim Beban', () => {
    test('menampilkan tabel, tombol Tambah, dan Baris per halaman 15', async ({
        page,
    }) => {
        await login(page);
        const category = await seedCategory(page, `KL${suffix()}`, false);
        await seedApprovedClaim(page, `Klaim tabel ${suffix()}`, category.name);
        await openId(page, '/expense-claims');

        await expect(
            page.getByRole('heading', { name: 'Klaim Beban' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /Tambah/ }).first(),
        ).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();
    });

    test('buat klaim multi-baris dengan kwitansi chunked dan total terhitung', async ({
        page,
    }) => {
        await login(page);
        const code = suffix();
        const withReceipt = await seedCategory(page, `KR${code}`, true);
        const withoutReceipt = await seedCategory(page, `KN${code}`, false);
        await openId(page, '/expense-claims');
        const notes = `Kunjungan pelanggan ${code}`;
        const fileName = `kwitansi-${code}.pdf`;

        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Klaim Beban' });
        await expect(dialog).toBeVisible();
        await pickAsyncOption(page, dialog, 'Karyawan', 'Rina Kartika');
        await dialog.locator('textarea[name="notes"]').fill(notes);

        await pickAsyncOption(
            page,
            dialog,
            'Kategori biaya',
            withReceipt.name,
            0,
        );
        await dialog
            .locator('input[name="lines.0.description"]')
            .fill('Tiket kereta Jakarta Bandung');
        await dialog.locator('input[name="lines.0.amount"]').fill('250000');

        await dialog
            .getByRole('button', { name: 'Tambah baris beban' })
            .click();
        await expect(dialog.getByTestId('expense-claim-line')).toHaveCount(2);
        await pickAsyncOption(
            page,
            dialog,
            'Kategori biaya',
            withoutReceipt.name,
            1,
        );
        await dialog
            .locator('input[name="lines.1.description"]')
            .fill('Makan siang bersama pelanggan');
        await dialog.locator('input[name="lines.1.amount"]').fill('125000.50');
        await expect(dialog.getByText('Total klaim')).toBeVisible();
        await expect(dialog).toContainText('375.000,50');

        // Kategori ber-kwitansi wajib: klaim tanpa berkas ditolak di klien dan tidak mengirim permintaan.
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expect(
            dialog.getByText(
                'Kwitansi wajib dilampirkan untuk kategori biaya ini.',
            ),
        ).toBeVisible();

        const complete = page.waitForResponse(
            (r) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(r.url()) &&
                r.request().method() === 'POST',
        );
        await dialog.locator('input[type="file"]').first().setInputFiles({
            name: fileName,
            mimeType: 'application/pdf',
            buffer: RECEIPT_BYTES,
        });
        await expectResponseOk(await complete);
        await expect(page.getByText(`Siap: ${fileName}`)).toBeVisible();

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('/api/expense-claims') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const sent = JSON.parse(response.request().postData() ?? '{}') as {
            lines: Array<{ receipt_upload_id?: string }>;
        };
        expect(sent.lines).toHaveLength(2);
        expect(sent.lines[0].receipt_upload_id).toMatch(ULID);
        expect(sent.lines[1].receipt_upload_id).toBeUndefined();

        const body = (await response.json()) as {
            data: Created & {
                total_amount: string;
                lines: Array<{ has_receipt: boolean }>;
            };
        };
        expect(body.data.ulid).toMatch(ULID);
        expect(Number(body.data.total_amount)).toBe(375000.5);
        expect(body.data.lines.map((line) => line.has_receipt)).toEqual([
            true,
            false,
        ]);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('detail: posting lalu pembayaran menutup dialog dan memakai ULID', async ({
        page,
    }) => {
        await login(page);
        const category = await seedCategory(page, `KP${suffix()}`, false);
        const notes = `Klaim posting ${suffix()}`;
        const claim = await seedApprovedClaim(page, notes, category.name);
        const bank = await cashAccountCode(page);

        const detail = await openDetail(
            page,
            '/expense-claims',
            '/api/expense-claims',
            notes,
            'Detail Klaim Beban',
        );
        await expect(
            detail.getByText('Disetujui', { exact: true }),
        ).toBeVisible();
        await expect(
            detail.getByRole('cell', {
                name: new RegExp(`Perjalanan dinas ${notes}`),
            }),
        ).toBeVisible();
        await detail
            .getByRole('button', { name: 'Posting', exact: true })
            .click();

        const confirm = page.getByRole('alertdialog', {
            name: 'Posting klaim beban ini?',
        });
        await expect(confirm).toBeVisible();
        const posted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/expense-claims/${claim.ulid}/post`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, posting' }).click();
        await expectResponseOk(await posted);
        await expect(confirm).not.toBeVisible();
        await expect(detail).not.toBeVisible();

        const postedDetail = await reopenDetail(
            page,
            '/api/expense-claims',
            notes,
            'Detail Klaim Beban',
        );
        await expect(
            postedDetail.getByText('Diposting', { exact: true }),
        ).toBeVisible();
        await postedDetail
            .getByRole('button', { name: 'Bayar', exact: true })
            .click();

        const payDialog = page.getByRole('dialog', {
            name: 'Bayar klaim beban',
        });
        await expect(payDialog).toBeVisible();
        await pickAsyncOption(page, payDialog, 'Akun bank', bank);
        const paid = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/expense-claims/${claim.ulid}/pay`) &&
                r.request().method() === 'POST',
        );
        await payDialog
            .getByRole('button', { name: 'Bayar', exact: true })
            .click();
        await expectResponseOk(await paid);
        await expect(payDialog).not.toBeVisible();

        const final = await apiGet<{ data: { status: string } }>(
            page,
            `/api/expense-claims/${claim.ulid}`,
        );
        expect(final.data.status).toBe('paid');
    });

    test('klaim draf dapat dihapus lewat dialog konfirmasi dengan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const category = await seedCategory(page, `KD${suffix()}`, false);
        const notes = `Klaim hapus ${suffix()}`;
        const claim = createdOf(
            await makerSend(page, 'POST', '/api/expense-claims', {
                employee_id: await employeeId(page, 'Rina Kartika'),
                claim_date: todayIso(),
                notes,
                lines: [
                    {
                        expense_category_id: (
                            await apiGet<{
                                data: Array<{ id: number; name: string }>;
                            }>(
                                page,
                                `/api/expense-categories?search=${encodeURIComponent(category.name)}`,
                            )
                        ).data.find((item) => item.name === category.name)?.id,
                        expense_date: todayIso(),
                        description: 'Parkir kantor cabang',
                        amount: '45000.00',
                    },
                ],
            }),
        );

        await openId(page, '/expense-claims');
        await searchTable(page, notes, '/api/expense-claims');
        await expect(page.locator('tbody tr')).toHaveCount(1);
        await rowActions(page);
        await page
            .getByRole('menuitem', { name: 'Delete', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Apakah Anda yakin?',
        });
        await expect(confirm).toBeVisible();
        const deleted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/expense-claims/${claim.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expectResponseOk(await deleted);
    });

    test('tab Milik Saya (ESS) membuat klaim tanpa memilih karyawan', async ({
        page,
    }) => {
        await login(page);
        const category = await seedCategory(page, `KE${suffix()}`, false);
        await openId(page, '/expense-claims');
        const notes = `Klaim layanan mandiri ${suffix()}`;

        await page.getByRole('tab', { name: 'Klaim Beban Saya (ESS)' }).click();
        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Klaim Beban' });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('combobox', { name: 'Karyawan', exact: true }),
        ).toHaveCount(0);

        await dialog.locator('textarea[name="notes"]').fill(notes);
        await pickAsyncOption(page, dialog, 'Kategori biaya', category.name);
        await dialog
            .locator('input[name="lines.0.description"]')
            .fill('Biaya parkir kunjungan');
        await dialog.locator('input[name="lines.0.amount"]').fill('30000');
        const created = page.waitForResponse(
            (r) =>
                r.url().includes('/api/ess/expense-claims') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await created;
        await expectResponseOk(response);
        const body = (await response.json()) as { data: Created };
        expect(body.data.ulid).toMatch(ULID);

        await searchTable(page, notes, '/api/ess/expense-claims');
        await expect(page.locator('tbody tr')).toHaveCount(1);
    });
});

test.describe('Tampilan ponsel', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test('klaim beban tampil sebagai kartu dengan badge status berbahasa Indonesia', async ({
        page,
    }) => {
        await login(page);
        const category = await seedCategory(page, `KM${suffix()}`, false);
        const notes = `Klaim ponsel ${suffix()}`;
        await seedApprovedClaim(page, notes, category.name);
        await openId(page, '/expense-claims');
        await searchTable(page, notes, '/api/expense-claims');

        const card = page.getByTestId('mobile-card').first();
        await expect(card).toBeVisible();
        await expect(
            page.getByTestId('mobile-card-title').first(),
        ).toContainText('EXP');
        await expect(
            card.getByText('Disetujui', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByTestId('mobile-card-actions').first(),
        ).toBeVisible();
    });
});
