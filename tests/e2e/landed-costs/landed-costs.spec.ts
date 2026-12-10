import { expect, test, type Locator, type Page } from '@playwright/test';

import { expectResponseOk, login } from '../helpers';

/**
 * Landed Cost lifecycle E2E (T2B-PR8, #1030).
 *
 * Setiap test menyiapkan datanya sendiri lewat endpoint master (GR confirmed,
 * gudang -> cabang, akun kredit) dan API landed-cost, tanpa bergantung pada
 * test lain atau urutan eksekusi. Dialog selalu di-scope dengan nama karena
 * Radix PopoverContent juga berperan sebagai dialog.
 */

type SeedContext = {
    branchId: number;
    goodsReceiptId: number;
    grNumber: string;
    creditAccountId: number;
};

type DraftRef = { ulid: string; landed_cost_number: string };

const DIALOG_ADD = 'Tambah Biaya Tambahan';
const DIALOG_EDIT = 'Ubah Biaya Tambahan';
const DIALOG_DETAIL = 'Detail Biaya Tambahan';
const ROW_ACTIONS = 'Aksi';

async function fetchSeedContext(page: Page): Promise<SeedContext> {
    return page.evaluate(async () => {
        const token = localStorage.getItem('api_token') || '';
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            Authorization: `Bearer ${token}`,
        };
        const getJson = async (url: string) =>
            (await fetch(url, { headers })).json();

        const grPayload = await getJson(
            '/api/goods-receipts?status=confirmed&per_page=1',
        );
        const gr = (grPayload.data || grPayload)[0];
        if (!gr) throw new Error('Tidak ada Goods Receipt berstatus confirmed');

        const warehousePayload = await getJson(
            `/api/warehouses?id=${gr.warehouse.id}&per_page=1`,
        );
        const warehouse =
            (warehousePayload.data || warehousePayload)?.[0] ?? null;

        // Akun kredit harus postable (aktif, COA aktif, tanpa anak); akun 11110
        // sudah terverifikasi memenuhi syarat itu di data seed.
        const accountPayload = await getJson(
            '/api/accounts?per_page=100&search=11110',
        );
        const account = (accountPayload.data || accountPayload).find(
            (row: { code: string }) => row.code === '11110',
        );
        if (!account) throw new Error('Akun kredit 11110 tidak ditemukan');

        return {
            branchId: Number(warehouse.branch_id),
            goodsReceiptId: Number(gr.id),
            grNumber: String(gr.gr_number),
            creditAccountId: Number(account.id),
        };
    });
}

