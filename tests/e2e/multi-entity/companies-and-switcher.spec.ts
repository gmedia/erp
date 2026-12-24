import {
    APIRequestContext,
    expect,
    Locator,
    Page,
    test,
} from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { DEFAULT_E2E_EMAIL, DEFAULT_E2E_PASSWORD, login } from '../helpers';

/**
 * T4D-PR6 (#1095): master perusahaan (/companies) dan pemilih entitas di header.
 * Setiap test mandiri: membuat data sendiri; sisa perusahaan NLM* dibersihkan di `afterEach`
 * (lewat request context + token, tetap jalan walau test timeout) sehingga instalasi kembali
 * ke satu perusahaan untuk spec lain.
 */

const SHOTS_DIR = process.env.COMPANY_SHOTS_DIR ?? '/tmp/shots-1095';
const SUBSIDIARY_NAME = 'PT Nusantara Logistik Mandiri';

interface CompanyRow {
    id: number;
    ulid: string;
    code: string;
    name: string;
    is_default: boolean;
}

function uniqueCode(): string {
    return `NLM${Date.now() % 1_000_000}${Math.floor(Math.random() * 90) + 10}`;
}

async function setupPage(
    page: Page,
    appearance: 'light' | 'dark' = 'light',
): Promise<void> {
    await page.addInitScript((mode) => {
        localStorage.setItem('app_locale', 'id');
        localStorage.setItem('appearance', mode);
    }, appearance);
    await login(page);
}

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('the server responded with a status of 422')) return;
        if (text.includes('AxiosError')) return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

async function apiCall<T>(
    page: Page,
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<{ status: number; json: T }> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) throw new Error('api_token tidak ada di localStorage');
    return page.evaluate(
        async ({ method, url, body, token }) => {
            const response = await fetch(url, {
                method,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    Authorization: `Bearer ${token}`,
                },
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            const json = await response.json().catch(() => ({}));
            return { status: response.status, json };
        },
        { method, url, body, token },
    ) as Promise<{ status: number; json: T }>;
}

async function listCompanies(page: Page): Promise<CompanyRow[]> {
    const { json } = await apiCall<{ data: CompanyRow[] }>(
        page,
        'GET',
        '/api/companies?per_page=100',
    );
    return json.data;
}

async function defaultCompany(page: Page): Promise<CompanyRow> {
    const rows = await listCompanies(page);
    const found = rows.find((row) => row.is_default) ?? rows[0];
    if (!found) throw new Error('perusahaan default tidak ditemukan');
    return found;
}

/** Hapus semua perusahaan non-default bernama NLM* (sisa uji) agar kondisi awal satu perusahaan. */
async function removeSubsidiaries(page: Page): Promise<void> {
    const rows = await listCompanies(page);
    for (const row of rows.filter(
        (item) => !item.is_default && item.code.startsWith('NLM'),
    )) {
        await apiCall(page, 'DELETE', `/api/companies/${row.ulid}`);
    }
}

/** Bersihkan perusahaan NLM* lewat request context (tidak bergantung pada halaman/test yang timeout). */
async function removeSubsidiariesViaRequest(
    request: APIRequestContext,
): Promise<void> {
    const loginResponse = await request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email: DEFAULT_E2E_EMAIL, password: DEFAULT_E2E_PASSWORD },
    });
    if (!loginResponse.ok()) return;
    const { token } = (await loginResponse.json()) as { token?: string };
    if (!token) return;
    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
    };
    const listed = await request.get('/api/companies?per_page=100', {
        headers,
    });
    if (!listed.ok()) return;
    const rows = ((await listed.json()) as { data: CompanyRow[] }).data;
    for (const row of rows.filter(
        (item) => !item.is_default && item.code.startsWith('NLM'),
    )) {
        await request.delete(`/api/companies/${row.ulid}`, { headers });
    }
    await request.post('/api/logout', { headers });
}

async function idrCurrencyId(page: Page): Promise<number> {
    const { json } = await apiCall<{ data: Array<{ id: number }> }>(
        page,
        'GET',
        '/api/currencies?search=IDR',
    );
    const row = json.data[0];
    if (!row) throw new Error('mata uang IDR tidak ditemukan');
    return row.id;
}

