import { expect, test, type Page } from '@playwright/test';

import {
    createConnectionViaApi,
    deleteConnectionViaApi,
    loginWithLocale,
    runTinker,
    uniqueSuffix,
} from './helpers';

const createdConnectionUlids = new Set<string>();

test.beforeEach(() => {
    createdConnectionUlids.clear();
});

test.afterEach(async ({ page }) => {
    for (const ulid of createdConnectionUlids) {
        await deleteConnectionViaApi(page, ulid);
    }
    createdConnectionUlids.clear();
});

async function seedSyncLogs(ulid: string, suffix: string): Promise<void> {
    const rows = Array.from({ length: 17 }, (_, index) => {
        const number = index + 1;
        const direction = number % 2 === 0 ? 'outbound' : 'inbound';
        const entityType =
            number % 3 === 0 ? 'price' : number % 3 === 1 ? 'order' : 'stock';
        const status =
            number % 4 === 0
                ? 'failed'
                : number % 5 === 0
                  ? 'pending'
                  : 'success';
        const minutesAgo = 100 - number;

        return `['marketplace_connection_id' => $c->id, 'direction' => '${direction}', 'entity_type' => '${entityType}', 'status' => '${status}', 'message' => 'Log sinkronisasi ${suffix} #${number}', 'payload' => ['number' => ${number}], 'created_at' => now()->subMinutes(${minutesAgo})]`;
    }).join(', ');

    const php = [
        `$c = \\App\\Models\\MarketplaceConnection::where('ulid', '${ulid}')->firstOrFail();`,
        `foreach ([${rows}] as $row) { \\App\\Models\\MarketplaceSyncLog::create($row); }`,
    ].join('\n');

    runTinker(php);
}

async function openDetail(
    page: Page,
    ulid: string,
    name: string,
): Promise<void> {
    await page.goto(`/marketplace/connections/${ulid}`);
    await expect(page.getByRole('heading', { name })).toBeVisible();
}

test.describe('Marketplace Sync Logs & Triggers', () => {
    test('menampilkan log, memfilter arah/status/entitas, dan berpindah halaman', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Sync Log ${suffix}`;

        await loginWithLocale(page);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);
        await seedSyncLogs(connection.ulid, suffix);

        await openDetail(page, connection.ulid, connectionName);
        await page.getByRole('tab', { name: 'Log Sinkronisasi' }).click();

        const newest = `Log sinkronisasi ${suffix} #17`;
        const oldest = `Log sinkronisasi ${suffix} #1`;

        await expect(page.getByText(newest, { exact: true })).toBeVisible();
        await expect(page.getByText(oldest, { exact: true })).toHaveCount(0);

        const pagination = page.locator('nav[aria-label="pagination"]');
        await pagination.getByRole('link', { name: '2', exact: true }).click();
        await expect(page.getByText(oldest, { exact: true })).toBeVisible();
        await expect(page.getByText(newest, { exact: true })).toHaveCount(0);

        await page.getByRole('combobox', { name: 'Arah' }).click();
        await page.getByRole('option', { name: 'Keluar', exact: true }).click();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #16`, { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #17`, { exact: true }),
        ).toHaveCount(0);

        await page.getByRole('combobox', { name: 'Status' }).click();
        await page.getByRole('option', { name: 'Gagal', exact: true }).click();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #16`, { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #14`, { exact: true }),
        ).toHaveCount(0);

        await page.getByRole('combobox', { name: 'Jenis Entitas' }).click();
        await page.getByRole('option', { name: 'Stok', exact: true }).click();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #8`, { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #16`, { exact: true }),
        ).toHaveCount(0);
    });

    test('tombol sinkronisasi memanggil endpoint nyata dan menampilkan kegagalan adapter', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Sync Real ${suffix}`;

        await loginWithLocale(page);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);

        await openDetail(page, connection.ulid, connectionName);

        const syncResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/sync-stock') &&
                response.request().method() === 'POST',
        );
        await page.getByRole('button', { name: 'Sinkron Stok' }).click();
        const response = await syncResponse;
        expect(response.status()).toBe(422);
        await expect(
            page.getByText(/Unsupported marketplace adapter/).first(),
        ).toBeVisible();
    });

    test('tombol sinkronisasi menampilkan ringkasan hasil untuk stok, harga, dan pesanan', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Sync Ringkasan ${suffix}`;

        await loginWithLocale(page);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);

        await page.route(
            '**/api/marketplace/connections/*/sync-stock',
            async (route) => {
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: { total: 2, success: 2, failed: 0, results: [] },
                    }),
                });
            },
        );
        await page.route(
            '**/api/marketplace/connections/*/sync-prices',
            async (route) => {
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: { total: 1, success: 1, failed: 0, results: [] },
                    }),
                });
            },
        );
        await page.route(
            '**/api/marketplace/connections/*/sync-orders',
            async (route) => {
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: { fetched: 3, imported: 2, mappings: [] },
                    }),
                });
            },
        );

        await openDetail(page, connection.ulid, connectionName);

        await page.getByRole('button', { name: 'Sinkron Stok' }).click();
        await expect(
            page.getByText('Stok: 2 berhasil, 0 gagal dari 2.'),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Sinkron Harga' }).click();
        await expect(
            page.getByText('Harga: 1 berhasil, 0 gagal dari 1.'),
        ).toBeVisible();

        await page.getByRole('button', { name: 'Sinkron Pesanan' }).click();
        await expect(
            page.getByText('Pesanan: 3 ditarik, 2 diimpor.'),
        ).toBeVisible();
    });

    test('memuat ulang log sinkronisasi setelah pemicu sinkronisasi berhasil', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Sync Refresh ${suffix}`;

        await loginWithLocale(page);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);
        await seedSyncLogs(connection.ulid, suffix);

        await page.route(
            '**/api/marketplace/connections/*/sync-prices',
            async (route) => {
                await route.fulfill({
                    status: 200,
                    contentType: 'application/json',
                    body: JSON.stringify({
                        data: { total: 1, success: 1, failed: 0, results: [] },
                    }),
                });
            },
        );

        await openDetail(page, connection.ulid, connectionName);
        await page.getByRole('tab', { name: 'Log Sinkronisasi' }).click();
        await expect(
            page.getByText(`Log sinkronisasi ${suffix} #17`, { exact: true }),
        ).toBeVisible();

        const refetchPromise = page.waitForResponse(
            (response) =>
                response.url().includes('/sync-logs') &&
                response.request().method() === 'GET',
        );
        await page.getByRole('button', { name: 'Sinkron Harga' }).click();
        await expect(
            page.getByText('Harga: 1 berhasil, 0 gagal dari 1.'),
        ).toBeVisible();
        const refetched = await refetchPromise;
        expect(refetched.status()).toBeLessThan(400);
    });

    test('menampilkan tombol kembali saat koneksi tidak ditemukan', async ({
        page,
    }) => {
        await loginWithLocale(page);
        await page.goto('/marketplace/connections/01ARZ3NDEKTSV4RRFFQ69G5FAV');
        await expect(
            page.getByText('Koneksi marketplace tidak ditemukan.'),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Kembali ke Koneksi' }),
        ).toBeVisible();
    });
});
