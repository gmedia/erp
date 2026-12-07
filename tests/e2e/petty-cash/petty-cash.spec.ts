import { expect, test, type Locator, type Page } from '@playwright/test';
import { apiGet, sendJson } from '../business-flows/helpers';
import { pickLeafAccounts } from '../fixtures/accounting';
import { DEFAULT_E2E_PASSWORD, E2E_DELEGATE_EMAIL, expectResponseOk, login } from '../helpers';

/**
 * T3B-PR4a (#1051): Kategori Biaya + Kas Kecil (dana & voucher).
 *
 * Setiap test mandiri: menyiapkan kategori, dana, dan voucher sendiri lewat API
 * (kunci URL = ULID) lalu mengemudikan UI berbahasa Indonesia. Tidak ada data acuan
 * dari seed atau dari test lain.
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;

interface Created {
    id: number;
    ulid: string;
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

/**
 * Pembuat voucher kedua. Aplikasi menolak pembuat memposting vouchernya sendiri
 * (segregation of duties), jadi voucher disiapkan oleh pengguna lain.
 */
async function makerSend(
    page: Page,
    method: 'POST' | 'PUT',
    path: string,
    body: unknown,
): Promise<{ status: number; json: Record<string, unknown> }> {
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

    return { status: response.status(), json: JSON.parse(text || '{}') as Record<string, unknown> };
}

async function createdOf(
    result: { status: number; json: Record<string, unknown> },
): Promise<Created> {
    expect(result.status, JSON.stringify(result.json)).toBeLessThan(300);
    const data = result.json.data as Created;
    expect(data.ulid).toMatch(ULID);

    return data;
}

async function seedCategory(page: Page, code: string): Promise<Created> {
    const [expense] = await pickLeafAccounts(page, { type: 'expense' });

    return createdOf(
        await sendJson(page, 'POST', '/api/expense-categories', {
            code,
            name: `Kategori ${code}`,
            default_account_id: expense.id,
            requires_receipt: false,
            is_active: true,
        }),
    );
}

async function seedFundWithBalance(
    page: Page,
    code: string,
): Promise<{ fund: Created; name: string }> {
    const [fundAccount, cashSource] = await pickLeafAccounts(page, {
        type: 'asset',
        count: 2,
    });
    const branches = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/branches?per_page=5',
    );
    const name = `Dana ${code}`;
    const fund = await createdOf(
        await sendJson(page, 'POST', '/api/petty-cash-funds', {
            code,
            name,
            branch_id: branches.data[0].id,
            gl_account_id: fundAccount.id,
            imprest_limit: '5000000.00',
            is_active: true,
        }),
    );
    const opening = await createdOf(
        await makerSend(page, 'POST', '/api/petty-cash-transactions', {
            petty_cash_fund_id: fund.id,
            type: 'opening',
            transaction_date: '2026-12-01',
            amount: '2000000.00',
            description: `Pengisian awal ${code}`,
            counterpart_account_id: cashSource.id,
        }),
    );
    const posted = await sendJson(
        page,
        'POST',
        `/api/petty-cash-transactions/${opening.ulid}/post`,
        {},
    );
    expect(posted.status, JSON.stringify(posted.json)).toBeLessThan(300);

    return { fund, name };
}

async function seedDraftVoucher(
    page: Page,
    fund: Created,
    category: Created,
    description: string,
): Promise<Created> {
    return createdOf(
        await makerSend(page, 'POST', '/api/petty-cash-transactions', {
            petty_cash_fund_id: fund.id,
            type: 'disbursement',
            transaction_date: '2026-12-03',
            amount: '45000.00',
            description,
            expense_category_id: category.id,
        }),
    );
}

async function searchTable(page: Page, term: string, apiPart: string): Promise<void> {
    const search = page.getByPlaceholder(/^Cari /).first();
    const response = page.waitForResponse((r) => r.url().includes(apiPart));
    await search.fill(term);
    await search.press('Enter');
    await expectResponseOk(await response);
}

async function rowActions(page: Page, term: string): Promise<void> {
    const row = page.locator('tbody tr', { hasText: term }).first();
    await expect(row).toBeVisible();
    await row.getByRole('button').last().click();
}

const RECEIPT_BYTES = Buffer.from('%PDF-1.4 bukti kas kecil');

async function pickAsyncOption(page: Page, dialog: Locator, label: string, term: string): Promise<void> {
    await dialog.getByRole('combobox', { name: label, exact: true }).click();
    const search = page.locator('input[placeholder="Search..."]:visible').last();
    await expect(search).toBeVisible();
    await search.fill(term);
    const option = page.locator('ul[aria-busy] button:visible', { hasText: term }).first();
    await expect(option).toBeVisible({ timeout: 10000 });
    await option.click();
}

