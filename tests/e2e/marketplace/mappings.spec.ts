import { expect, test, type Page } from '@playwright/test';

import { authHeaders } from '../business-flows/helpers';
import { expectResponseOk, selectAsyncOption } from '../helpers';
import {
    createConnectionViaApi,
    deleteConnectionViaApi,
    loginWithLocale,
    uniqueSuffix,
} from './helpers';

const createdConnectionUlids = new Set<string>();

type ProductOption = {
    id: number;
    name: string;
    code: string;
};

async function firstProduct(page: Page): Promise<ProductOption> {
    const headers = await authHeaders(page);
    const response = await page.request.get('/api/products?per_page=50', {
        headers,
    });
    expect(response.ok()).toBeTruthy();
    const body = (await response.json()) as { data: ProductOption[] };
    expect(body.data.length).toBeGreaterThan(0);

    return body.data[0];
}

async function openDetailPage(
    page: Page,
    ulid: string,
    name: string,
): Promise<void> {
    await page.goto(`/marketplace/connections/${ulid}`);
    await expect(page.getByRole('heading', { name })).toBeVisible();
    await expect(
        page.getByRole('tab', { name: 'Pemetaan Produk' }),
    ).toBeVisible();
}

test.beforeEach(() => {
    createdConnectionUlids.clear();
});

test.afterEach(async ({ page }) => {
    for (const ulid of createdConnectionUlids) {
        await deleteConnectionViaApi(page, ulid);
    }
    createdConnectionUlids.clear();
});

test.describe('Marketplace Product Mappings', () => {
    test('menambah, mengubah, dan menghapus pemetaan produk dengan produk AsyncSelect', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Mapping ${suffix}`;

        await loginWithLocale(page);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);
        const product = await firstProduct(page);

        await openDetailPage(page, connection.ulid, connectionName);

        await page.getByRole('button', { name: 'Tambah Pemetaan' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Pemetaan Produk',
        });
        await expect(createDialog).toBeVisible();

        await selectAsyncOption(
            page,
            createDialog.getByRole('combobox', { name: 'Produk' }),
            product.code,
        );
        await createDialog
            .getByLabel('ID Produk Eksternal')
            .fill(`MP-E2E-${suffix}`);
        await createDialog
            .getByLabel('SKU Eksternal')
            .fill(`SKU-E2E-${suffix}`);

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/product-mappings') &&
                response.request().method() === 'POST',
        );
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        const created = await createResponse;
        await expectResponseOk(created);
        expect(created.status()).toBe(201);

        await expect(
            page.getByText('Pemetaan produk berhasil dibuat.').first(),
        ).toBeVisible();
        const row = page
            .getByRole('row')
            .filter({ hasText: `MP-E2E-${suffix}` });
        await expect(row).toBeVisible();
        await expect(row.getByText(product.name)).toBeVisible();
        await expect(row.getByText(`SKU-E2E-${suffix}`)).toBeVisible();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Pemetaan Produk',
        });
        await expect(editDialog).toBeVisible();
        await expect(editDialog.getByLabel('ID Produk Eksternal')).toHaveValue(
            `MP-E2E-${suffix}`,
        );
        await editDialog
            .getByLabel('SKU Eksternal')
            .fill(`SKU-E2E-UBAH-${suffix}`);

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/product-mappings/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await updateResponse);
        await expect(
            page.getByText('Pemetaan produk berhasil diperbarui.').first(),
        ).toBeVisible();
        await expect(editDialog).toBeHidden();
        await expect(
            page.getByRole('row').filter({ hasText: `SKU-E2E-UBAH-${suffix}` }),
        ).toBeVisible();

        await page
            .getByRole('row')
            .filter({ hasText: `MP-E2E-${suffix}` })
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page.getByRole('menuitem', { name: 'Hapus' }).click();
        const deleteDialog = page.getByRole('alertdialog', {
            name: 'Hapus Pemetaan',
        });
        await expect(deleteDialog).toBeVisible();
        const deleteResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/product-mappings/') &&
                response.request().method() === 'DELETE',
        );
        await deleteDialog.getByRole('button', { name: 'Hapus' }).click();
        const deleted = await deleteResponse;
        await expectResponseOk(deleted);
        expect(deleted.status()).toBe(204);
        await expect(
            page.getByText('Pemetaan produk berhasil dihapus.').first(),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: `MP-E2E-${suffix}` }),
        ).toHaveCount(0);
    });
});
