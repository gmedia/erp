import { expect, Locator, Page, test } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { expectResponseOk, login } from '../helpers';

const OPEN_DIALOG = '[data-slot="dialog-content"][data-state="open"]';
const OPEN_POPOVER = '[data-slot="popover-content"][data-state="open"]';
const SUBMIT_BUTTON = /Add|Save|Simpan|Update|Perbarui/i;

const uniqueToken = () => `e2e${randomUUID().slice(0, 8).toLowerCase()}`;
const DOCUMENT_SEQUENCE_ULID_PATH =
    /^\/api\/document-sequences\/[0-9a-z]{26}$/i;

async function gotoListPage(page: Page, route: string, apiPath: string) {
    await login(page, undefined, undefined, { requireDashboard: false });
    const listResponse = page.waitForResponse(
        (r) =>
            r.request().method() === 'GET' &&
            new URL(r.url()).pathname === apiPath,
        { timeout: 30000 },
    );
    await page.goto(route);
    await expectResponseOk(await listResponse);
}

function openDialog(page: Page): Locator {
    return page.locator(OPEN_DIALOG);
}

/** Pilih opsi AsyncSelect dengan mengetik pencarian, sehingga tidak bergantung pada urutan/jumlah data seed. */
async function pickAsyncOption(
    page: Page,
    comboboxIndex: number,
    searchText: string,
): Promise<void> {
    await openDialog(page).getByRole('combobox').nth(comboboxIndex).click();
    const popover = page.locator(OPEN_POPOVER);
    await popover.getByPlaceholder('Search...').fill(searchText);
    const option = popover
        .locator('ul[aria-busy="false"] button:visible')
        .filter({ hasText: searchText })
        .first();
    await expect(option).toBeVisible({ timeout: 10000 });
    await option.click();
}

const bearer = (token: string) => ({
    Accept: 'application/json',
    Authorization: `Bearer ${token}`,
});

interface ProductFixture {
    id: number;
    ulid: string;
    code: string;
    name: string;
}

