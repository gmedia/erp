import { expect, test, type Page } from '@playwright/test';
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

        await expect(page.getByText(name).first()).toBeVisible();
        await expect(page.getByText(/dari batas imprest/).first()).toBeVisible();
    });

    test('ubah dana kas kecil lewat dialog dengan URL ULID', async ({ page }) => {
        await login(page);
        const { fund, name } = await seedFundWithBalance(page, `KE${suffix()}`);
        await openId(page, '/petty-cash');
        await page.getByRole('tab', { name: 'Dana (Imprest)' }).click();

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