async function createSubsidiaryViaApi(
    page: Page,
    code: string,
): Promise<CompanyRow> {
    const parent = await defaultCompany(page);
    const { status, json } = await apiCall<{ data: CompanyRow }>(
        page,
        'POST',
        '/api/companies',
        {
            code,
            name: SUBSIDIARY_NAME,
            legal_name: SUBSIDIARY_NAME,
            parent_company_id: parent.id,
            base_currency_id: await idrCurrencyId(page),
            ownership_percentage: '75.50',
            consolidation_method: 'full',
            acquisition_date: '2025-03-15',
            acquisition_exchange_rate: '15500',
        },
    );
    expect(status).toBe(201);
    return json.data;
}

async function pickAsyncOption(
    page: Page,
    dialog: Locator,
    label: string,
    search: string,
    optionText: RegExp,
): Promise<void> {
    await dialog.getByRole('combobox', { name: label }).click();
    const searchInput = page
        .locator('input[placeholder="Search..."]:visible')
        .last();
    await searchInput.fill(search);
    const option = page
        .locator('ul[aria-busy] button:visible')
        .filter({ hasText: optionText })
        .first();
    await expect(option).toBeVisible();
    await option.click();
}

async function openRowMenu(row: Locator, item: string): Promise<void> {
    await row.getByRole('button').last().click();
    await row.page().getByRole('menuitem', { name: item }).click();
}

