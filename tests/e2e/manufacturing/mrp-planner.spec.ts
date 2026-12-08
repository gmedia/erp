import { expect, type Locator, type Page, test } from '@playwright/test';

/**
 * E2E Perencana MRP (T4B-PR7, #1114).
 *
 * Setiap test MANDIRI: gudang, produk, BOM aktif, dan titik pemesanan ulang dibuat lewat API dengan kode
 * unik per test; cabang diambil dari data (tanpa hardcode nama cabang). URL API memakai `ulid` (Rule 10)
 * dan dialog Playwright di-scope dengan `{ name }`.
 *
 * Skenario dunia: produk jadi ber-BOM aktif (1 jadi = 2 bahan) dengan stok minimum 5 dan bahan baku dengan
 * stok minimum 3, keduanya tanpa stok. Kekurangan: produk jadi 5 (Produksi), bahan 3 + 5 x 2 = 13 (Beli).
 */

const TOKEN_KEY = 'api_token';
const ROUTE = '/manufacturing/mrp';

let sequence = 0;

function uniqueSuffix(): string {
    sequence += 1;
    return `${Date.now().toString(36).toUpperCase()}${sequence}`;
}

/** Tanggal lokal `yyyy-MM-dd` (bukan UTC) agar sama dengan nilai bawaan pemilih tanggal di UI. */
function localDateInput(offsetDays: number): string {
    const date = new Date();
    date.setDate(date.getDate() + offsetDays);
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');

    return `${date.getFullYear()}-${month}-${day}`;
}

function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

