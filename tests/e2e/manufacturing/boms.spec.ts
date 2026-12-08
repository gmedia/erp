import { expect, type Locator, type Page, test } from '@playwright/test';
import { mkdirSync } from 'node:fs';

/**
 * E2E Bill of Materials multi-level & cost roll-up UI (T4B-PR5, #1087).
 *
 * Setiap test MANDIRI: produk dan BOM dibuat lewat API dengan kode unik per test,
 * tidak bergantung pada urutan atau data test lain. URL API memakai `ulid` (Rule 10);
 * dialog Playwright di-scope dengan `getByRole('dialog', { name })`.
 */

const TOKEN_KEY = 'api_token';
const ROUTE = '/manufacturing/boms';

let sequence = 0;

function uniqueSuffix(): string {
    sequence += 1;
    return `${Date.now().toString(36).toUpperCase()}${sequence}`;
}

async function adminToken(page: Page): Promise<string> {
    await page.goto(ROUTE);
    const token = await page.evaluate((key) => localStorage.getItem(key), TOKEN_KEY);
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

interface Ref {
    id: number;
}

interface ProductRef extends Ref {
    code: string;
    name: string;
}

interface BomVersionRef {
    ulid: string;
    version_number: number;
    status: string;
}

interface BomRef {
    ulid: string;
    code: string;
    name: string;
    versions: BomVersionRef[];
}

async function firstId(page: Page, token: string, path: string): Promise<number> {
    const response = await page.request.get(`${path}?per_page=1`, { headers: bearer(token) });
    expect(response.ok(), await response.text()).toBeTruthy();
    const json = (await response.json()) as { data: Ref[] };
    expect(json.data.length, `${path} harus punya data seed`).toBeGreaterThan(0);
    return json.data[0].id;
}

async function createProduct(
    page: Page,
    token: string,
    type: 'finished_good' | 'work_in_progress' | 'raw_material',
    label: string,
    cost: string,
): Promise<ProductRef> {
    const suffix = uniqueSuffix();
    const response = await page.request.post('/api/products', {
        headers: bearer(token),
        data: {
            code: `E2E-BOM-${suffix}`,
            name: `${label} ${suffix}`,
            type,
            product_category_id: await firstId(page, token, '/api/product-categories'),
            unit_id: await firstId(page, token, '/api/units'),
            cost,
            selling_price: '0',
            billing_model: 'one_time',
            status: 'active',
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    const json = (await response.json()) as { data: ProductRef };
    return json.data;
}

interface LineInput {
    raw_material_id: number;
    quantity: string;
    waste_percentage?: string;
}

async function createBom(
    page: Page,
    token: string,
    finished: ProductRef,
    lines: LineInput[],
    extra: Record<string, unknown> = {},
    activate = true,
): Promise<BomRef> {
    const response = await page.request.post('/api/boms', {
        headers: bearer(token),
        data: {
            finished_product_id: finished.id,
            code: `BOM-${finished.code}`,
            name: `BOM ${finished.name}`,
            lines,
            ...extra,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    const bom = ((await response.json()) as { data: BomRef }).data;

    if (activate) {
        const activated = await page.request.post(
            `/api/boms/${bom.ulid}/versions/${bom.versions[0].ulid}/activate`,
            { headers: bearer(token) },
        );
        expect(activated.ok(), await activated.text()).toBeTruthy();
    }

    return bom;
}

async function fetchBom(page: Page, token: string, ulid: string): Promise<BomRef> {
    const response = await page.request.get(`/api/boms/${ulid}`, { headers: bearer(token) });
    expect(response.ok(), await response.text()).toBeTruthy();
    return ((await response.json()) as { data: BomRef }).data;
}

async function searchBom(page: Page, code: string): Promise<void> {
    await page.goto(ROUTE);
    const search = page.getByPlaceholder('Cari kode atau nama BOM...');
    await expect(search).toBeVisible();
    await search.fill(code);
    await search.press('Enter');
}

async function openRowAction(page: Page, code: string, item: 'View' | 'Edit'): Promise<void> {
    await searchBom(page, code);
    const row = page.getByRole('row').filter({ hasText: code });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: item }).click();
}

async function pickAsyncOption(
    page: Page,
    combobox: Locator,
    search: string,
): Promise<void> {
    await combobox.click();
    const popoverId = await combobox.getAttribute('aria-controls');
    const popover = popoverId
        ? page.locator(`[id="${popoverId}"]`)
        : page
              .locator('[data-slot="popover-content"][data-state="open"]')
              .last();
    await expect(popover).toBeVisible();
    await popover.getByPlaceholder('Search...').fill(search);
    await popover
        .getByRole('button', { name: new RegExp(search) })
        .first()
        .click();
    await expect(popover).toBeHidden();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    );
    expect(overflow, 'halaman tidak boleh geser horizontal').toBeLessThanOrEqual(0);
}

test.describe('Manufacturing — Bill of Materials', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    });

    test('membuat BOM dengan baris komponen dan persen waste lewat dialog', async ({ page }) => {
        const token = await adminToken(page);
        const finished = await createProduct(page, token, 'finished_good', 'Meja Kerja', '0');
        const wood = await createProduct(page, token, 'raw_material', 'Papan Kayu', '1000');
        const screws = await createProduct(page, token, 'raw_material', 'Sekrup', '50');
        const bomCode = `BOM-UI-${uniqueSuffix()}`;

        await page.goto(ROUTE);
        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', { name: 'Buat Bill of Materials' });
        await expect(dialog).toBeVisible();

        await pickAsyncOption(page, dialog.getByRole('combobox', { name: 'Produk Jadi' }), finished.code);
        await dialog.getByLabel('Kode BOM').fill(bomCode);
        await dialog.getByLabel('Nama BOM').fill(`Resep ${finished.name}`);
        await dialog.getByLabel('Ukuran Batch Standar').fill('10');
        await dialog.getByLabel('Biaya Overhead Standar').fill('5000');

        // Baris pertama sudah tersedia; tambah baris kedua.
        await dialog.getByRole('button', { name: 'Tambah Komponen' }).click();
        const rows = dialog.getByTestId('bom-line-row');
        await expect(rows).toHaveCount(2);

        await pickAsyncOption(page, rows.nth(0).getByRole('combobox', { name: 'Bahan Baku' }), wood.code);
        await rows.nth(0).getByLabel('Kuantitas').fill('2');
        await rows.nth(0).getByLabel('Susut (%)').fill('5');

        await pickAsyncOption(page, rows.nth(1).getByRole('combobox', { name: 'Bahan Baku' }), screws.code);
        await rows.nth(1).getByLabel('Kuantitas').fill('8');
        await rows.nth(1).getByLabel('Susut (%)').fill('10');

        const saved = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/api/boms',
        );
        await dialog.getByRole('button', { name: 'Buat', exact: true }).click();
        expect((await saved).status()).toBe(201);
        await expect(dialog).toBeHidden();

        await searchBom(page, bomCode);
        await expect(page.getByRole('row').filter({ hasText: bomCode })).toBeVisible();

        const list = await page.request.get(`/api/boms?search=${bomCode}`, { headers: bearer(token) });
        const bom = ((await list.json()) as { data: BomRef[] }).data[0];
        const detail = await fetchBom(page, token, bom.ulid);
        expect(detail.versions).toHaveLength(1);
        expect(detail.versions[0].status).toBe('draft');
        const lines = (detail.versions[0] as unknown as {
            lines: { quantity: string; waste_percentage: string }[];
        }).lines;
        expect(lines.map((line) => Number(line.waste_percentage)).sort((a, b) => a - b)).toEqual([5, 10]);
    });

    test('ledakan multi-level dan roll-up biaya tampil di dialog', async ({ page }) => {
        const token = await adminToken(page);
        const finished = await createProduct(page, token, 'finished_good', 'Lemari', '0');
        const subAssembly = await createProduct(page, token, 'work_in_progress', 'Rangka', '0');
        const raw = await createProduct(page, token, 'raw_material', 'Besi Hollow', '1500');
        const paint = await createProduct(page, token, 'raw_material', 'Cat', '200');

        // Sub-assembly: 1 Rangka = 3 Besi (waste 10%) → 3,3 per rangka.
        await createBom(page, token, subAssembly, [
            { raw_material_id: raw.id, quantity: '3', waste_percentage: '10' },
        ]);
        // Finished: batch 10, overhead 1000, 2 Rangka + 1 Cat per batch.
        const bom = await createBom(
            page,
            token,
            finished,
            [
                { raw_material_id: subAssembly.id, quantity: '2' },
                { raw_material_id: paint.id, quantity: '1' },
            ],
            { standard_batch_size: '10', standard_overhead_cost: '1000' },
        );

        await openRowAction(page, bom.code, 'View');
        const dialog = page.getByRole('dialog', { name: new RegExp(bom.code) });
        await expect(dialog).toBeVisible();

        const quantity = dialog.getByLabel('Kuantitas Target');
        await quantity.fill('20');

        const summary = dialog.getByTestId('bom-cost-summary');
        await expect(summary).toContainText('20 ÷ 10');

        const tree = dialog.getByTestId('bom-explode-tree');
        const rows = tree.getByTestId('bom-tree-row');
        await expect(rows).toHaveCount(3);
        await expect(rows.nth(0)).toHaveAttribute('data-level', '1');
        await expect(rows.nth(1)).toHaveAttribute('data-level', '2');
        await expect(rows.nth(0)).toContainText(subAssembly.name);
        await expect(rows.nth(1)).toContainText(raw.name);
        await expect(rows.nth(1)).toContainText('13,2');
        await expect(rows.nth(2)).toContainText(paint.name);

        // Material: 13,2 × 1500 = 19.800 + 2 × 200 = 400 → 20.200; overhead 1000 × 20 ÷ 10 = 2.000 → 22.200.
        await expect(summary).toContainText(/20\.200/);
        await expect(summary).toContainText(/2\.000/);
        await expect(summary).toContainText(/22\.200/);
        await expect(summary).toContainText('Total Biaya Keseluruhan');
    });

    test('mengklon, mengaktifkan, dan mengarsipkan versi', async ({ page }) => {
        const token = await adminToken(page);
        const finished = await createProduct(page, token, 'finished_good', 'Rak Buku', '0');
        const raw = await createProduct(page, token, 'raw_material', 'Triplek', '700');
        const bom = await createBom(page, token, finished, [{ raw_material_id: raw.id, quantity: '4' }]);

        await openRowAction(page, bom.code, 'View');
        const dialog = page.getByRole('dialog', { name: new RegExp(bom.code) });
        await expect(dialog).toBeVisible();

        // Klon v1 → draf v2.
        await dialog.getByRole('button', { name: 'Klon Versi' }).click();
        await expect.poll(async () => (await fetchBom(page, token, bom.ulid)).versions.length).toBe(2);

        const versionSelect = dialog.getByRole('combobox', { name: 'Versi' });
        await versionSelect.click();
        await page.getByRole('option', { name: /v2/ }).click();

        // Aktifkan v2 lewat konfirmasi.
        await dialog.getByRole('button', { name: 'Aktifkan Versi' }).click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toContainText('Aktifkan versi 2');
        await confirm.getByRole('button', { name: 'Aktifkan Versi' }).click();
        await expect(confirm).toBeHidden();

        await expect
            .poll(async () => {
                const versions = (await fetchBom(page, token, bom.ulid)).versions;
                return versions
                    .map((version) => `${version.version_number}:${version.status}`)
                    .sort()
                    .join(',');
            })
            .toBe('1:archived,2:active');

        // Arsipkan v2 (versi aktif).
        await dialog.getByRole('button', { name: 'Arsipkan Versi' }).click();
        const archiveConfirm = page.getByRole('alertdialog');
        await expect(archiveConfirm).toContainText('Arsipkan versi 2');
        await archiveConfirm.getByRole('button', { name: 'Arsipkan Versi' }).click();
        await expect(archiveConfirm).toBeHidden();

        await expect
            .poll(async () => {
                const versions = (await fetchBom(page, token, bom.ulid)).versions;
                return versions.every((version) => version.status === 'archived');
            })
            .toBe(true);
    });

    test('siklus komponen ditolak API dan galat tampil inline di dialog', async ({ page }) => {
        const token = await adminToken(page);
        const productA = await createProduct(page, token, 'finished_good', 'Produk Siklus A', '0');
        const productB = await createProduct(page, token, 'work_in_progress', 'Produk Siklus B', '0');
        const raw = await createProduct(page, token, 'raw_material', 'Bahan Siklus', '100');

        // B memakai bahan baku; A memakai B. Mengubah B agar memakai A membentuk siklus.
        const bomB = await createBom(page, token, productB, [{ raw_material_id: raw.id, quantity: '1' }], {}, false);
        await createBom(page, token, productA, [{ raw_material_id: productB.id, quantity: '1' }], {}, false);

        await openRowAction(page, bomB.code, 'Edit');
        const dialog = page.getByRole('dialog', { name: 'Ubah Bill of Materials' });
        await expect(dialog).toBeVisible();

        const row = dialog.getByTestId('bom-line-row').first();
        await pickAsyncOption(page, row.getByRole('combobox', { name: 'Bahan Baku' }), productA.code);
        await dialog.getByRole('button', { name: 'Perbarui' }).click();

        const banner = dialog.getByTestId('bom-form-error');
        await expect(banner).toBeVisible();
        await expect(banner).not.toContainText('manufacturing.bom_cycle_detected');
        await expect(banner).not.toBeEmpty();
        await expect(dialog).toBeVisible();
    });

    test('mengubah header BOM aktif tanpa versi draft tersimpan (header-only)', async ({ page }) => {
        const token = await adminToken(page);
        const finished = await createProduct(page, token, 'finished_good', 'Rak Header', '0');
        const raw = await createProduct(page, token, 'raw_material', 'Bahan Header', '100');
        const created = await createBom(page, token, finished, [{ raw_material_id: raw.id, quantity: '2' }]);
        const bom = await fetchBom(page, token, created.ulid);
        expect(bom.versions.map((version) => version.status)).toEqual(['active']);

        await openRowAction(page, bom.code, 'Edit');
        const dialog = page.getByRole('dialog', { name: 'Ubah Bill of Materials' });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId('bom-line-row')).toHaveCount(0);

        const newName = `BOM Header Baru ${uniqueSuffix()}`;
        await dialog.getByLabel('Nama BOM').fill(newName);

        const saved = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === `/api/boms/${bom.ulid}` &&
                response.request().method() === 'PUT',
        );
        await dialog.getByRole('button', { name: 'Perbarui' }).click();
        expect((await saved).status()).toBe(200);
        await expect(dialog).toBeHidden();

        const detail = await fetchBom(page, token, bom.ulid);
        expect(detail.name).toBe(newName);
        expect(detail.versions).toHaveLength(bom.versions.length);
    });

    test('paritas bahasa Indonesia: judul, KPI, kolom, dan tidak ada kunci mentah', async ({ page }) => {
        const token = await adminToken(page);
        const finished = await createProduct(page, token, 'finished_good', 'Kursi', '0');
        const raw = await createProduct(page, token, 'raw_material', 'Busa', '300');
        const bom = await createBom(page, token, finished, [{ raw_material_id: raw.id, quantity: '2' }]);

        await searchBom(page, bom.code);

        await expect(page.getByRole('heading', { name: 'Bill of Materials (BOM)', level: 1 })).toBeVisible();
        const kpis = page.getByTestId('bom-summary-cards');
        await expect(kpis).toContainText('Total BOM');
        await expect(kpis).toContainText('Versi Aktif');
        await expect(kpis).toContainText('Versi Draf');
        await expect(kpis).toContainText('Rata-rata Komponen');

        const row = page.getByRole('row').filter({ hasText: bom.code });
        await expect(row).toBeVisible();
        await expect(page.getByRole('columnheader', { name: /Produk Jadi/ })).toBeVisible();
        await expect(row).toContainText('Aktif');

        await expect(page.locator('body')).not.toContainText(/page\.boms\.|validation\.bom\./);
    });

    test.describe('tampilan mobile 390x844', () => {
        test.use({ viewport: { width: 390, height: 844 } });

        test('kartu BOM dan dialog ledakan tanpa overflow horizontal', async ({ page }) => {
            const token = await adminToken(page);
            const finished = await createProduct(page, token, 'finished_good', 'Pintu', '0');
            const raw = await createProduct(page, token, 'raw_material', 'Kayu Jati', '2500');
            const bom = await createBom(page, token, finished, [
                { raw_material_id: raw.id, quantity: '3', waste_percentage: '5' },
            ]);

            await searchBom(page, bom.code);

            const cards = page.getByTestId('mobile-card-list');
            await expect(cards).toBeVisible();
            await expect(cards.getByText(bom.code).first()).toBeVisible();
            await expect(page.getByTestId('bom-summary-cards')).toBeVisible();
            await expectNoHorizontalOverflow(page);

            await cards.getByTestId('mobile-card').filter({ hasText: bom.code }).getByRole('button', { name: 'Aksi' }).click();
            await page.getByRole('menuitem', { name: 'View' }).click();

            const dialog = page.getByRole('dialog', { name: new RegExp(bom.code) });
            await expect(dialog.getByTestId('bom-tree-row')).toHaveCount(1);
            await expect(dialog.getByTestId('bom-cost-summary')).toBeVisible();
            await expectNoHorizontalOverflow(page);
        });
    });
});

