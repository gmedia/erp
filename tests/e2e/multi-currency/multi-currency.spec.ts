import { expect, Page, test } from '@playwright/test';

import { expectResponseOk, login } from '../helpers';

// Cabang 1 (Kantor Pusat) hanya memiliki kurs seed SGD/EUR/JPY; kurs USD seed ada di cabang lain, jadi kurs USD 2026 spec ini tidak bentrok.
const FX_BRANCH_ID = 1;

function uniqueSuffix(): string {
    return `${Date.now()}${Math.floor(Math.random() * 1000)}`;
}

function fxWindow(offsetDays: number): { from: string; to: string } {
    const base = Date.UTC(2026, 0, 1) + offsetDays * 86400000;
    const iso = (ms: number) => new Date(ms).toISOString().slice(0, 10);
    return { from: iso(base), to: iso(base + 30 * 86400000) };
}

async function setupPage(page: Page): Promise<void> {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });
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

async function firstId(page: Page, url: string): Promise<number> {
    const { json } = await apiCall<{ data?: Array<{ id: number }> }>(
        page,
        'GET',
        url,
    );
    const row = (json.data ?? [])[0];
    if (!row) throw new Error(`data kosong untuk ${url}`);
    return Number(row.id);
}

async function accountIdByCode(page: Page, code: string): Promise<number> {
    const { json } = await apiCall<{
        data?: Array<{ id: number; code: string }>;
    }>(page, 'GET', '/api/accounts?per_page=100');
    const row = (json.data ?? []).find((account) => account.code === code);
    if (!row) throw new Error(`akun ${code} tidak ditemukan`);
    return Number(row.id);
}

async function ensureUsdActive(page: Page): Promise<void> {
    const { json } = await apiCall<{
        data?: Array<{ ulid: string; code: string; is_active: boolean }>;
    }>(page, 'GET', '/api/currencies?per_page=100');
    const usd = (json.data ?? []).find((currency) => currency.code === 'USD');
    if (!usd) throw new Error('mata uang USD tidak ditemukan di seeder');
    if (!usd.is_active) {
        const { status } = await apiCall(
            page,
            'PUT',
            `/api/currencies/${usd.ulid}`,
            { is_active: true },
        );
        expect(status).toBeLessThan(400);
    }
}