async function pickCalendarDay(page: Page, dialog: Locator, label: string): Promise<void> {
    await dialog.getByRole('button', { name: label, exact: true }).click();
    const calendar = page
        .locator('[data-slot="popover-content"][data-state="open"]')
        .filter({ has: page.locator('[data-slot="calendar"]') });
    await expect(calendar).toBeVisible();
    const day = calendar.locator('button[data-date$="-15"]').first();
    await expect(day).toBeVisible();
    await day.click();
    await expect(calendar).toBeHidden();
}

async function fundBalance(page: Page, fund: Created): Promise<number> {
    const body = await apiGet<{ data: { current_balance: string } }>(
        page,
        `/api/petty-cash-funds/${fund.ulid}`,
    );

    return Number(body.data.current_balance);
}

async function openVoucherDetail(page: Page, description: string): Promise<Locator> {
    await openId(page, '/petty-cash');
    await searchTable(page, description, '/api/petty-cash-transactions');
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await rowActions(page, '');
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const detail = page.getByRole('dialog', { name: 'Detail Voucher' });
    await expect(detail).toBeVisible();

    return detail;
}

test.describe('Kategori Biaya', () => {
    test('menampilkan tabel, tombol Tambah, dan Baris per halaman 15', async ({ page }) => {
        await login(page);
        await seedCategory(page, `KT${suffix()}`);
        await openId(page, '/expense-categories');

        await expect(page.getByRole('heading', { name: 'Kategori Biaya' })).toBeVisible();
        await expect(page.getByRole('button', { name: /Tambah/ }).first()).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();
    });

    test('tambah kategori lewat dialog dengan tombol Tambah', async ({ page }) => {
        await openId(page, '/expense-categories');
        const code = `AD${suffix()}`;

        await page.getByRole('button', { name: /Tambah/ }).first().click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await dialog.locator('input[name="code"]').fill(code);
        await dialog.locator('input[name="name"]').fill(`Kategori ${code}`);

        const saved = page.waitForResponse(
            (r) => r.url().includes('/api/expense-categories') && r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Tambah', exact: true }).click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as { data: Created };
        expect(body.data.ulid).toMatch(ULID);

        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('ubah kategori memakai tombol Perbarui', async ({ page }) => {
        await login(page);
        const code = `ED${suffix()}`;
        const category = await seedCategory(page, code);
        await openId(page, '/expense-categories');
        await searchTable(page, code, '/api/expense-categories');

        await rowActions(page, code);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await dialog.locator('input[name="name"]').fill(`Kategori Revisi ${code}`);

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/expense-categories/${category.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await dialog.getByRole('button', { name: 'Perbarui', exact: true }).click();
        await expectResponseOk(await saved);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('hapus kategori lewat dialog konfirmasi dengan URL ULID', async ({ page }) => {
        await login(page);
        const code = `DL${suffix()}`;
        const category = await seedCategory(page, code);
        await openId(page, '/expense-categories');
        await searchTable(page, code, '/api/expense-categories');

        await rowActions(page, code);
        await page.getByRole('menuitem', { name: 'Delete', exact: true }).click();

        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toBeVisible();
        const deleted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/expense-categories/${category.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expectResponseOk(await deleted);
    });
});

test.describe('Dana Kas Kecil', () => {
    test('tab Dana menampilkan saldo dan indikator batas imprest', async ({ page }) => {
        await login(page);
        const { name } = await seedFundWithBalance(page, `KF${suffix()}`);
        await openId(page, '/petty-cash');
        await page.getByRole('tab', { name: 'Dana (Imprest)' }).click();
        await searchTable(page, name, '/api/petty-cash-funds');

        await expect(page.getByText(name).first()).toBeVisible();
        await expect(page.getByText(/dari batas imprest/).first()).toBeVisible();
    });

    test('ubah dana kas kecil lewat dialog dengan URL ULID', async ({ page }) => {
        await login(page);
        const { fund, name } = await seedFundWithBalance(page, `KE${suffix()}`);
        await openId(page, '/petty-cash');
        await page.getByRole('tab', { name: 'Dana (Imprest)' }).click();
        await searchTable(page, name, '/api/petty-cash-funds');

        await rowActions(page, name);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        await dialog.locator('input[name="name"]').fill(`${name} Revisi`);

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/petty-cash-funds/${fund.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await dialog.getByRole('button', { name: 'Perbarui', exact: true }).click();
        await expectResponseOk(await saved);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });
});

test.describe('Voucher Kas Kecil', () => {
    test('posting voucher draf lewat StatusActionDialog', async ({ page }) => {
        await login(page);
        const code = `VP${suffix()}`;
        const { fund } = await seedFundWithBalance(page, code);
        const category = await seedCategory(page, `CP${suffix()}`);
        const description = `Materai dan perangko ${code}`;
        const voucher = await seedDraftVoucher(page, fund, category, description);

        await openId(page, '/petty-cash');
        await searchTable(page, description, '/api/petty-cash-transactions');
        await expect(page.locator('tbody tr')).toHaveCount(1);
        await rowActions(page, '');
        await page.getByRole('menuitem', { name: 'Posting', exact: true }).click();

        const confirm = page.getByRole('alertdialog', { name: 'Posting voucher ini?' });
        await expect(confirm).toBeVisible();
        const posted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/petty-cash-transactions/${voucher.ulid}/post`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, posting' }).click();
        await expectResponseOk(await posted);
    });

    test('batalkan voucher terposting lewat StatusActionDialog', async ({ page }) => {
        await login(page);
        const code = `VC${suffix()}`;
        const { fund } = await seedFundWithBalance(page, code);
        const category = await seedCategory(page, `CC${suffix()}`);
        const description = `Biaya parkir dan tol ${code}`;
        const voucher = await seedDraftVoucher(page, fund, category, description);
        const posted = await sendJson(
            page,
            'POST',
            `/api/petty-cash-transactions/${voucher.ulid}/post`,
            {},
        );
        expect(posted.status, JSON.stringify(posted.json)).toBeLessThan(300);

        await openId(page, '/petty-cash');
        await searchTable(page, description, '/api/petty-cash-transactions');
        await expect(page.locator('tbody tr')).toHaveCount(1);
        await rowActions(page, '');
        await page.getByRole('menuitem', { name: 'Batalkan', exact: true }).click();

        const confirm = page.getByRole('alertdialog', { name: 'Batalkan voucher ini?' });
        await expect(confirm).toBeVisible();
        const cancelled = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/petty-cash-transactions/${voucher.ulid}/cancel`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, batalkan' }).click();
        await expectResponseOk(await cancelled);
    });

    test('rute voucher memakai ULID dan menolak ULID acak', async ({ page }) => {
        await login(page);
        const code = `VU${suffix()}`;
        const { fund } = await seedFundWithBalance(page, code);
        const category = await seedCategory(page, `CU${suffix()}`);
        const voucher = await seedDraftVoucher(page, fund, category, `Konsumsi rapat ${code}`);

        const byUlid = await makerSend(page, 'PUT', `/api/petty-cash-transactions/${voucher.ulid}`, {
            description: `Konsumsi rapat revisi ${code}`,
        });
        expect(byUlid.status).toBeLessThan(300);

        const randomUlid = '01hzzzzzzzzzzzzzzzzzzzzzzz';
        const byRandom = await makerSend(page, 'PUT', `/api/petty-cash-transactions/${randomUlid}`, {
            description: 'tidak boleh',
        });
        expect(byRandom.status).toBe(404);
    });
});

test.describe('Form dan dialog Kas Kecil', () => {
    test('buat voucher lewat form dengan unggah kwitansi chunked', async ({ page }) => {
        await login(page);
        const code = `VF${suffix()}`;
        const { name } = await seedFundWithBalance(page, code);
        const categoryCode = `CF${suffix()}`;
        await seedCategory(page, categoryCode);
        const description = `Pembelian alat tulis ${code}`;
        const fileName = `kwitansi-${code}.pdf`;

        await openId(page, '/petty-cash');
        await page.getByRole('button', { name: /Tambah/ }).first().click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Voucher' });
        await expect(dialog).toBeVisible();

        await pickAsyncOption(page, dialog, 'Dana', name);
        await pickCalendarDay(page, dialog, 'Tanggal transaksi');
        await dialog.locator('input[name="amount"]').fill('45000');
        await dialog.locator('textarea[name="description"]').fill(description);
        await pickAsyncOption(page, dialog, 'Kategori biaya', `Kategori ${categoryCode}`);

        const complete = page.waitForResponse(
            (r) => /\/api\/uploads\/[^/]+\/complete$/.test(r.url()) && r.request().method() === 'POST',
        );
        await dialog.locator('input[type="file"]').setInputFiles({
            name: fileName,
            mimeType: 'application/pdf',
            buffer: RECEIPT_BYTES,
        });
        await expectResponseOk(await complete);
        await expect(page.getByText(`Siap: ${fileName}`)).toBeVisible();

        const saved = page.waitForResponse(
            (r) => r.url().includes('/api/petty-cash-transactions') && r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Tambah', exact: true }).click();
        const response = await saved;
        await expectResponseOk(response);
        expect(response.request().postData() ?? '').toContain('receipt_upload_id');
        const body = (await response.json()) as { data: Created & { has_receipt: boolean } };
        expect(body.data.ulid).toMatch(ULID);
        expect(body.data.has_receipt).toBe(true);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('detail voucher: badge Draf, posting menutup dialog dan saldo dana terbarui', async ({ page }) => {
        await login(page);
        const code = `VD${suffix()}`;
        const { fund } = await seedFundWithBalance(page, code);
        const category = await seedCategory(page, `CD${suffix()}`);
        const description = `Biaya fotokopi ${code}`;
        const voucher = await seedDraftVoucher(page, fund, category, description);
        const before = await fundBalance(page, fund);

        const detail = await openVoucherDetail(page, description);
        await expect(detail.getByText('Draf', { exact: true })).toBeVisible();
        await detail.getByRole('button', { name: 'Posting', exact: true }).click();

        const confirm = page.getByRole('alertdialog', { name: 'Posting voucher ini?' });
        await expect(confirm).toBeVisible();
        const posted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/petty-cash-transactions/${voucher.ulid}/post`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, posting' }).click();
        await expectResponseOk(await posted);

        await expect(confirm).not.toBeVisible();
        await expect(detail).not.toBeVisible();
        expect(await fundBalance(page, fund)).toBe(before - 45000);
    });

    test('detail voucher: badge Diposting, pembatalan menutup dialog dan saldo dana pulih', async ({ page }) => {
        await login(page);
        const code = `VB${suffix()}`;
        const { fund } = await seedFundWithBalance(page, code);
        const category = await seedCategory(page, `CB${suffix()}`);
        const description = `Biaya kurir ${code}`;
        const voucher = await seedDraftVoucher(page, fund, category, description);
        const posted = await sendJson(
            page,
            'POST',
            `/api/petty-cash-transactions/${voucher.ulid}/post`,
            {},
        );
        expect(posted.status, JSON.stringify(posted.json)).toBeLessThan(300);
        const before = await fundBalance(page, fund);

        const detail = await openVoucherDetail(page, description);
        await expect(detail.getByText('Diposting', { exact: true })).toBeVisible();
        await detail.getByRole('button', { name: 'Batalkan', exact: true }).click();

        const confirm = page.getByRole('alertdialog', { name: 'Batalkan voucher ini?' });
        await expect(confirm).toBeVisible();
        const cancelled = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/petty-cash-transactions/${voucher.ulid}/cancel`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, batalkan' }).click();
        await expectResponseOk(await cancelled);

        await expect(confirm).not.toBeVisible();
        await expect(detail).not.toBeVisible();
        expect(await fundBalance(page, fund)).toBe(before + 45000);
    });

    test('buat dana lewat form lalu buka dialog Ringkasan Pengisian Ulang', async ({ page }) => {
        await login(page);
        const code = `FF${suffix()}`;
        const name = `Dana Baru ${code}`;
        const [fundAccount] = await pickLeafAccounts(page, { type: 'asset' });
        const branches = await apiGet<{ data: Array<{ id: number; name: string }> }>(
            page,
            '/api/branches?per_page=5',
        );

        await openId(page, '/petty-cash');
        await page.getByRole('tab', { name: 'Dana (Imprest)' }).click();
        await page.getByRole('button', { name: /Tambah/ }).first().click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Dana' });
        await expect(dialog).toBeVisible();

        await dialog.locator('input[name="code"]').fill(code);
        await dialog.locator('input[name="name"]').fill(name);
        await pickAsyncOption(page, dialog, 'Cabang', branches.data[0].name);
        await pickAsyncOption(page, dialog, 'Akun GL', fundAccount.code);
        await dialog.locator('input[name="imprest_limit"]').fill('3000000');

        const saved = page.waitForResponse(
            (r) => r.url().includes('/api/petty-cash-funds') && r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Tambah', exact: true }).click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as { data: Created };
        expect(body.data.ulid).toMatch(ULID);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });

        await searchTable(page, name, '/api/petty-cash-funds');
        await rowActions(page, name);
        const summaryResponse = page.waitForResponse((r) =>
            r.url().includes(`/api/petty-cash-funds/${body.data.ulid}/replenishment-summary`),
        );
        await page.getByRole('menuitem', { name: 'Ringkasan Pengisian Ulang', exact: true }).click();
        await expectResponseOk(await summaryResponse);

        const summary = page.getByRole('dialog', { name: 'Ringkasan Pengisian Ulang' });
        await expect(summary).toBeVisible();
        await expect(summary.getByText('Batas imprest')).toBeVisible();
        await expect(summary.getByText(/Perlu pengisian ulang/)).toBeVisible();
    });
});
