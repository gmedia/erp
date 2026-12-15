import { expect, test, type Page } from '@playwright/test';

import { expectResponseOk } from '../helpers';
import {
    createConnectionViaApi,
    deleteConnectionViaApi,
    loginWithLocale,
    openConnectionsPage,
    uniqueSuffix,
} from './helpers';

const createdConnectionUlids = new Set<string>();

async function cleanupCreated(page: Page): Promise<void> {
    for (const ulid of createdConnectionUlids) {
        await deleteConnectionViaApi(page, ulid);
    }
    createdConnectionUlids.clear();
}

test.beforeEach(() => {
    createdConnectionUlids.clear();
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

test.describe('Marketplace Connections', () => {
    test('membuat, mengubah tanpa menampilkan kredensial, menguji koneksi, dan menghapus koneksi', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Resmi ${suffix}`;
        const updatedName = `Toko Resmi Utama ${suffix}`;

        await loginWithLocale(page);
        await openConnectionsPage(page);

        await page.getByRole('button', { name: 'Tambah Koneksi' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Koneksi',
        });
        await expect(createDialog).toBeVisible();

        await createDialog.getByLabel('Nama Koneksi').fill(connectionName);
        await createDialog.getByRole('combobox', { name: 'Penyedia' }).click();
        await page
            .getByRole('option', { name: 'Tokopedia', exact: true })
            .click();
        await createDialog.getByLabel('Client ID').fill('client-e2e');
        await createDialog.getByLabel('Client Secret').fill('rahasia-client');
        await createDialog.getByLabel('Shop ID').fill('shop-e2e');
        await createDialog
            .getByLabel('Webhook Secret')
            .fill('rahasia-webhook-e2e');

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/marketplace/connections') &&
                response.request().method() === 'POST',
        );
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        const created = await createResponse;
        await expectResponseOk(created);
        expect(created.status()).toBe(201);
        const createdBody = (await created.json()) as {
            data: { ulid: string };
        };
        createdConnectionUlids.add(createdBody.data.ulid);

        await expect(
            page.getByText('Koneksi marketplace berhasil dibuat.').first(),
        ).toBeVisible();
        const createdRow = page
            .getByRole('row')
            .filter({ hasText: connectionName });
        await expect(createdRow).toBeVisible();
        await expect(
            createdRow.getByText('Tokopedia', { exact: true }),
        ).toBeVisible();
        await expect(
            createdRow.getByText('Aktif', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('rahasia-client')).toHaveCount(0);
        await expect(page.getByText('rahasia-webhook-e2e')).toHaveCount(0);

        await createdRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Koneksi' });
        await expect(editDialog).toBeVisible();
        await expect(editDialog.getByLabel('Nama Koneksi')).toHaveValue(
            connectionName,
        );
        await expect(editDialog.getByLabel('Client ID')).toHaveValue('');
        await expect(editDialog.getByLabel('Client Secret')).toHaveValue('');
        await expect(editDialog.getByLabel('Webhook Secret')).toHaveValue('');
        await expect(
            editDialog.getByText(
                /Kredensial tersimpan tidak pernah ditampilkan/,
            ),
        ).toBeVisible();

        await editDialog.getByLabel('Nama Koneksi').fill(updatedName);

        const testResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/test-connection') &&
                response.request().method() === 'POST',
        );
        await editDialog.getByRole('button', { name: 'Uji Koneksi' }).click();
        await expectResponseOk(await testResponse);
        await expect(page.getByText('Koneksi gagal.').first()).toBeVisible();

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await updateResponse);
        await expect(
            page.getByText('Koneksi marketplace berhasil diperbarui.').first(),
        ).toBeVisible();
        await expect(editDialog).toBeHidden();

        const updatedRow = page
            .getByRole('row')
            .filter({ hasText: updatedName });
        await expect(updatedRow).toBeVisible();

        await updatedRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Hapus' }).click();
        const deleteDialog = page.getByRole('alertdialog', {
            name: 'Hapus Koneksi',
        });
        await expect(deleteDialog).toBeVisible();
        const deleteResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections/') &&
                response.request().method() === 'DELETE',
        );
        await deleteDialog.getByRole('button', { name: 'Hapus' }).click();
        const deleted = await deleteResponse;
        await expectResponseOk(deleted);
        expect(deleted.status()).toBe(204);
        await expect(
            page.getByText('Koneksi marketplace berhasil dihapus.').first(),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: updatedName }),
        ).toHaveCount(0);
    });

    test('menampilkan detail koneksi, mengubah dari halaman detail, dan menghapusnya', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Detail ${suffix}`;
        const updatedName = `Toko Detail Utama ${suffix}`;

        await loginWithLocale(page);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            credentials: {
                partner_id: '100234567',
                partner_key: 'rahasia-partner-detail',
                shop_id: '778899',
            },
            webhook_secret: 'rahasia-webhook-detail',
            config: {
                sync_stock: true,
                sync_price: true,
                sync_orders: true,
            },
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);

        await page.goto(`/marketplace/connections/${connection.ulid}`);
        await expect(
            page.getByRole('heading', { name: connectionName }),
        ).toBeVisible();
        await expect(page.getByText('Shopee', { exact: true })).toBeVisible();
        await expect(
            page.getByText('Kredensial Terkonfigurasi', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText('Webhook Secret Terisi', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('rahasia-partner-detail')).toHaveCount(0);
        await expect(page.getByText('rahasia-webhook-detail')).toHaveCount(0);

        await page.getByRole('button', { name: 'Ubah', exact: true }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Koneksi' });
        await expect(editDialog).toBeVisible();
        await expect(editDialog.getByLabel('Nama Koneksi')).toHaveValue(
            connectionName,
        );
        await expect(editDialog.getByLabel('Partner Key')).toHaveValue('');
        await expect(editDialog.getByLabel('Webhook Secret')).toHaveValue('');
        await editDialog.getByLabel('Nama Koneksi').fill(updatedName);

        const testResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/test-connection') &&
                response.request().method() === 'POST',
        );
        await editDialog.getByRole('button', { name: 'Uji Koneksi' }).click();
        await expectResponseOk(await testResponse);
        await expect(page.getByText('Koneksi gagal.').first()).toBeVisible();

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await updateResponse);
        await expect(editDialog).toBeHidden();
        await expect(
            page.getByRole('heading', { name: updatedName }),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Hapus', exact: true }).click();
        const deleteDialog = page.getByRole('alertdialog', {
            name: 'Hapus Koneksi',
        });
        await expect(deleteDialog).toBeVisible();
        const deleteResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections/') &&
                response.request().method() === 'DELETE',
        );
        await deleteDialog.getByRole('button', { name: 'Hapus' }).click();
        const deleted = await deleteResponse;
        await expectResponseOk(deleted);
        expect(deleted.status()).toBe(204);
        await expect(
            page.getByRole('heading', { name: 'Koneksi Marketplace' }),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: updatedName }),
        ).toHaveCount(0);
    });

    test('memfilter daftar koneksi berdasarkan pencarian, penyedia, dan status', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const shopeeName = `Toko Shopee ${suffix}`;
        const tokopediaName = `Toko Tokopedia ${suffix}`;

        await loginWithLocale(page);
        const shopee = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: shopeeName,
            is_active: true,
        });
        const tokopedia = await createConnectionViaApi(page, {
            provider: 'tokopedia',
            name: tokopediaName,
            is_active: false,
        });
        createdConnectionUlids.add(shopee.ulid);
        createdConnectionUlids.add(tokopedia.ulid);

        await openConnectionsPage(page);
        await expect(
            page.getByRole('row').filter({ hasText: shopeeName }),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: tokopediaName }),
        ).toBeVisible();

        const searchResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections?') &&
                response.request().method() === 'GET',
        );
        await page.getByPlaceholder('Cari nama koneksi...').fill('Tokopedia');
        await expectResponseOk(await searchResponse);
        await expect(
            page.getByRole('row').filter({ hasText: tokopediaName }),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: shopeeName }),
        ).toHaveCount(0);

        await page.getByPlaceholder('Cari nama koneksi...').fill('');
        await page.getByRole('combobox', { name: 'Penyedia' }).click();
        await page.getByRole('option', { name: 'Shopee', exact: true }).click();
        await expect(
            page.getByRole('row').filter({ hasText: shopeeName }),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: tokopediaName }),
        ).toHaveCount(0);

        await page.getByRole('combobox', { name: 'Penyedia' }).click();
        await page
            .getByRole('option', { name: 'Semua penyedia', exact: true })
            .click();
        await page.getByRole('combobox', { name: 'Status' }).click();
        await page
            .getByRole('option', { name: 'Nonaktif', exact: true })
            .click();
        await expect(
            page.getByRole('row').filter({ hasText: tokopediaName }),
        ).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: shopeeName }),
        ).toHaveCount(0);
    });
});