/** Buat draf Landed Cost lewat API sebagai data awal test. */
async function createDraftViaApi(
    page: Page,
    seed: SeedContext,
): Promise<DraftRef> {
    return page.evaluate(async (ctx) => {
        const token = localStorage.getItem('api_token') || '';
        const response = await fetch('/api/landed-costs', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${token}`,
            },
            body: JSON.stringify({
                branch_id: ctx.branchId,
                goods_receipt_id: ctx.goodsReceiptId,
                cost_date: new Date().toISOString().slice(0, 10),
                allocation_method: 'value',
                currency: 'IDR',
                exchange_rate: '1',
                lines: [
                    {
                        cost_type: 'freight',
                        description: 'Ongkir pengiriman',
                        credit_account_id: ctx.creditAccountId,
                        amount: '150000.00',
                    },
                ],
            }),
        });
        if (!response.ok) {
            throw new Error(
                `Gagal membuat landed cost (${response.status}): ${await response.text()}`,
            );
        }
        const body = await response.json();
        return body.data || body;
    }, seed);
}

async function loginWithIndonesianLocale(page: Page) {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'id');
    });
    await login(page);
}

async function openLandedCostPage(page: Page, query = '') {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/landed-costs') &&
            response.request().method() === 'GET',
    );
    await page.goto(`/landed-costs${query}`);
    await expectResponseOk(await listResponse);
}

function rowByNumber(page: Page, number: string): Locator {
    return page.getByRole('row').filter({ hasText: number }).first();
}

async function selectAsyncOption(
    page: Page,
    combobox: Locator,
    searchQuery: string,
    optionName: string | RegExp,
    endpoint: string,
) {
    await combobox.click();
    const searchInput = page.getByPlaceholder('Search...').last();
    const searchResponse = page.waitForResponse(
        (response) =>
            response.url().includes(endpoint) &&
            response.url().includes('search='),
    );
    await searchInput.fill(searchQuery);
    await expectResponseOk(await searchResponse);
    await page
        .getByRole('listitem')
        .getByRole('button', { name: optionName })
        .first()
        .click();
}

async function fetchBranchName(page: Page, branchId: number): Promise<string> {
    return page.evaluate(async (id) => {
        const token = localStorage.getItem('api_token') || '';
        const response = await fetch(`/api/branches/${id}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${token}`,
            },
        });
        const body = await response.json();
        return String((body.data || body).name);
    }, branchId);
}

test.describe('Landed Cost lifecycle (T2B-PR8)', () => {
    test('buat draf baru lewat dialog lalu tampil dengan badge Draf', async ({
        page,
    }) => {
        const pageErrors: string[] = [];
        page.on('pageerror', (error) => pageErrors.push(String(error)));

        await loginWithIndonesianLocale(page);
        const seed = await fetchSeedContext(page);
        await openLandedCostPage(page);

        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', { name: DIALOG_ADD });
        await expect(dialog).toBeVisible();

        const branchName = await fetchBranchName(page, seed.branchId);
        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Cabang' }),
            branchName,
            branchName,
            '/api/branches',
        );

        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Penerimaan Barang' }),
            seed.grNumber,
            seed.grNumber,
            '/api/goods-receipts?status=confirmed',
        );

        await dialog.getByRole('combobox', { name: 'Metode Alokasi' }).click();
        await page.getByRole('option', { name: 'Berdasarkan nilai' }).click();

        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Mata Uang' }),
            'IDR',
            /IDR/,
            '/api/currencies',
        );

        await dialog
            .getByRole('combobox', { name: 'Jenis Biaya' })
            .first()
            .click();
        await page.getByRole('option', { name: 'Angkut' }).click();
        await dialog.getByLabel('Keterangan').first().fill('Ongkir pengiriman');
        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Akun Kredit' }).first(),
            '11110',
            /11110/,
            '/api/accounts',
        );
        await dialog.getByLabel('Nominal').first().fill('150000');

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/landed-costs') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expectResponseOk(await createResponse);

        await expect(dialog).toBeHidden();
        const row = rowByNumber(page, seed.grNumber);
        await expect(row).toBeVisible();
        await expect(row.getByText('Draf', { exact: true })).toBeVisible();

        expect(pageErrors).toEqual([]);
    });

    test('ubah draf: field immutable tidak dikirim dan update berhasil 200', async ({
        page,
    }) => {
        await loginWithIndonesianLocale(page);
        const seed = await fetchSeedContext(page);
        await openLandedCostPage(page);
        const draft = await createDraftViaApi(page, seed);

        await page.reload();
        const row = rowByNumber(page, draft.landed_cost_number);
        await expect(row).toBeVisible();

        await row.getByRole('button', { name: ROW_ACTIONS }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const dialog = page.getByRole('dialog', { name: DIALOG_EDIT });
        await expect(dialog).toBeVisible();

        // Cabang dan Penerimaan Barang harus disabled (immutable) saat edit.
        await expect(
            dialog.getByRole('combobox', { name: 'Cabang' }),
        ).toBeDisabled();
        await expect(
            dialog.getByRole('combobox', { name: 'Penerimaan Barang' }),
        ).toBeDisabled();

        await dialog.getByLabel('Catatan').fill('Revisi ongkir E2E');

        const updateRequest = page.waitForRequest(
            (request) =>
                request.url().includes(`/api/landed-costs/${draft.ulid}`) &&
                request.method() === 'PUT',
        );
        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes(`/api/landed-costs/${draft.ulid}`) &&
                response.request().method() === 'PUT',
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();

        const sent = (await updateRequest).postDataJSON() as Record<
            string,
            unknown
        >;
        expect(sent).not.toHaveProperty('branch_id');
        expect(sent).not.toHaveProperty('goods_receipt_id');
        expect(sent).not.toHaveProperty('landed_cost_number');
        expect(sent).not.toHaveProperty('status');

        expect((await updateResponse).status()).toBe(200);
        await expect(dialog).toBeHidden();
    });

    test('posting draf: status Diposting dan detail menampilkan alokasi Persediaan vs HPP', async ({
        page,
    }) => {
        await loginWithIndonesianLocale(page);
        const seed = await fetchSeedContext(page);
        await openLandedCostPage(page);
        const draft = await createDraftViaApi(page, seed);

        await page.reload();
        const row = rowByNumber(page, draft.landed_cost_number);

        await row.getByRole('button', { name: ROW_ACTIONS }).click();
        await page.getByRole('menuitem', { name: 'Posting' }).click();

        const postDialog = page.getByRole('alertdialog', {
            name: 'Posting biaya tambahan ini?',
        });
        const postResponse = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(`/api/landed-costs/${draft.ulid}/post`) &&
                response.request().method() === 'POST',
        );
        await postDialog.getByRole('button', { name: 'Ya, posting' }).click();
        const postResponseResult = await postResponse;
        expect(postResponseResult.ok()).toBeTruthy();
        const postResult = await postResponseResult.json();
        const allocations = (postResult.data?.allocations ?? []) as Array<{
            inventory_amount: string | number;
            cogs_amount: string | number;
        }>;
        expect(allocations.length).toBeGreaterThan(0);

        await expect(row.getByText('Diposting', { exact: true })).toBeVisible();

        await row.getByRole('button', { name: ROW_ACTIONS }).click();
        await page.getByRole('menuitem', { name: 'View' }).click();

        const detail = page.getByRole('dialog', { name: DIALOG_DETAIL });
        await expect(detail).toBeVisible();
        await expect(
            detail.getByText('Diposting', { exact: true }),
        ).toBeVisible();

        const allocationTable = detail.getByRole('table').filter({
            has: page.getByRole('columnheader', { name: 'Masuk Persediaan' }),
        });
        await expect(
            allocationTable.getByRole('columnheader', {
                name: 'Masuk Persediaan',
            }),
        ).toBeVisible();
        await expect(
            allocationTable.getByRole('columnheader', { name: 'Masuk HPP' }),
        ).toBeVisible();
        const formatId = (value: string | number) =>
            new Intl.NumberFormat('id-ID', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }).format(Number(value));
        await expect(allocationTable.getByRole('row').nth(1)).toContainText(
            formatId(allocations[0].inventory_amount),
        );
        await expect(allocationTable.getByRole('row').nth(1)).toContainText(
            formatId(allocations[0].cogs_amount),
        );
    });

    test('batalkan posting: status Dibatalkan dan aksi Edit/Posting tidak tersedia', async ({
        page,
    }) => {
        await loginWithIndonesianLocale(page);
        const seed = await fetchSeedContext(page);
        await openLandedCostPage(page);
        const draft = await createDraftViaApi(page, seed);

        await page.evaluate(async (ulid) => {
            const token = localStorage.getItem('api_token') || '';
            const response = await fetch(`/api/landed-costs/${ulid}/post`, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    Authorization: `Bearer ${token}`,
                },
            });
            if (!response.ok) {
                throw new Error(`Gagal posting (${response.status})`);
            }
        }, draft.ulid);

        await page.reload();
        const row = rowByNumber(page, draft.landed_cost_number);

        await row.getByRole('button', { name: ROW_ACTIONS }).click();
        await page.getByRole('menuitem', { name: 'Batalkan Posting' }).click();

        const cancelDialog = page.getByRole('alertdialog', {
            name: 'Batalkan posting biaya tambahan ini?',
        });
        const cancelResponse = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(`/api/landed-costs/${draft.ulid}/cancel`) &&
                response.request().method() === 'POST',
        );
        await cancelDialog
            .getByRole('button', { name: 'Ya, batalkan posting' })
            .click();
        await expectResponseOk(await cancelResponse);

        await expect(
            row.getByText('Dibatalkan', { exact: true }),
        ).toBeVisible();

        await row.getByRole('button', { name: ROW_ACTIONS }).click();
        await expect(page.getByRole('menuitem', { name: 'Edit' })).toHaveCount(
            0,
        );
        await expect(
            page.getByRole('menuitem', { name: 'Posting' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('menuitem', { name: 'Batalkan Posting' }),
        ).toHaveCount(0);
    });

    test('tautan dari Penerimaan Barang membuka Biaya Tambahan terfilter GR', async ({
        page,
    }) => {
        const pageErrors: string[] = [];
        page.on('pageerror', (error) => pageErrors.push(String(error)));

        await loginWithIndonesianLocale(page);
        const seed = await fetchSeedContext(page);
        const draft = await createDraftViaApi(page, seed);

        const grListResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/goods-receipts') &&
                response.request().method() === 'GET',
        );
        await page.goto('/goods-receipts');
        await expectResponseOk(await grListResponse);

        const grRow = rowByNumber(page, seed.grNumber);
        await grRow.getByRole('button', { name: ROW_ACTIONS }).click();
        const filteredListResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/landed-costs') &&
                response
                    .url()
                    .includes(`goods_receipt_id=${seed.goodsReceiptId}`) &&
                response.request().method() === 'GET',
        );
        await page.getByRole('menuitem', { name: 'Biaya Tambahan' }).click();
        await expectResponseOk(await filteredListResponse);

        await expect(page).toHaveURL(
            new RegExp(
                `/landed-costs\\?goods_receipt_id=${seed.goodsReceiptId}`,
            ),
        );
        await expect(
            page.getByRole('heading', { name: 'Biaya Tambahan' }),
        ).toBeVisible();
        await expect(
            rowByNumber(page, draft.landed_cost_number).getByText('Draf', {
                exact: true,
            }),
        ).toBeVisible();

        expect(pageErrors).toEqual([]);
    });
});
