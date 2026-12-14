import { APIRequestContext, Page, expect, test } from '@playwright/test';

/**
 * E2E antrean offline dan pemulihan sinkronisasi (T5C2-PR7, #1371).
 *
 * Mutasi diantrekan lewat seam uji `window.__erpOffline` (lib/offline/test-seam.ts), yang memanggil
 * `enqueueMutation` / `flushQueue` / `sendQueuedItemOverHttp` yang sama dengan aplikasi. Seam ini
 * hanya ada di build dev atau `VITE_E2E=1`; spec memverifikasi itu di awal agar gagal jelas bila
 * build salah.
 *
 * Server dicek lewat API (bukan UI) agar hasil sinkron tidak bergantung pada render.
 */

const API_TOKEN_KEY = 'api_token';

interface StocktakeItem {
    product: { id: number };
    counted_quantity: string | null;
}

interface SeamSnapshotRow {
    clientMutationId: string;
    status: 'pending' | 'syncing' | 'synced' | 'conflict' | 'failed';
    attempts: number;
    lastErrorCode: string | null;
    url: string;
    method: string;
}

interface OfflineSeam {
    enqueue(input: {
        method: 'POST' | 'PUT';
        url: string;
        body?: unknown;
    }): Promise<{ clientMutationId: string }>;
    flush(): Promise<void>;
    snapshot(): Promise<SeamSnapshotRow[]>;
}

declare global {
    interface Window {
        __erpOffline?: OfflineSeam;
    }
}

const WAREHOUSE_ID = 1;
const PRODUCT_ID = 1;
const UNIT_ID = 1;

async function apiToken(page: Page): Promise<string> {
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        API_TOKEN_KEY,
    );
    if (!token) throw new Error('api_token missing from browser localStorage');
    return token;
}

async function authHeaders(page: Page): Promise<Record<string, string>> {
    return {
        Accept: 'application/json',
        Authorization: `Bearer ${await apiToken(page)}`,
    };
}

