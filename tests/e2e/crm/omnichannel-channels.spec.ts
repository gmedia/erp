import { expect, test, type Page } from '@playwright/test';

import { authHeaders } from '../business-flows/helpers';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';

/**
 * T6C-CRM-PR4 (#1455): pengaturan kanal omnichannel.
 *
 * Kanal unik per test; ULID yang dibuat lewat UI dibersihkan di afterEach
 * supaya kegagalan di tengah alur tidak meninggalkan data.
 */

const RUN =
    `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
const createdChannelUlids = new Set<string>();

async function loginWithLocale(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, DEFAULT_E2E_EMAIL, 'password', {
        requireDashboard: false,
    });
}

async function cleanupCreated(page: Page): Promise<void> {
    if (createdChannelUlids.size === 0) {
        return;
    }

    let headers: Record<string, string>;
    try {
        headers = await authHeaders(page);
    } catch {
        createdChannelUlids.clear();
        return;
    }

    for (const ulid of createdChannelUlids) {
        await page.request
            .delete(`/api/omnichannel/channels/${ulid}`, { headers })
            .catch(() => undefined);
    }
    createdChannelUlids.clear();
}

async function openChannelsPage(page: Page): Promise<void> {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.url().includes('/api/omnichannel/channels') &&
            response.request().method() === 'GET',
    );
    await page.goto('/settings/omnichannel-channels');
    await expectResponseOk(await responsePromise);
    await expect(
        page.getByRole('heading', { name: 'Kanal Omnichannel' }),
    ).toBeVisible();
}

test.beforeEach(() => {
    createdChannelUlids.clear();
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

test.describe('Omnichannel Channels', () => {
    test('membuat kanal email, mengubah tanpa menampilkan kredensial, menguji koneksi, dan menghapus', async ({
        page,
    }) => {
        const suffix = `${RUN}${Math.floor(Math.random() * 1000)}`;
        const channelName = `Kanal Email ${suffix}`;
        const updatedName = `Kanal Email Utama ${suffix}`;
        const fromAddress = `inbox.${suffix}@example.com`;

        await loginWithLocale(page);
        await openChannelsPage(page);

        await page.getByRole('button', { name: 'Tambah Kanal' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Kanal',
        });
        await expect(createDialog).toBeVisible();

        await createDialog.getByLabel('Nama Kanal').fill(channelName);
        await createDialog
            .getByRole('combobox', { name: 'Tipe Kanal' })
            .click();
        await page.getByRole('option', { name: 'Email', exact: true }).click();
        await createDialog.getByLabel('Alamat Pengirim').fill(fromAddress);
        await createDialog.getByLabel('Nama Pengirim').fill('Tim Penjualan');
        await createDialog
            .getByLabel('Subjek Default')
            .fill(`Balasan ${suffix}`);
        await createDialog.getByLabel('Host SMTP').fill('smtp.example.com');
        await createDialog
            .getByLabel('Nama Pengguna SMTP')
            .fill(`smtp.${suffix}@example.com`);
        await createDialog.getByLabel('Kata Sandi SMTP').fill('rahasia-smtp');
        await createDialog.getByLabel('Webhook Secret').fill('rahasia-webhook');

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/channels') &&
                response.request().method() === 'POST',
        );
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        const created = await createResponse;
        await expectResponseOk(created);
        expect(created.status()).toBe(201);
        const createdBody = (await created.json()) as {
            data: { ulid: string };
        };
        createdChannelUlids.add(createdBody.data.ulid);

        await expect(page.getByText('Kanal berhasil dibuat.')).toBeVisible();
        const createdRow = page
            .getByRole('row')
            .filter({ hasText: channelName });
        await expect(createdRow).toBeVisible();
        await expect(
            createdRow.getByText('Email', { exact: true }),
        ).toBeVisible();
        await expect(page.getByText('rahasia-smtp')).toHaveCount(0);
        await expect(page.getByText('rahasia-webhook')).toHaveCount(0);

        await createdRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Kanal' });
        await expect(editDialog).toBeVisible();
        await expect(editDialog.getByLabel('Nama Kanal')).toHaveValue(
            channelName,
        );
        await expect(editDialog.getByLabel('Alamat Pengirim')).toHaveValue(
            fromAddress,
        );
        await expect(editDialog.getByLabel('Kata Sandi SMTP')).toHaveValue('');
        await expect(editDialog.getByLabel('Webhook Secret')).toHaveValue('');

        await editDialog.getByLabel('Nama Kanal').fill(updatedName);

        const testResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/test-connection') &&
                response.request().method() === 'POST',
        );
        await editDialog.getByRole('button', { name: 'Uji Koneksi' }).click();
        await expectResponseOk(await testResponse);
        await expect(page.getByText('Koneksi berhasil.')).toBeVisible();

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/channels/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        await expectResponseOk(await updateResponse);
        await expect(
            page.getByText('Kanal berhasil diperbarui.'),
        ).toBeVisible();
        await expect(editDialog).toBeHidden();

        const updatedRow = page
            .getByRole('row')
            .filter({ hasText: updatedName });
        await expect(updatedRow).toBeVisible();

        await updatedRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Hapus' }).click();
        const deleteDialog = page.getByRole('alertdialog', {
            name: 'Hapus Kanal',
        });
        await expect(deleteDialog).toBeVisible();
        const deleteResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/channels/') &&
                response.request().method() === 'DELETE',
        );
        await deleteDialog.getByRole('button', { name: 'Hapus' }).click();
        const deleted = await deleteResponse;
        await expectResponseOk(deleted);
        expect(deleted.status()).toBe(204);
        await expect(page.getByText('Kanal berhasil dihapus.')).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: updatedName }),
        ).toHaveCount(0);
    });

    test('kanal WhatsApp menampilkan field khusus dan kredensial tidak pernah diisi ulang', async ({
        page,
    }) => {
        const suffix = `${RUN}w${Math.floor(Math.random() * 1000)}`;
        const channelName = `Kanal WhatsApp ${suffix}`;

        await loginWithLocale(page);
        await openChannelsPage(page);

        await page.getByRole('button', { name: 'Tambah Kanal' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Kanal',
        });
        await expect(createDialog).toBeVisible();

        await createDialog.getByLabel('Nama Kanal').fill(channelName);
        await createDialog.getByLabel('Phone Number ID').fill('1234567890');
        await createDialog.getByLabel('Access Token').fill('token-rahasia');
        await createDialog.getByLabel('App Secret').fill('rahasia-app-secret');
        await createDialog.getByLabel('Verify Token').fill('verify-rahasia');
        await createDialog.getByLabel('Versi API').fill('v20.0');

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/channels') &&
                response.request().method() === 'POST',
        );
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        const created = await createResponse;
        await expectResponseOk(created);
        expect(created.status()).toBe(201);
        const createdBody = (await created.json()) as {
            data: { ulid: string };
        };
        createdChannelUlids.add(createdBody.data.ulid);
        await expect(page.getByText('Kanal berhasil dibuat.')).toBeVisible();

        const row = page.getByRole('row').filter({ hasText: channelName });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();

        const editDialog = page.getByRole('dialog', { name: 'Ubah Kanal' });
        await expect(editDialog).toBeVisible();
        await expect(editDialog.getByLabel('Phone Number ID')).toHaveValue(
            '1234567890',
        );
        await expect(editDialog.getByLabel('Versi API')).toHaveValue('v20.0');
        await expect(editDialog.getByLabel('Access Token')).toHaveValue('');
        await expect(editDialog.getByLabel('App Secret')).toHaveValue('');
        await expect(editDialog.getByLabel('Verify Token')).toHaveValue('');
        await expect(
            editDialog.getByText(
                /Kredensial tersimpan tidak pernah ditampilkan/,
            ),
        ).toBeVisible();
        await editDialog.getByRole('button', { name: 'Batal' }).click();
        await expect(editDialog).toBeHidden();
    });
});