/**
 * Bukti visual (#1087): hanya berjalan bila `BOM_SHOTS_DIR` diset, mis.
 * `BOM_SHOTS_DIR=/tmp/shots-1087 bash scripts/e2e-full.sh tests/e2e/manufacturing`.
 * Mengambil 4 PNG (locale id, tanpa galat console/halaman).
 */
test.describe('Manufacturing — bukti visual BOM', () => {
    const shotsDir = process.env.BOM_SHOTS_DIR;
    test.skip(!shotsDir, 'BOM_SHOTS_DIR tidak diset');

    async function seedForShots(page: Page): Promise<string> {
        const token = await adminToken(page);
        const finished = await createProduct(page, token, 'finished_good', 'Lemari Pakaian', '0');
        const subAssembly = await createProduct(page, token, 'work_in_progress', 'Rangka Lemari', '0');
        const raw = await createProduct(page, token, 'raw_material', 'Besi Hollow', '1500');
        const board = await createProduct(page, token, 'raw_material', 'Papan MDF', '85000');
        const paint = await createProduct(page, token, 'raw_material', 'Cat Duco', '120000');

        await createBom(page, token, subAssembly, [
            { raw_material_id: raw.id, quantity: '3', waste_percentage: '10' },
            { raw_material_id: board.id, quantity: '0.5', waste_percentage: '5' },
        ]);
        const bom = await createBom(
            page,
            token,
            finished,
            [
                { raw_material_id: subAssembly.id, quantity: '2' },
                { raw_material_id: board.id, quantity: '1.5', waste_percentage: '8' },
                { raw_material_id: paint.id, quantity: '0.25', waste_percentage: '3' },
            ],
            { standard_batch_size: '10', standard_overhead_cost: '250000' },
        );
        // Draf tambahan agar KPI dan status beragam.
        const extra = await createProduct(page, token, 'finished_good', 'Meja Makan', '0');
        await createBom(page, token, extra, [{ raw_material_id: board.id, quantity: '4' }], {}, false);

        return bom.code;
    }

    function trackErrors(page: Page): string[] {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
        page.on('console', (message) => {
            if (message.type() === 'error') errors.push(`console: ${message.text()}`);
        });
        return errors;
    }

    test.beforeEach(async ({ page }) => {
        mkdirSync(shotsDir as string, { recursive: true });
        await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    });

    test('index desktop terang dan gelap + dialog ledakan', async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        const errors = trackErrors(page);
        const code = await seedForShots(page);

        await page.addInitScript(() => localStorage.setItem('appearance', 'light'));
        await page.goto(ROUTE);
        await expect(page.getByRole('row').filter({ hasText: code })).toBeVisible();
        await expect(page.getByTestId('bom-summary-cards')).toBeVisible();
        await page.screenshot({ path: `${shotsDir}/boms-index-desktop-light.png` });

        await page.addInitScript(() => localStorage.setItem('appearance', 'dark'));
        await page.reload();
        await expect(page.getByRole('row').filter({ hasText: code })).toBeVisible();
        await expect(page.locator('html')).toHaveClass(/dark/);
        await page.screenshot({ path: `${shotsDir}/boms-index-desktop-dark.png` });

        await page.addInitScript(() => localStorage.setItem('appearance', 'light'));
        await openRowAction(page, code, 'View');
        const dialog = page.getByRole('dialog', { name: new RegExp(code) });
        await dialog.getByLabel('Kuantitas Target').fill('20');
        // Tunggu hasil hitung ulang (debounce) untuk target 20 sebelum mengambil gambar.
        await expect(dialog.getByTestId('bom-cost-summary')).toContainText('20 ÷ 10');
        await expect(dialog.getByTestId('bom-tree-row')).toHaveCount(5);
        await page.screenshot({ path: `${shotsDir}/boms-explode-drawer-light.png` });

        expect(errors, errors.join('\n')).toEqual([]);
    });

    test('index mobile terang', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const errors = trackErrors(page);
        const code = await seedForShots(page);

        await page.addInitScript(() => localStorage.setItem('appearance', 'light'));
        await searchBom(page, code);
        await expect(page.getByTestId('mobile-card-list')).toBeVisible();
        await expect(page.getByTestId('mobile-card-list').getByText(code).first()).toBeVisible();
        await page.screenshot({ path: `${shotsDir}/boms-index-mobile-light.png` });

        expect(errors, errors.join('\n')).toEqual([]);
    });
});