async function createDraftStocktake(
    api: APIRequestContext,
    headers: Record<string, string>,
) {
    const number = `SO-OFF-${Date.now()}-${Math.random().toString(36).slice(2, 7).toUpperCase()}`;
    const response = await api.post('/api/inventory-stocktakes', {
        headers,
        data: {
            stocktake_number: number,
            warehouse_id: WAREHOUSE_ID,
            stocktake_date: new Date().toISOString().slice(0, 10),
            status: 'draft',
        },
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    const body = (await response.json()) as {
        data: { id: number; updated_at: string };
    };
    return body.data;
}

async function readItems(
    api: APIRequestContext,
    headers: Record<string, string>,
    stocktakeId: number,
): Promise<StocktakeItem[]> {
    const response = await api.get(
        `/api/inventory-stocktakes/${stocktakeId}/items`,
        { headers },
    );
    expect(response.ok()).toBeTruthy();
    const body = (await response.json()) as { data: StocktakeItem[] };
    return body.data;
}

async function gotoApp(page: Page): Promise<void> {
    await page.goto('/settings/profile');
    await expect(page.locator('body')).toBeVisible();
    // Seam hanya terpasang di build dev/VITE_E2E. Gagal cepat dengan pesan jelas bila tidak ada.
    await expect
        .poll(
            () =>
                page.evaluate(
                    () => typeof window.__erpOffline?.enqueue === 'function',
                ),
            {
                message:
                    'window.__erpOffline tidak terpasang: jalankan build dengan VITE_E2E=1',
                timeout: 30_000,
            },
        )
        .toBe(true);
    // Namespace IndexedDB diikat setelah /api/me; sebelum itu tulis ditolak (race dengan login).
    await expect
        .poll(
            () =>
                page.evaluate(async () => {
                    try {
                        await window.__erpOffline!.snapshot();
                        return true;
                    } catch {
                        return false;
                    }
                }),
            {
                message:
                    'namespace offline belum terikat setelah login (/api/me)',
                timeout: 30_000,
            },
        )
        .toBe(true);
}

function indicator(page: Page) {
    return page.getByTestId('sync-status-indicator');
}

const OFFLINE_MUTATION_GLOB = '**/api/inventory-stocktakes/*/items';

const DRAIN_MAX_ROUNDS = 12;
const DRAIN_ROUND_MS = 1_000;

async function drainQueue(page: Page): Promise<void> {
    for (let round = 0; round < DRAIN_MAX_ROUNDS; round++) {
        await page.evaluate(() => window.__erpOffline!.flush());
        const remaining = (
            await page.evaluate(() => window.__erpOffline!.snapshot())
        ).length;
        if (remaining === 0) return;
        await page.waitForTimeout(DRAIN_ROUND_MS);
    }
}

async function goOfflineForApi(page: Page): Promise<void> {
    await page.route(OFFLINE_MUTATION_GLOB, (route) => {
        if (route.request().method() === 'GET') return route.continue();
        return route.abort('internetdisconnected');
    });
}

async function goOnlineForApi(page: Page): Promise<void> {
    await page.unroute(OFFLINE_MUTATION_GLOB);
}

function itemsBody(stocktakeId: number, counted: number) {
    return {
        items: [
            {
                product_id: PRODUCT_ID,
                unit_id: UNIT_ID,
                system_quantity: 10,
                counted_quantity: counted,
            },
        ],
    };
}

test.describe('Antrean offline: sinkronisasi', () => {
    test('1. enqueue saat offline, indikator pending, lalu online: tersinkron tepat sekali', async ({
        page,
        request,
    }) => {
        await gotoApp(page);
        const headers = await authHeaders(page);
        const stocktake = await createDraftStocktake(request, headers);

        await goOfflineForApi(page);
        const { clientMutationId } = await page.evaluate(
            async ({ url, body }) => {
                const record = await window.__erpOffline!.enqueue({
                    method: 'POST',
                    url,
                    body,
                });
                return { clientMutationId: record.clientMutationId };
            },
            {
                url: `/api/inventory-stocktakes/${stocktake.id}/items`,
                body: itemsBody(stocktake.id, 8),
            },
        );
        expect(clientMutationId).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/);

        await page.reload();
        await gotoApp(page);
        await expect
            .poll(() => indicator(page).getAttribute('data-state-sync'))
            .toMatch(/pending|offline/);

        await goOnlineForApi(page);
        await drainQueue(page);

        await expect
            .poll(
                async () =>
                    (await page.evaluate(() => window.__erpOffline!.snapshot()))
                        .length,
                {
                    message: 'antrean harus kosong setelah sinkron',
                },
            )
            .toBe(0);
        await expect(indicator(page)).toHaveCount(0);

        const items = await readItems(request, headers, stocktake.id);
        expect(items, 'tepat satu baris hitungan di server').toHaveLength(1);
        expect(items[0]!.product.id).toBe(PRODUCT_ID);
        expect(Number(items[0]!.counted_quantity)).toBe(8);
    });

    test('2. antrean bertahan setelah reload saat offline, lalu sinkron saat online', async ({
        page,
        request,
    }) => {
        await gotoApp(page);
        const headers = await authHeaders(page);
        const stocktake = await createDraftStocktake(request, headers);

        await goOfflineForApi(page);
        await page.evaluate(
            ({ url, body }) =>
                window.__erpOffline!.enqueue({ method: 'POST', url, body }),
            {
                url: `/api/inventory-stocktakes/${stocktake.id}/items`,
                body: itemsBody(stocktake.id, 5),
            },
        );

        await page.reload();
        await gotoApp(page);

        const surviving = await page.evaluate(() =>
            window.__erpOffline!.snapshot(),
        );
        expect(
            surviving,
            'mutasi harus bertahan di IndexedDB setelah reload',
        ).toHaveLength(1);
        expect(surviving[0]!.status).toBe('pending');

        await goOnlineForApi(page);
        await drainQueue(page);

        await expect
            .poll(
                async () =>
                    (await page.evaluate(() => window.__erpOffline!.snapshot()))
                        .length,
            )
            .toBe(0);
        const items = await readItems(request, headers, stocktake.id);
        expect(items).toHaveLength(1);
        expect(Number(items[0]!.counted_quantity)).toBe(5);
    });

    test('3. konflik versi (stale updated_at) menghasilkan conflict, tidak tersinkron diam-diam', async ({
        page,
        request,
    }) => {
        await gotoApp(page);
        const headers = await authHeaders(page);
        const stocktake = await createDraftStocktake(request, headers);

        // Versi klien lama: sengaja dikirim `expected_updated_at` yang sudah usang.
        const staleVersion = '2001-01-01T00:00:00Z';
        await page.evaluate(
            ({ url, body }) =>
                window.__erpOffline!.enqueue({ method: 'POST', url, body }),
            {
                url: `/api/inventory-stocktakes/${stocktake.id}/items`,
                body: {
                    ...itemsBody(stocktake.id, 3),
                    expected_updated_at: staleVersion,
                },
            },
        );

        await page.evaluate(() => window.__erpOffline!.flush());

        await expect
            .poll(
                async () =>
                    (
                        await page.evaluate(() =>
                            window.__erpOffline!.snapshot(),
                        )
                    )[0]?.status,
            )
            .toBe('conflict');
        const [row] = await page.evaluate(() =>
            window.__erpOffline!.snapshot(),
        );
        expect(row!.lastErrorCode).toBe('stale_record.conflict');

        await expect(indicator(page)).toHaveAttribute(
            'data-state-sync',
            'conflict',
        );
        await indicator(page).click();
        const conflictRow = page.getByTestId('sync-queue-item');
        await expect(conflictRow).toHaveCount(1);
        await expect(conflictRow).toHaveAttribute('data-status', 'conflict');
        await expect(
            conflictRow.getByRole('button', { name: /retry|coba lagi/i }),
        ).toBeVisible();
        await expect(
            conflictRow.getByRole('button', { name: /discard|buang/i }),
        ).toBeVisible();
        const items = await readItems(request, headers, stocktake.id);
        expect(
            items,
            'konflik tidak boleh menulis hitungan ke server',
        ).toHaveLength(0);
    });

    test('4. 5xx berulang: failed/retry terjadwal dengan batas; tidak retry tanpa henti', async ({
        page,
        request,
    }) => {
        await gotoApp(page);
        const headers = await authHeaders(page);
        const stocktake = await createDraftStocktake(request, headers);

        let hits = 0;
        await page.route(
            '**/api/inventory-stocktakes/*/items',
            async (route) => {
                hits += 1;
                await route.fulfill({
                    status: 500,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'server_error' }),
                });
            },
        );

        await page.evaluate(
            ({ url, body }) =>
                window.__erpOffline!.enqueue({ method: 'POST', url, body }),
            {
                url: `/api/inventory-stocktakes/${stocktake.id}/items`,
                body: itemsBody(stocktake.id, 2),
            },
        );

        await page.evaluate(() => window.__erpOffline!.flush());
        await expect
            .poll(
                async () =>
                    (
                        await page.evaluate(() =>
                            window.__erpOffline!.snapshot(),
                        )
                    )[0]?.attempts,
            )
            .toBe(1);
        const [afterFirst] = await page.evaluate(() =>
            window.__erpOffline!.snapshot(),
        );
        expect(afterFirst!.status).toBe('pending');
        expect(hits).toBe(1);

        await page.evaluate(() => window.__erpOffline!.flush());
        expect(hits, 'backoff mencegah retry tanpa henti').toBe(1);

        await page.unroute('**/api/inventory-stocktakes/*/items');
    });

    test('4b. 4xx validasi: failed, tidak diantrekan ulang otomatis; retry manual', async ({
        page,
        request,
    }) => {
        await gotoApp(page);
        const headers = await authHeaders(page);
        const stocktake = await createDraftStocktake(request, headers);

        await page.route('**/api/inventory-stocktakes/*/items', (route) =>
            route.fulfill({
                status: 422,
                contentType: 'application/json',
                body: JSON.stringify({ message: 'validation_failed' }),
            }),
        );

        await page.evaluate(
            ({ url, body }) =>
                window.__erpOffline!.enqueue({ method: 'POST', url, body }),
            {
                url: `/api/inventory-stocktakes/${stocktake.id}/items`,
                body: itemsBody(stocktake.id, 1),
            },
        );
        await page.evaluate(() => window.__erpOffline!.flush());

        await expect
            .poll(
                async () =>
                    (
                        await page.evaluate(() =>
                            window.__erpOffline!.snapshot(),
                        )
                    )[0]?.status,
            )
            .toBe('failed');

        // Setelah failed, flush berikutnya tidak boleh mengirim ulang (tidak ada retry tanpa intervensi).
        let hitsAfterFailed = 0;
        await page.route('**/api/inventory-stocktakes/*/items', (route) => {
            hitsAfterFailed += 1;
            return route.fulfill({
                status: 422,
                contentType: 'application/json',
                body: '{}',
            });
        });
        await page.evaluate(() => window.__erpOffline!.flush());
        expect(hitsAfterFailed).toBe(0);

        await page.unroute('**/api/inventory-stocktakes/*/items');
    });

    test('5. 401 saat replay: auth_required', async () => {
        // Dilewati: `auth_required` belum diimplementasi di PR1-PR3 (#1368-#1370). Tidak ada
        // kontrak galat 401 di replay yang bisa diuji. Aktifkan setelah PR yang menambahkannya.
        test.skip(true, 'auth_required belum diimplementasi di PR1-PR3');
    });
});