async function adminToken(page: Page): Promise<string> {
    await page.goto(ROUTE);
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

interface ProductRef {
    id: number;
    code: string;
    name: string;
}

interface WarehouseRef {
    id: number;
    code: string;
    name: string;
    branch_id: number;
}

interface MrpLine {
    product: { code: string };
    net_shortage_qty: string;
    recommended_action: string;
    generated_purchase_request: { pr_number: string; status: string } | null;
    generated_production_order: {
        ulid: string;
        order_number: string;
        status: string;
    } | null;
}

interface MrpRunRef {
    ulid: string;
    run_number: string;
    lines: MrpLine[];
}

async function firstId(
    page: Page,
    token: string,
    path: string,
): Promise<number> {
    const response = await page.request.get(`${path}?per_page=1`, {
        headers: bearer(token),
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    const json = (await response.json()) as { data: { id: number }[] };
    expect(json.data.length, `${path} harus punya data seed`).toBeGreaterThan(
        0,
    );
    return json.data[0].id;
}

async function createProduct(
    page: Page,
    token: string,
    type: 'finished_good' | 'raw_material',
    label: string,
    cost: string,
): Promise<ProductRef> {
    const suffix = uniqueSuffix();
    const response = await page.request.post('/api/products', {
        headers: bearer(token),
        data: {
            code: `E2E-MRP-${suffix}`,
            name: `${label} ${suffix}`,
            type,
            product_category_id: await firstId(
                page,
                token,
                '/api/product-categories',
            ),
            unit_id: await firstId(page, token, '/api/units'),
            cost,
            selling_price: '0',
            billing_model: 'one_time',
            status: 'active',
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: ProductRef }).data;
}

async function createWarehouse(
    page: Page,
    token: string,
): Promise<WarehouseRef> {
    const suffix = uniqueSuffix();
    const response = await page.request.post('/api/warehouses', {
        headers: bearer(token),
        data: {
            branch_id: await firstId(page, token, '/api/branches'),
            code: `WH-${suffix}`,
            name: `Gudang Perencanaan ${suffix}`,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: WarehouseRef }).data;
}

async function createReorderPoint(
    page: Page,
    token: string,
    warehouse: WarehouseRef,
    product: ProductRef,
    minQty: string,
): Promise<void> {
    const response = await page.request.post('/api/warehouse-reorder-points', {
        headers: bearer(token),
        data: {
            warehouse_id: warehouse.id,
            product_id: product.id,
            min_qty: minQty,
            reorder_qty: '10',
            lead_time_days: 3,
            is_active: true,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
}

interface World {
    token: string;
    finished: ProductRef;
    material: ProductRef;
    warehouse: WarehouseRef;
}

async function createWorld(page: Page): Promise<World> {
    const token = await adminToken(page);
    const finished = await createProduct(
        page,
        token,
        'finished_good',
        'Lemari Arsip',
        '0',
    );
    const material = await createProduct(
        page,
        token,
        'raw_material',
        'Pelat Baja',
        '150000',
    );
    const warehouse = await createWarehouse(page, token);

    const created = await page.request.post('/api/boms', {
        headers: bearer(token),
        data: {
            finished_product_id: finished.id,
            code: `BOM-${finished.code}`,
            name: `Resep ${finished.name}`,
            standard_batch_size: '1',
            standard_overhead_cost: '0',
            branch_id: warehouse.branch_id,
            lines: [
                {
                    raw_material_id: material.id,
                    quantity: '2',
                    waste_percentage: '0',
                },
            ],
        },
    });
    expect(created.status(), await created.text()).toBe(201);
    const bom = (
        (await created.json()) as {
            data: { ulid: string; versions: { ulid: string }[] };
        }
    ).data;
    const activated = await page.request.post(
        `/api/boms/${bom.ulid}/versions/${bom.versions[0].ulid}/activate`,
        { headers: bearer(token) },
    );
    expect(activated.ok(), await activated.text()).toBeTruthy();

    await createReorderPoint(page, token, warehouse, finished, '5');
    await createReorderPoint(page, token, warehouse, material, '3');

    return { token, finished, material, warehouse };
}

async function runMrpViaApi(page: Page, world: World): Promise<MrpRunRef> {
    const created = await page.request.post('/api/mrp-runs', {
        headers: bearer(world.token),
        data: {
            horizon_date: localDateInput(30),
            warehouse_id: world.warehouse.id,
        },
    });
    expect(created.status(), await created.text()).toBe(201);
    const run = ((await created.json()) as { data: MrpRunRef }).data;
    return fetchRun(page, world.token, run.ulid);
}

async function fetchRun(
    page: Page,
    token: string,
    ulid: string,
): Promise<MrpRunRef> {
    const response = await page.request.get(`/api/mrp-runs/${ulid}`, {
        headers: bearer(token),
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    return ((await response.json()) as { data: MrpRunRef }).data;
}

function lineFor(run: MrpRunRef, product: ProductRef): MrpLine {
    const line = run.lines.find((item) => item.product.code === product.code);
    expect(line, `baris MRP untuk ${product.code}`).toBeDefined();
    return line as MrpLine;
}

async function pickAsyncOption(
    page: Page,
    combobox: Locator,
    search: string,
): Promise<void> {
    await combobox.click();
    await page.getByPlaceholder('Search...').fill(search);
    await page
        .getByRole('button', { name: new RegExp(search) })
        .first()
        .click();
    await expect(page.getByPlaceholder('Search...')).toHaveCount(0);
}

async function selectRun(page: Page, runNumber: string): Promise<void> {
    await page.getByTestId('mrp-run-selector').click();
    await page.getByRole('option', { name: new RegExp(runNumber) }).click();
}

function rowFor(page: Page, product: ProductRef): Locator {
    return page.getByRole('row').filter({ hasText: product.code });
}

test.describe('Manufacturing — Perencana MRP', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test('menjalankan MRP lewat dialog dan menampilkan drill-down kekurangan', async ({
        page,
    }) => {
        const world = await createWorld(page);

        await page.goto(ROUTE);
        await page.getByRole('button', { name: 'Jalankan MRP' }).click();

        const dialog = page.getByRole('dialog', { name: 'Jalankan MRP' });
        await expect(dialog).toBeVisible();
        await pickAsyncOption(
            page,
            dialog.getByRole('combobox', { name: /Gudang/ }),
            world.warehouse.code,
        );

        const saved = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/api/mrp-runs',
        );
        await dialog
            .getByRole('button', { name: 'Hitung', exact: true })
            .click();
        const response = await saved;
        expect(response.status(), await response.text()).toBe(201);
        await expect(dialog).toBeHidden();

        const created = ((await response.json()) as { data: MrpRunRef }).data;
        const run = await fetchRun(page, world.token, created.ulid);

        // Kontrak data: produk jadi kurang 5 (Produksi), bahan kurang 3 + 5 x 2 = 13 (Beli).
        expect(lineFor(run, world.finished).net_shortage_qty).toBe('5.0000');
        expect(lineFor(run, world.finished).recommended_action).toBe(
            'production_order',
        );
        expect(lineFor(run, world.material).net_shortage_qty).toBe('13.0000');
        expect(lineFor(run, world.material).recommended_action).toBe(
            'purchase_request',
        );

        await selectRun(page, run.run_number);
        await expect(page.getByTestId('mrp-run-meta')).toBeVisible();
        await expect(page.getByTestId('mrp-summary-cards')).toBeVisible();

        const finishedRow = rowFor(page, world.finished);
        await expect(finishedRow).toBeVisible();
        await expect(finishedRow).toContainText('Produksi');
        await expect(finishedRow).toContainText(world.warehouse.name);

        const materialRow = rowFor(page, world.material);
        await expect(materialRow).toBeVisible();
        await expect(materialRow).toContainText('Beli');
        await expect(materialRow).toContainText('13');
    });

    test('filter tipe rekomendasi dan pencarian menyaring baris drill-down', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const run = await runMrpViaApi(page, world);

        await page.goto(ROUTE);
        await selectRun(page, run.run_number);
        await expect(rowFor(page, world.finished)).toBeVisible();
        await expect(rowFor(page, world.material)).toBeVisible();

        const search = page.getByPlaceholder('Cari produk atau gudang...');
        await search.fill(world.material.code);
        await search.press('Enter');

        await expect(rowFor(page, world.material)).toBeVisible();
        await expect(rowFor(page, world.finished)).toHaveCount(0);
    });

    test('membuat draf PR dan Perintah Produksi dengan satu klik setelah konfirmasi', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const run = await runMrpViaApi(page, world);

        await page.goto(ROUTE);
        await selectRun(page, run.run_number);
        await expect(rowFor(page, world.finished)).toBeVisible();

        await page.getByRole('button', { name: 'Buat Draf' }).click();
        const alert = page.getByRole('alertdialog', {
            name: new RegExp(`Buat draf dari ${run.run_number}`),
        });
        await expect(alert).toBeVisible();

        const generated = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/mrp-runs/${run.ulid}/generate`,
        );
        await alert
            .getByRole('button', { name: 'Buat Draf', exact: true })
            .click();
        const response = await generated;
        expect(response.status(), await response.text()).toBe(200);
        await expect(alert).toBeHidden();

        const after = await fetchRun(page, world.token, run.ulid);
        const request = lineFor(
            after,
            world.material,
        ).generated_purchase_request;
        const order = lineFor(after, world.finished).generated_production_order;
        expect(request?.status).toBe('draft');
        expect(order?.status).toBe('draft');

        const drafts = page.getByTestId('mrp-generated-drafts');
        await expect(drafts).toBeVisible();
        await expect(drafts).toContainText(request?.pr_number ?? 'PR-');
        await expect(drafts).toContainText(order?.order_number ?? 'PRD-');

        // Tautan memakai nomor dokumen (pencarian), bukan id numerik.
        await expect(
            drafts.getByRole('link', { name: request?.pr_number }),
        ).toHaveAttribute(
            'href',
            `/purchase-requests?search=${encodeURIComponent(request?.pr_number ?? '')}`,
        );
        await expect(
            drafts.getByRole('link', { name: order?.order_number }),
        ).toHaveAttribute(
            'href',
            `/manufacturing/production-orders?search=${encodeURIComponent(order?.order_number ?? '')}`,
        );

        // Draf produksi benar-benar ada dan dapat dibaca lewat ULID.
        const detail = await page.request.get(
            `/api/production-orders/${order?.ulid}`,
            { headers: bearer(world.token) },
        );
        expect(detail.ok(), await detail.text()).toBeTruthy();

        // Semua baris sudah punya draf, jadi tombol tidak aktif lagi.
        await expect(
            page.getByRole('button', { name: 'Buat Draf' }),
        ).toBeDisabled();
    });

    test.describe('tampilan mobile 390x844', () => {
        test.use({ viewport: { width: 390, height: 844 } });

        test('kartu MRP tanpa overflow horizontal dan alur hitung lalu buat draf', async ({
            page,
        }) => {
            const world = await createWorld(page);
            const run = await runMrpViaApi(page, world);

            await page.goto(ROUTE);
            await selectRun(page, run.run_number);

            const cards = page.getByTestId('mobile-card-list');
            await expect(cards).toBeVisible();
            await expect(
                cards.getByText(world.finished.code).first(),
            ).toBeVisible();
            await expect(
                cards.getByText(world.material.code).first(),
            ).toBeVisible();
            await expect(page.getByTestId('mrp-summary-cards')).toBeVisible();

            const overflow = await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            );
            expect(
                overflow,
                'halaman tidak boleh geser horizontal',
            ).toBeLessThanOrEqual(0);

            await page.getByRole('button', { name: 'Buat Draf' }).click();
            const alert = page.getByRole('alertdialog', {
                name: new RegExp(`Buat draf dari ${run.run_number}`),
            });
            await expect(alert).toBeVisible();
            const generated = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname ===
                        `/api/mrp-runs/${run.ulid}/generate`,
            );
            await alert
                .getByRole('button', { name: 'Buat Draf', exact: true })
                .click();
            expect((await generated).status()).toBe(200);
            await expect(alert).toBeHidden();
            await expect(
                page.getByTestId('mrp-generated-drafts'),
            ).toBeVisible();
        });
    });

    test('galat memuat riwayat MRP menampilkan peringatan, bukan nol diam-diam', async ({
        page,
    }) => {
        await page.route(/\/api\/mrp-runs(\?.*)?$/, (route) =>
            route.fulfill({
                status: 500,
                contentType: 'application/json',
                body: JSON.stringify({ message: 'Server Error' }),
            }),
        );

        await page.goto(ROUTE);

        // QueryClient bawaan mengulang 3x dengan backoff sebelum isError menjadi true.
        const error = page.getByTestId('mrp-history-error');
        await expect(error).toBeVisible({ timeout: 20_000 });
        await expect(error).toContainText('Gagal memuat riwayat MRP');
        await expect(page.getByTestId('mrp-summary-cards')).toHaveCount(0);
    });
});
