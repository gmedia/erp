import { expect, test, type Page } from '@playwright/test';

import { apiGet, authHeaders } from '../business-flows/helpers';
import { expectResponseOk, login } from '../helpers';
import { runTinker, uniqueSuffix } from './helpers';

const VIEWER_EMAIL = 'marketplace-viewer@example.com';
const FIXTURE_PASSWORD = 'password';

const suffix = uniqueSuffix();
const fixtureConnectionName = `Koneksi Viewer ${suffix}`;

const FIXTURE_PHP = [
    `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${FIXTURE_PASSWORD}');`,
    `$perm = \\App\\Models\\Permission::where('name', 'marketplace_connection')->firstOrFail();`,
    `$user = \\App\\Models\\User::updateOrCreate(['email' => '${VIEWER_EMAIL}'], [`,
    `    'name' => 'Marketplace Viewer', 'password' => $hash, 'email_verified_at' => now(),`,
    `]);`,
    `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
    `    'employee_id' => 'EMP-MKT-VIEWER', 'name' => 'Marketplace Viewer', 'email' => '${VIEWER_EMAIL}',`,
    `]);`,
    `$emp->permissions()->sync([$perm->id]);`,
    `$companyId = \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');`,
    `\\App\\Models\\MarketplaceConnection::query()->firstOrCreate(`,
    `    ['company_id' => $companyId, 'provider' => 'shopee', 'name' => '${fixtureConnectionName}'],`,
    `    ['is_active' => true],`,
    `);`,
].join('\n');

async function loginViewer(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, VIEWER_EMAIL, FIXTURE_PASSWORD, {
        requireDashboard: false,
    });
}

test.describe('Marketplace permission gating (lihat-saja)', () => {
    test.beforeAll(() => {
        runTinker(FIXTURE_PHP);
    });

    test('daftar koneksi tidak menampilkan tombol tambah dan aksi baris', async ({
        page,
    }) => {
        await loginViewer(page);

        const listResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections') &&
                response.request().method() === 'GET',
        );
        await page.goto('/marketplace/connections');
        await expectResponseOk(await listResponse);

        await expect(
            page.getByRole('heading', { name: 'Koneksi Marketplace' }),
        ).toBeVisible();
        const row = page
            .getByRole('row')
            .filter({ hasText: fixtureConnectionName });
        await expect(row).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Tambah Koneksi' }),
        ).toHaveCount(0);
        await expect(row.getByRole('button', { name: 'Aksi' })).toHaveCount(0);

        const headers = await authHeaders(page);
        const createAttempt = await page.request.post(
            '/api/marketplace/connections',
            {
                headers,
                data: {
                    provider: 'shopee',
                    name: `Tidak Boleh ${suffix}`,
                },
            },
        );
        expect(createAttempt.status()).toBe(403);
    });

    test('detail koneksi tidak menampilkan aksi ubah/hapus/sinkron dan menolak API tulis', async ({
        page,
    }) => {
        await loginViewer(page);

        const list = await apiGet<{
            data: Array<{ ulid: string; name: string }>;
        }>(page, '/api/marketplace/connections?per_page=100');
        const connection = list.data.find(
            (item) => item.name === fixtureConnectionName,
        );
        expect(connection).toBeTruthy();

        const detailResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections/') &&
                response.request().method() === 'GET',
        );
        await page.goto(`/marketplace/connections/${connection?.ulid}`);
        await expectResponseOk(await detailResponse);
        await expect(
            page.getByRole('heading', { name: fixtureConnectionName }),
        ).toBeVisible();

        await expect(
            page.getByRole('button', { name: 'Ubah', exact: true }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Uji Koneksi' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Sinkron Stok' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Sinkron Harga' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Sinkron Pesanan' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Hapus', exact: true }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Tambah Pemetaan' }),
        ).toHaveCount(0);

        const headers = await authHeaders(page);
        const syncAttempt = await page.request.post(
            `/api/marketplace/connections/${connection?.ulid}/sync-stock`,
            { headers },
        );
        expect(syncAttempt.status()).toBe(403);
        const deleteAttempt = await page.request.delete(
            `/api/marketplace/connections/${connection?.ulid}`,
            { headers },
        );
        expect(deleteAttempt.status()).toBe(403);
    });
});