test.describe('Perusahaan & pemilih entitas', () => {
    test.afterEach(async ({ request }) => {
        await removeSubsidiariesViaRequest(request);
    });

    test('pemilih entitas tersembunyi pada satu perusahaan, muncul pada multi-perusahaan, dan header X-Company-Id terkirim', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        const code = uniqueCode();
        await setupPage(page);

        await removeSubsidiaries(page);
        const parent = await defaultCompany(page);

        // 1. Satu perusahaan: pemilih tidak dirender sama sekali.
        await page.goto('/dashboard');
        await expect(page.locator('header').first()).toBeVisible();
        await expect(page.getByTestId('entity-switcher')).toHaveCount(0);

        // 2. Buat anak perusahaan lewat UI.
        await page.goto('/companies');
        await expect(
            page.getByRole('heading', { name: 'Perusahaan', level: 1 }),
        ).toBeVisible();
        await expect(page.getByTestId('company-summary')).toBeVisible();
        await expect(page.getByTestId('entity-switcher')).toHaveCount(0);

        await page
            .getByRole('button', { name: /Tambah/i })
            .first()
            .click();
        const dialog = page.getByRole('dialog', {
            name: 'Tambah Perusahaan',
        });
        await expect(dialog).toBeVisible();

        await dialog.locator('input[name="code"]').fill(code);
        await dialog.locator('input[name="name"]').fill(SUBSIDIARY_NAME);
        await dialog.locator('input[name="legal_name"]').fill(SUBSIDIARY_NAME);
        await pickAsyncOption(
            page,
            dialog,
            'Perusahaan induk',
            parent.code,
            new RegExp(parent.code),
        );
        await dialog
            .locator('input[name="ownership_percentage"]')
            .fill('75.50');
        await dialog
            .getByRole('combobox', { name: 'Metode konsolidasi' })
            .click();
        await page.getByRole('option', { name: 'Ekuitas' }).click();
        await pickAsyncOption(page, dialog, 'Mata uang dasar', 'IDR', /IDR/);
        await dialog
            .getByRole('textbox', { name: 'Tanggal akuisisi' })
            .fill('15/03/2025');
        await dialog
            .locator('input[name="acquisition_exchange_rate"]')
            .fill('15500');
        for (const name of ['Pilih berkas', 'Unggah tanda tangan']) {
            await expect(
                dialog.getByRole('button', { name, exact: true }),
            ).toBeVisible();
        }

        const created = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/companies') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const createdResponse = await created;
        expect(createdResponse.status()).toBe(201);
        const company = (await createdResponse.json()).data as CompanyRow;
        await expect(dialog).toBeHidden();

        const row = page.locator('tbody tr').filter({ hasText: code });
        await expect(row).toBeVisible();
        await expect(row).toContainText('75,50%');
        await expect(row).toContainText('Ekuitas');
        await expect(row).toContainText('IDR');
        await expect(row).toContainText(parent.code);

        // 3. Multi-perusahaan: pemilih muncul; memilih entitas mengirim X-Company-Id.
        const switcher = page.getByTestId('entity-switcher');
        await expect(switcher).toBeVisible();
        await switcher.click();
        await page.getByRole('option', { name: new RegExp(code) }).click();
        await expect(switcher).toContainText(code);
        expect(
            await page.evaluate(() =>
                localStorage.getItem('active_company_id'),
            ),
        ).toBe(String(company.id));

        // Master perusahaan bersifat lintas-entitas (tanpa header); rute lain membawa X-Company-Id,
        // termasuk setelah muat ulang (pilihan bertahan).
        const scopedRequest = (): ReturnType<Page['waitForRequest']> =>
            page.waitForRequest(
                (request) =>
                    request.url().includes('/api/') &&
                    !request.url().includes('/api/companies') &&
                    request.headers()['x-company-id'] === String(company.id),
            );
        const dashboardRequest = scopedRequest();
        await page.goto('/dashboard');
        await dashboardRequest;
        const reloadRequest = scopedRequest();
        await page.reload();
        await reloadRequest;
        await expect(page.getByTestId('entity-switcher')).toContainText(code);
        await page.goto('/companies');
        await expect(row).toBeVisible();

        // 4a. Siklus hierarki: induk perusahaan utama = anaknya → banner inline, bukan toast mentah.
        const parentRow = page
            .locator('tbody tr')
            .filter({ hasText: parent.code })
            .first();
        await openRowMenu(parentRow, 'Edit');
        const editParent = page.getByRole('dialog', {
            name: 'Ubah Perusahaan',
        });
        await pickAsyncOption(
            page,
            editParent,
            'Perusahaan induk',
            code,
            new RegExp(code),
        );
        await editParent
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expect(editParent.getByRole('alert')).toContainText(
            /melingkar|diri sendiri/i,
        );
        await editParent.getByRole('button', { name: 'Batal' }).click();
        await expect(editParent).toBeHidden();

        // Perusahaan utama tidak dapat dihapus dari UI.
        await parentRow.getByRole('button').last().click();
        await expect(
            page.getByRole('menuitem', { name: 'Delete' }),
        ).toHaveCount(0);
        await page.keyboard.press('Escape');

        // 4b. Ubah anak perusahaan.
        await openRowMenu(row, 'Edit');
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Perusahaan',
        });
        await editDialog
            .locator('input[name="ownership_percentage"]')
            .fill('60');
        const updated = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/companies/${company.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        expect((await updated).status()).toBe(200);
        await expect(row).toContainText('60,00%');

        // 4c. Hapus anak perusahaan → kembali satu perusahaan, pemilih hilang, pilihan dibersihkan.
        await openRowMenu(row, 'Delete');
        const deleted = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/companies/${company.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Hapus' })
            .click();
        expect([200, 204]).toContain((await deleted).status());
        await expect(row).toHaveCount(0);
        await expect(page.getByTestId('entity-switcher')).toHaveCount(0);
        expect(
            await page.evaluate(() =>
                localStorage.getItem('active_company_id'),
            ),
        ).toBeNull();

        expect(errors).toEqual([]);
    });

    test('tata letak kartu ponsel 390px tanpa overflow horizontal dan teks Indonesia', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await page.setViewportSize({ width: 390, height: 844 });
        await setupPage(page);

        await removeSubsidiaries(page);
        const subsidiary = await createSubsidiaryViaApi(page, uniqueCode());

        await page.goto('/companies');
        const cards = page.getByTestId('mobile-card');
        await expect(cards.first()).toBeVisible();
        await expect(cards.filter({ hasText: subsidiary.code })).toHaveCount(1);
        await expect(
            page.getByText('Total Perusahaan', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Konsolidasi Penuh', { exact: true }),
        ).toBeVisible();

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);

        const subsidiaryCard = cards
            .filter({ hasText: subsidiary.code })
            .first();
        const detailDialog = page.getByRole('dialog', {
            name: 'Detail Perusahaan',
        });

        // Ketuk kartu membuka dialog detail.
        await subsidiaryCard.click();
        await expect(detailDialog).toBeVisible();
        await expect(detailDialog).toContainText(subsidiary.code);
        await expect(detailDialog).toContainText(subsidiary.name);
        await page.keyboard.press('Escape');
        await expect(detailDialog).toHaveCount(0);

        // Menu aksi kartu memuat "Lihat" yang membuka dialog detail yang sama.
        await subsidiaryCard
            .getByTestId('mobile-card-actions')
            .getByRole('button')
            .click();
        const viewItem = page.getByRole('menuitem', { name: /^(Lihat|View)$/ });
        await expect(viewItem).toBeVisible();
        await viewItem.click();
        await expect(detailDialog).toBeVisible();
        await expect(detailDialog).toContainText(subsidiary.code);
        await page.keyboard.press('Escape');
        await expect(detailDialog).toHaveCount(0);

        expect(errors).toEqual([]);
    });

    test('menonaktifkan perusahaan yang sedang aktif di pemilih tidak memicu 403 dan melepas pilihan', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        const forbidden: string[] = [];
        page.on('response', (response) => {
            if (response.status() === 403) forbidden.push(response.url());
        });
        await setupPage(page);

        await removeSubsidiaries(page);
        const subsidiary = await createSubsidiaryViaApi(page, uniqueCode());
        await page.evaluate(
            (id) => localStorage.setItem('active_company_id', id),
            String(subsidiary.id),
        );

        await page.goto('/companies');
        await expect(page.getByTestId('entity-switcher')).toContainText(
            subsidiary.code,
        );
        const row = page
            .locator('tbody tr')
            .filter({ hasText: subsidiary.code });
        await expect(row).toBeVisible();

        await openRowMenu(row, 'Edit');
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Perusahaan',
        });
        await editDialog
            .getByRole('switch', { name: 'Aktif', exact: true })
            .click();
        const updated = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/companies/${subsidiary.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        expect((await updated).status()).toBe(200);
        await expect(editDialog).toBeHidden();

        // Pilihan dilepas, pemilih hilang (tinggal satu perusahaan aktif), tanpa banner galat.
        await expect(page.getByTestId('entity-switcher')).toHaveCount(0);
        await expect
            .poll(() =>
                page.evaluate(() => localStorage.getItem('active_company_id')),
            )
            .toBeNull();
        await expect(page.getByTestId('company-summary')).toBeVisible();
        await expect(page.getByTestId('company-summary-error')).toHaveCount(0);
        await expect(row).toContainText('Nonaktif');
        expect(forbidden).toEqual([]);
        expect(errors).toEqual([]);
    });

    test('active_company_id basi tidak memaksa logout dan dibersihkan otomatis', async ({
        page,
    }) => {
        await setupPage(page);
        await page.evaluate(() =>
            localStorage.setItem('active_company_id', '987654'),
        );

        await page.goto('/dashboard');
        await expect(page.locator('header').first()).toBeVisible();
        await expect(page).not.toHaveURL(/\/login/);
        await expect
            .poll(() =>
                page.evaluate(() => localStorage.getItem('active_company_id')),
            )
            .toBeNull();
        expect(
            await page.evaluate(() => localStorage.getItem('api_token')),
        ).not.toBeNull();
    });

    // Bukti visual manual (PNG review host); hanya berjalan bila COMPANY_SHOTS=1, bukan di CI.
    test('mengambil tangkapan layar bukti visual', async ({ page }) => {
        test.skip(
            process.env.COMPANY_SHOTS !== '1',
            'hanya untuk bukti visual lokal',
        );
        mkdirSync(SHOTS_DIR, { recursive: true });

        for (const mode of ['light', 'dark'] as const) {
            const errors = collectErrors(page);
            await page.setViewportSize({ width: 1440, height: 900 });
            await setupPage(page, mode);

            await removeSubsidiaries(page);
            const subsidiary = await createSubsidiaryViaApi(page, uniqueCode());
            await page.evaluate(
                (id) => localStorage.setItem('active_company_id', id),
                String(subsidiary.id),
            );

            await page.goto('/companies');
            await expect(
                page.locator('tbody tr').filter({ hasText: subsidiary.code }),
            ).toBeVisible();
            await expect(page.getByTestId('entity-switcher')).toBeVisible();
            await page.waitForLoadState('networkidle');
            await page.screenshot({
                path: `${SHOTS_DIR}/companies-index-desktop-${mode}.png`,
            });

            if (mode === 'light') {
                await page
                    .getByRole('button', { name: /Tambah/i })
                    .first()
                    .click();
                const formDialog = page.getByRole('dialog', {
                    name: 'Tambah Perusahaan',
                });
                await expect(formDialog).toBeVisible();
                // Tunggu animasi buka dialog selesai agar PNG tidak transparan.
                await expect(formDialog).toHaveCSS('opacity', '1');
                await page.waitForTimeout(400);
                await page.screenshot({
                    path: `${SHOTS_DIR}/companies-form-dialog-light.png`,
                });
                await page.keyboard.press('Escape');

                await page.setViewportSize({ width: 390, height: 844 });
                await page.goto('/companies');
                await expect(
                    page.getByTestId('mobile-card').first(),
                ).toBeVisible();
                await page.waitForLoadState('networkidle');
                await page.screenshot({
                    path: `${SHOTS_DIR}/companies-index-mobile-light.png`,
                });
            }

            expect(errors).toEqual([]);
        }
    });
});