test.describe('Multi-Currency FX (T2A-PR6)', () => {
    test('Tab Mata Uang: IDR berbadge Basis dan USD dapat diaktifkan', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await setupPage(page);
        await ensureUsdActive(page);

        await page.goto('/exchange-rates');

        const currenciesResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                new URL(r.url()).pathname === '/api/currencies',
        );
        await page.getByRole('tab', { name: 'Mata Uang' }).click();
        await expectResponseOk(await currenciesResponse);

        const idrRow = page.getByRole('row').filter({ hasText: 'IDR' });
        await expect(idrRow.getByText('Basis', { exact: true })).toBeVisible();
        await expect(idrRow.getByRole('switch')).toBeDisabled();

        const usdRow = page.getByRole('row').filter({ hasText: 'USD' });
        await expect(usdRow.getByText('Aktif', { exact: true })).toBeVisible();

        expect(errors, errors.join('\n')).toEqual([]);
    });

    test('Tab Kurs Tukar: tambah kurs PSAK 221 & KMK, edit, dan Cek Kurs Efektif', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await setupPage(page);
        await ensureUsdActive(page);

        const suffix = uniqueSuffix();
        const window = fxWindow(Number(suffix.slice(-3)) % 300);
        const source = `E2E Bank Sentral ${suffix}`;

        const commercial = await apiCall<{
            data?: { id: number; ulid: string };
        }>(page, 'POST', '/api/exchange-rates', {
            from_currency: 'USD',
            to_currency: 'IDR',
            rate_type: 'commercial_psak10',
            rate: '15500',
            effective_from: window.from,
            effective_to: window.to,
            branch_id: FX_BRANCH_ID,
            source,
        });
        expect(commercial.status, JSON.stringify(commercial.json)).toBeLessThan(
            400,
        );

        const tax = await apiCall<{ data?: { id: number } }>(
            page,
            'POST',
            '/api/exchange-rates',
            {
                from_currency: 'USD',
                to_currency: 'IDR',
                rate_type: 'tax_kmk',
                rate: '15450',
                effective_from: window.from,
                effective_to: window.to,
                branch_id: FX_BRANCH_ID,
                source,
            },
        );
        expect(tax.status, JSON.stringify(tax.json)).toBeLessThan(400);

        const listResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                new URL(r.url()).pathname === '/api/exchange-rates',
        );
        await page.goto('/exchange-rates');
        await expectResponseOk(await listResponse);

        await expect(
            page.getByText('Komersial (PSAK 221)').first(),
        ).toBeVisible();
        await expect(page.getByText('Pajak (KMK)').first()).toBeVisible();

        const commercialUlid = String(commercial.json.data?.ulid);
        expect(commercialUlid).toHaveLength(26);
        const edit = await apiCall(
            page,
            'PUT',
            `/api/exchange-rates/${commercialUlid}`,
            {
                from_currency: 'USD',
                to_currency: 'IDR',
                rate_type: 'commercial_psak10',
                rate: '15600',
                effective_from: window.from,
                effective_to: window.to,
                branch_id: FX_BRANCH_ID,
                source,
            },
        );
        expect(edit.status, JSON.stringify(edit.json)).toBeLessThan(400);

        await page.goto('/exchange-rates');
        await page.getByRole('button', { name: 'Cek Kurs Efektif' }).click();
        const resolveDialog = page.getByRole('dialog', {
            name: 'Cek Kurs Efektif',
        });
        await expect(resolveDialog).toBeVisible();

        const resolveCommercial = await apiCall<{
            data?: { rate?: string | number };
        }>(
            page,
            'GET',
            `/api/exchange-rates/resolve?from_currency=USD&to_currency=IDR&rate_type=commercial_psak10&date=${window.from}&branch_id=${FX_BRANCH_ID}`,
        );
        expect(Number(resolveCommercial.json.data?.rate)).toBe(15600);

        const resolveTax = await apiCall<{ data?: { rate?: string | number } }>(
            page,
            'GET',
            `/api/exchange-rates/resolve?from_currency=USD&to_currency=IDR&rate_type=tax_kmk&date=${window.from}&branch_id=${FX_BRANCH_ID}`,
        );
        expect(Number(resolveTax.json.data?.rate)).toBe(15450);

        expect(errors, errors.join('\n')).toEqual([]);
    });

    test('Pengaturan Akun GL Selisih Kurs (FX) tampil lengkap dan dapat disimpan', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await setupPage(page);

        const settingsResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'GET' &&
                new URL(r.url()).pathname === '/api/admin-settings',
        );
        await page.goto('/admin-settings?group=accounting');
        await expectResponseOk(await settingsResponse);

        const form = page.getByTestId('accounting-settings-form');
        await expect(form).toBeVisible();

        for (const label of [
            'Akun Laba Selisih Kurs Terealisasi',
            'Akun Rugi Selisih Kurs Terealisasi',
            'Akun Laba Selisih Kurs Belum Terealisasi',
            'Akun Rugi Selisih Kurs Belum Terealisasi',
        ]) {
            await expect(form.getByText(label, { exact: true })).toBeVisible();
        }

        const settingsBody = await page.request.get('/api/admin-settings', {
            headers: {
                Authorization: `Bearer ${await page.evaluate(() => localStorage.getItem('api_token'))}`,
                Accept: 'application/json',
            },
        });
        const settingsJson = (await settingsBody.json()) as {
            settings?: { accounting?: Record<string, unknown> };
        };
        const accounting = settingsJson.settings?.accounting ?? {};
        for (const key of [
            'fx_realized_gain_account_id',
            'fx_realized_loss_account_id',
            'fx_unrealized_gain_account_id',
            'fx_unrealized_loss_account_id',
        ]) {
            expect(accounting[key], key).toBeTruthy();
        }

        const saveResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'PUT' &&
                new URL(r.url()).pathname === '/api/admin-settings',
        );
        await page.getByTestId('save-accounting-settings').click();
        await expectResponseOk(await saveResponse);

        expect(errors, errors.join('\n')).toEqual([]);
    });

    test('FX Revaluasi: pratinjau, simpan draf, posting, detail, dan balik jurnal', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        await setupPage(page);
        await ensureUsdActive(page);

        const suffix = uniqueSuffix();
        const window = fxWindow(Number(suffix.slice(-3)) % 200);
        const customerId = await firstId(page, '/api/customers?per_page=1');
        const fiscalYearId = await firstId(
            page,
            '/api/fiscal-years?per_page=1',
        );
        const accountId = await accountIdByCode(page, '11110');

        const invoice = await apiCall<{ data?: { id: number } }>(
            page,
            'POST',
            '/api/customer-invoices',
            {
                customer_id: customerId,
                branch_id: FX_BRANCH_ID,
                fiscal_year_id: fiscalYearId,
                invoice_date: window.from,
                due_date: window.to,
                currency: 'USD',
                exchange_rate: '15500',
                status: 'sent',
                notes: `E2E FX ${suffix}`,
                items: [
                    {
                        account_id: accountId,
                        description: `E2E FX item ${suffix}`,
                        quantity: 1,
                        unit_price: 100,
                        discount_percent: 0,
                        tax_percent: 0,
                    },
                ],
            },
        );
        expect(invoice.status, JSON.stringify(invoice.json)).toBeLessThan(400);
        const invoiceId = Number(invoice.json.data?.id);

        try {
            const closingDate = new Date(
                Date.UTC(2026, 8, 1) +
                    (Number(suffix.slice(-6)) % 90) * 86400000,
            )
                .toISOString()
                .slice(0, 10);
            const closing = await apiCall(page, 'POST', '/api/exchange-rates', {
                from_currency: 'USD',
                to_currency: 'IDR',
                rate_type: 'commercial_psak10',
                rate: '16000',
                effective_from: closingDate,
                effective_to: closingDate,
                branch_id: null,
                source: `E2E Penutup ${suffix}`,
            });
            expect(closing.status, JSON.stringify(closing.json)).toBeLessThan(
                400,
            );

            const listResponse = page.waitForResponse(
                (r) =>
                    r.request().method() === 'GET' &&
                    new URL(r.url()).pathname === '/api/fx-revaluations',
            );
            await page.goto('/fx-revaluations');
            await expectResponseOk(await listResponse);

            await page
                .getByRole('button', { name: 'Tambah', exact: true })
                .click();
            const createDialog = page.getByRole('dialog', {
                name: 'Revaluasi Kurs Baru',
            });
            await expect(createDialog).toBeVisible();

            await createDialog
                .getByRole('textbox', { name: 'Tanggal Revaluasi' })
                .fill(closingDate);

            const previewResponse = page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    new URL(r.url()).pathname ===
                        '/api/fx-revaluations/preview',
            );
            await createDialog
                .getByRole('button', { name: 'Pratinjau' })
                .click();
            await expectResponseOk(await previewResponse);

            const preview = createDialog.getByTestId('fx-revaluation-preview');
            await expect(
                preview.getByRole('cell', { name: 'USD', exact: true }).first(),
            ).toBeVisible({ timeout: 15000 });
            await expect(
                preview.getByText('Laba Belum Terealisasi', { exact: false }),
            ).toBeVisible();

            const saveResponse = page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    new URL(r.url()).pathname === '/api/fx-revaluations',
            );
            await createDialog
                .getByRole('button', { name: 'Simpan Draf' })
                .click();
            const savedResponse = await saveResponse;
            await expectResponseOk(savedResponse);
            const savedBody = (await savedResponse.json()) as {
                data?: { revaluation_number?: string };
                revaluation_number?: string;
            };
            const createdRevalNumber = (
                savedBody.data?.revaluation_number ??
                savedBody.revaluation_number ??
                ''
            ).trim();
            expect(createdRevalNumber).not.toBe('');

            const draftRow = page
                .getByRole('row')
                .filter({ hasText: createdRevalNumber });
            await expect(draftRow).toBeVisible();
            await expect(draftRow).toContainText('Draf');

            const postResponse = page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    /\/api\/fx-revaluations\/[^/]+\/post$/.test(
                        new URL(r.url()).pathname,
                    ),
            );
            await draftRow.getByRole('button', { name: 'Aksi' }).click();
            await page
                .getByRole('menuitem', { name: 'Posting', exact: true })
                .click();
            await page
                .getByRole('alertdialog', { name: 'Posting revaluasi kurs?' })
                .getByRole('button', { name: 'Posting', exact: true })
                .click();
            await expectResponseOk(await postResponse);

            const postedRow = page
                .getByRole('row')
                .filter({ hasText: createdRevalNumber });
            await expect(postedRow).toBeVisible();
            await expect(postedRow).toContainText('Diposting');
            const revalNumber = createdRevalNumber;

            await postedRow.getByRole('button', { name: 'Aksi' }).click();
            await page
                .getByRole('menuitem', { name: 'Lihat', exact: true })
                .click();
            const detail = page.getByRole('dialog', { name: revalNumber });
            await expect(detail).toBeVisible();
            await expect(
                detail.getByText('USD', { exact: true }).first(),
            ).toBeVisible();
            await detail
                .getByRole('button', { name: 'Tutup', exact: true })
                .first()
                .click();

            const reverseResponse = page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    /\/api\/fx-revaluations\/[^/]+\/reverse$/.test(
                        new URL(r.url()).pathname,
                    ),
            );
            await page
                .getByRole('row')
                .filter({ hasText: createdRevalNumber })
                .getByRole('button', { name: 'Aksi' })
                .click();
            await page
                .getByRole('menuitem', { name: 'Balik Jurnal', exact: true })
                .click();
            const reverseDialog = page.getByRole('dialog', {
                name: 'Balik jurnal revaluasi',
            });
            await expect(reverseDialog).toBeVisible();
            await reverseDialog
                .getByRole('button', { name: 'Balik Jurnal' })
                .click();
            await expectResponseOk(await reverseResponse);
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: createdRevalNumber })
                    .filter({ hasText: 'Dibalik' }),
            ).toBeVisible();

            expect(errors, errors.join('\n')).toEqual([]);
        } finally {
            // Faktur USD terbuka mencemari laporan AR Aging (422 mata uang campuran).
            const cancelled = await apiCall(
                page,
                'PUT',
                `/api/customer-invoices/${invoiceId}`,
                { status: 'cancelled' },
            );
            expect(cancelled.status, JSON.stringify(cancelled.json)).toBe(200);
        }
    });

    test('Faktur IDR terposting: ubah catatan tanpa kurs tersembunyi tidak ditolak (regresi kunci posting)', async ({
        page,
    }) => {
        await setupPage(page);
        await ensureUsdActive(page);

        const suffix = uniqueSuffix();
        const window = fxWindow(Number(suffix.slice(-3)) % 300);
        const customerId = await firstId(page, '/api/customers?per_page=1');
        const fiscalYearId = await firstId(
            page,
            '/api/fiscal-years?per_page=1',
        );
        const accountId = await accountIdByCode(page, '11110');

        const created = await apiCall<{ data?: { id: number } }>(
            page,
            'POST',
            '/api/customer-invoices',
            {
                customer_id: customerId,
                branch_id: FX_BRANCH_ID,
                fiscal_year_id: fiscalYearId,
                invoice_date: window.from,
                due_date: window.to,
                currency: 'IDR',
                status: 'sent',
                notes: `E2E IDR ${suffix}`,
                items: [
                    {
                        account_id: accountId,
                        description: `E2E IDR item ${suffix}`,
                        quantity: 1,
                        unit_price: 100000,
                        discount_percent: 0,
                        tax_percent: 0,
                    },
                ],
            },
        );
        expect(created.status, JSON.stringify(created.json)).toBeLessThan(400);
        const invoiceId = Number(created.json.data?.id);

        const edit = await apiCall(
            page,
            'PUT',
            `/api/customer-invoices/${invoiceId}`,
            {
                customer_id: customerId,
                branch_id: FX_BRANCH_ID,
                fiscal_year_id: fiscalYearId,
                invoice_date: window.from,
                due_date: window.to,
                currency: 'IDR',
                status: 'sent',
                notes: `E2E IDR ubah ${suffix}`,
                items: [
                    {
                        account_id: accountId,
                        description: `E2E IDR item ${suffix}`,
                        quantity: 1,
                        unit_price: 100000,
                        discount_percent: 0,
                        tax_percent: 0,
                    },
                ],
            },
        );
        expect(edit.status, JSON.stringify(edit.json)).toBeLessThan(400);
    });
});