async function firstRefId(
    page: Page,
    token: string,
    path: string,
): Promise<number> {
    const response = await page.request.get(`${path}?per_page=1`, {
        headers: bearer(token),
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    const row = ((await response.json()) as { data: { id: number }[] }).data[0];
    expect(row, `${path} harus punya data seed`).toBeTruthy();
    return row.id;
}

/** Produk unik per test (tanpa harga) supaya baris harga baru dapat difilter di tabel yang sudah berisi data demo. */
async function createProductFixture(
    page: Page,
    token: string,
): Promise<ProductFixture> {
    const suffix = uniqueToken();
    const response = await page.request.post('/api/products', {
        headers: bearer(token),
        data: {
            code: `E2E-PP-${suffix}`.toUpperCase(),
            name: `Produk Harga E2E ${suffix}`,
            type: 'finished_good',
            product_category_id: await firstRefId(
                page,
                token,
                '/api/product-categories',
            ),
            unit_id: await firstRefId(page, token, '/api/units'),
            cost: '0',
            selling_price: '0',
            billing_model: 'one_time',
            status: 'active',
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: ProductFixture }).data;
}

/** Hapus harga milik produk fixture lalu produknya sendiri agar tidak mencemari test lain. */
async function cleanupProductFixture(
    page: Page,
    token: string,
    product: ProductFixture,
): Promise<void> {
    const prices = await page.request.get(
        `/api/product-prices?product_id=${product.id}&per_page=100`,
        { headers: bearer(token) },
    );
    if (prices.ok()) {
        const rows = (
            (await prices.json()) as { data: { id: number; ulid: string }[] }
        ).data;
        for (const row of rows) {
            await page.request.delete(`/api/product-prices/${row.ulid}`, {
                headers: bearer(token),
            });
        }
    }
    await page.request.delete(`/api/products/${product.ulid}`, {
        headers: bearer(token),
    });
}

async function adminToken(page: Page): Promise<string> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

async function gotoFilteredPrices(page: Page, product: ProductFixture) {
    const listResponse = page.waitForResponse(
        (r) =>
            r.request().method() === 'GET' &&
            new URL(r.url()).pathname === '/api/product-prices',
        { timeout: 30000 },
    );
    await page.goto(`/product-prices?search=${product.code}`);
    await expectResponseOk(await listResponse);
}

async function rowContaining(page: Page, text: string): Promise<Locator> {
    const row = page.locator('tbody tr').filter({ hasText: text }).first();
    await expect(row).toBeVisible();
    return row;
}

async function openRowActions(page: Page, text: string) {
    const row = await rowContaining(page, text);
    await row.getByRole('button').last().click();
}

test.describe('Product Prices E2E', () => {
    let token: string;
    let product: ProductFixture;

    test.beforeEach(async ({ page }) => {
        await gotoListPage(page, '/product-prices', '/api/product-prices');
        token = await adminToken(page);
        product = await createProductFixture(page, token);
    });

    test.afterEach(async ({ page }) => {
        await cleanupProductFixture(page, token, product);
    });

    test('can add a product price through the dialog and see it in the list', async ({
        page,
    }) => {
        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await expect(dialog).toBeVisible();

        await pickAsyncOption(page, 0, product.name);
        await dialog.locator('input[name="price"]').fill('150000');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();

        await expect(dialog).toBeHidden({ timeout: 10000 });
        await gotoFilteredPrices(page, product);
        await expect(await rowContaining(page, product.name)).toBeVisible();
    });

    test('shows a validation message when the price is empty', async ({
        page,
    }) => {
        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await expect(dialog).toBeVisible();

        await pickAsyncOption(page, 0, product.name);
        await dialog.locator('input[name="price"]').fill('');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();

        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('Price is required')).toBeVisible();
    });

    test('can edit and then delete a product price', async ({ page }) => {
        await page.getByRole('button', { name: /Add/i }).click();
        const createDialog = openDialog(page);
        await pickAsyncOption(page, 0, product.name);
        await createDialog.locator('input[name="price"]').fill('200000');
        await createDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(createDialog).toBeHidden({ timeout: 10000 });

        await gotoFilteredPrices(page, product);
        await openRowActions(page, product.name);
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = openDialog(page);
        await expect(editDialog).toBeVisible();
        await editDialog.locator('input[name="min_qty"]').fill('10');
        await editDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(editDialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, product.name);
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        await page.getByRole('button', { name: 'Delete' }).click();
        await expect(
            page.locator('tbody tr').filter({ hasText: product.name }),
        ).toHaveCount(0, { timeout: 10000 });
    });
});

test.describe('Document Sequences E2E', () => {
    test('can preview the next number of a saved document sequence', async ({
        page,
    }) => {
        const documentType = `e2e_${uniqueToken()}`;
        await gotoListPage(
            page,
            '/document-sequences',
            '/api/document-sequences',
        );

        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await expect(dialog).toBeVisible();

        await dialog.locator('input[name="document_type"]').fill(documentType);
        await dialog.locator('input[name="prefix"]').fill('INV');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(dialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, documentType);
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = openDialog(page);
        await expect(editDialog).toBeVisible();

        const previewResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'POST' &&
                new URL(r.url()).pathname === '/api/document-sequences/preview',
            { timeout: 30000 },
        );
        await editDialog
            .getByRole('button', { name: /Preview Number|Pratinjau Nomor/i })
            .click();
        await expectResponseOk(await previewResponse);
        await expect(page.getByText(/INV-\d{4}-/)).toBeVisible();
    });

    test('rejects a number format that lacks the {SEQ} placeholder', async ({
        page,
    }) => {
        await gotoListPage(
            page,
            '/document-sequences',
            '/api/document-sequences',
        );

        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await dialog
            .locator('input[name="document_type"]')
            .fill(`e2e_${uniqueToken()}`);
        await dialog.locator('input[name="prefix"]').fill('PO');
        await dialog
            .locator('input[name="format_pattern"]')
            .fill('{PREFIX}-{YYYY}');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();

        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('{SEQ}', { exact: false })).toBeVisible();
    });

    test('can edit and then delete a document sequence by ulid', async ({
        page,
    }) => {
        const documentType = `e2e_${uniqueToken()}`;
        await gotoListPage(
            page,
            '/document-sequences',
            '/api/document-sequences',
        );

        await page.getByRole('button', { name: /Add/i }).click();
        const createDialog = openDialog(page);
        await expect(createDialog).toBeVisible();
        await createDialog
            .locator('input[name="document_type"]')
            .fill(documentType);
        await createDialog.locator('input[name="prefix"]').fill('DS');
        await createDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(createDialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, documentType);
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = openDialog(page);
        await expect(editDialog).toBeVisible();
        await editDialog.locator('input[name="padding"]').fill('8');

        const updateResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'PUT' &&
                DOCUMENT_SEQUENCE_ULID_PATH.test(new URL(r.url()).pathname),
            { timeout: 30000 },
        );
        await editDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expectResponseOk(await updateResponse);
        await expect(editDialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, documentType);
        await page.getByRole('menuitem', { name: 'Delete' }).click();

        const deleteResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'DELETE' &&
                DOCUMENT_SEQUENCE_ULID_PATH.test(new URL(r.url()).pathname),
            { timeout: 30000 },
        );
        await page.getByRole('button', { name: 'Delete' }).click();
        await expectResponseOk(await deleteResponse);
        await expect(
            page.locator('tbody tr').filter({ hasText: documentType }),
        ).toHaveCount(0, { timeout: 10000 });
    });
});
