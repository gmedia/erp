import { expect, type Locator, type Page, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { DEFAULT_E2E_PASSWORD, E2E_DELEGATE_EMAIL, login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * E2E Production Orders — eksekusi & selisih biaya UI (T4B-PR6, #1106).
 *
 * Setiap test MANDIRI: produk, BOM, gudang, dan stok dibuat lewat API dengan kode unik per test,
 * cabang diambil dari gudang yang dibuat (tanpa hardcode nama cabang). URL API memakai `ulid`
 * (Rule 10); dialog Playwright di-scope dengan `getByRole('dialog', { name })`. Rilis memakai
 * pengguna kedua karena pembuat/pengaju tidak boleh merilis ordernya sendiri (SoD).
 */

const TOKEN_KEY = 'api_token';
const ROUTE = '/manufacturing/production-orders';

let sequence = 0;

/** Tanggal lokal `YYYY-MM-DD` (sama dengan `todayIso()` UI) agar tidak bergeser lewat UTC di dekat tengah malam. */
function todayIso(): string {
    const now = new Date();
    const month = String(now.getMonth() + 1).padStart(2, '0');
    const day = String(now.getDate()).padStart(2, '0');

    return `${now.getFullYear()}-${month}-${day}`;
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

function extractJson<T>(raw: string): T {
    const line = raw
        .split('\n')
        .map((entry) => entry.trim())
        .filter((entry) => entry.startsWith('{'))
        .pop();
    if (!line) {
        throw new Error(`Fixture tidak mencetak JSON: ${raw.slice(0, 500)}`);
    }

    return JSON.parse(line) as T;
}

function uniqueSuffix(): string {
    sequence += 1;
    return `${Date.now().toString(36).toUpperCase()}${sequence}`;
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

async function secondUserToken(page: Page): Promise<string> {
    const response = await page.context().request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email: E2E_DELEGATE_EMAIL, password: DEFAULT_E2E_PASSWORD },
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    return ((await response.json()) as { token: string }).token;
}

interface Ref {
    id: number;
}

interface ProductRef extends Ref {
    code: string;
    name: string;
}

interface WarehouseRef extends Ref {
    code: string;
    name: string;
    branch_id: number;
}

interface OrderRef {
    ulid: string;
    order_number: string;
    status: string;
    material_cost: string;
    overhead_cost: string;
    total_cost: string;
    variance_cost: string;
    wip_journal: { entry_number: string } | null;
    completion_journal: { entry_number: string } | null;
    items: {
        id: number;
        quantity_used: string;
        product_lot: { lot_number: string } | null;
    }[];
}

interface LotRef {
    id: number;
    lot_number: string;
}

interface LotFixture {
    active: LotRef;
    quarantine: LotRef;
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
    const json = (await response.json()) as { data: Ref[] };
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
            code: `E2E-PO-${suffix}`,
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
    label: string,
): Promise<WarehouseRef> {
    const suffix = uniqueSuffix();
    const response = await page.request.post('/api/warehouses', {
        headers: bearer(token),
        data: {
            branch_id: await firstId(page, token, '/api/branches'),
            code: `WH-${suffix}`,
            name: `${label} ${suffix}`,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: WarehouseRef }).data;
}

/** Saldo awal stok lewat penyesuaian stok yang langsung disetujui. */
async function seedStock(
    page: Page,
    token: string,
    warehouse: WarehouseRef,
    product: ProductRef,
    quantity: string,
    unitCost: string,
): Promise<void> {
    const response = await page.request.post('/api/stock-adjustments', {
        headers: bearer(token),
        data: {
            warehouse_id: warehouse.id,
            adjustment_date: todayIso(),
            adjustment_type: 'initial_stock',
            status: 'approved',
            items: [
                {
                    product_id: product.id,
                    unit_id: await firstId(page, token, '/api/units'),
                    quantity_adjusted: quantity,
                    unit_cost: unitCost,
                },
            ],
        },
    });
    expect(response.status(), await response.text()).toBe(201);
}

interface World {
    token: string;
    finished: ProductRef;
    material: ProductRef;
    source: WarehouseRef;
    target: WarehouseRef;
    bomCode: string;
    lots: LotFixture | null;
}

/**
 * Ubah bahan baku menjadi ber-lot (`tracking_mode = lot`) lalu buat satu lot aktif dan satu lot karantina
 * berstok di gudang sumber. Lot dibuat lewat tinker karena API produk tidak menerima `tracking_mode`.
 */
function trackMaterialByLot(
    material: ProductRef,
    source: WarehouseRef,
    suffix: string,
): LotFixture {
    const php = [
        `$product = \\App\\Models\\Product::findOrFail(${material.id});`,
        `$product->forceFill(['tracking_mode' => 'lot', 'picking_strategy' => 'fifo'])->save();`,
        `$warehouse = \\App\\Models\\Warehouse::with('branch')->findOrFail(${source.id});`,
        `$make = fn (string $number, string $status) => \\App\\Models\\ProductLot::create([`,
        `    'branch_id' => $warehouse->branch_id, 'company_id' => $warehouse->branch?->company_id,`,
        `    'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'lot_number' => $number,`,
        `    'expiry_date' => now()->addYear()->toDateString(), 'qty_on_hand' => '50', 'qty_reserved' => '0',`,
        `    'unit_cost' => '100.00', 'status' => $status,`,
        `]);`,
        `$active = $make('LOT-${suffix}-A', 'active');`,
        `$quarantine = $make('LOT-${suffix}-Q', 'quarantine');`,
        `echo json_encode([`,
        `    'active' => ['id' => $active->id, 'lot_number' => $active->lot_number],`,
        `    'quarantine' => ['id' => $quarantine->id, 'lot_number' => $quarantine->lot_number],`,
        `]) . PHP_EOL;`,
    ].join('\n');

    return extractJson<LotFixture>(runTinker(php));
}

/** BOM aktif (1 produk jadi = 2 bahan baku, overhead standar 0) plus stok bahan di gudang sumber. */
async function createWorld(
    page: Page,
    options: { lotTracked?: boolean } = {},
): Promise<World> {
    const token = await adminToken(page);
    const finished = await createProduct(
        page,
        token,
        'finished_good',
        'Kursi Kantor',
        '0',
    );
    const material = await createProduct(
        page,
        token,
        'raw_material',
        'Rangka Besi',
        '100',
    );
    const source = await createWarehouse(page, token, 'Gudang Bahan');
    const target = await createWarehouse(page, token, 'Gudang Jadi');
    await seedStock(page, token, source, material, '100', '100');

    const created = await page.request.post('/api/boms', {
        headers: bearer(token),
        data: {
            finished_product_id: finished.id,
            code: `BOM-${finished.code}`,
            name: `Resep ${finished.name}`,
            standard_batch_size: '1',
            standard_overhead_cost: '0',
            branch_id: source.branch_id,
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
            data: { ulid: string; code: string; versions: { ulid: string }[] };
        }
    ).data;
    const activated = await page.request.post(
        `/api/boms/${bom.ulid}/versions/${bom.versions[0].ulid}/activate`,
        { headers: bearer(token) },
    );
    expect(activated.ok(), await activated.text()).toBeTruthy();

    const lots = options.lotTracked
        ? trackMaterialByLot(material, source, uniqueSuffix())
        : null;

    return {
        token,
        finished,
        material,
        source,
        target,
        bomCode: bom.code,
        lots,
    };
}

async function createOrderViaApi(
    page: Page,
    world: World,
    quantity = '5',
): Promise<OrderRef> {
    const response = await page.request.post('/api/production-orders', {
        headers: bearer(world.token),
        data: {
            product_id: world.finished.id,
            branch_id: world.source.branch_id,
            quantity,
            source_warehouse_id: world.source.id,
            target_warehouse_id: world.target.id,
            planned_start_date: todayIso(),
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: OrderRef }).data;
}

/** Ajukan oleh pembuat, lalu rilis oleh pengguna kedua (SoD). */
async function releaseViaApi(
    page: Page,
    world: World,
    order: OrderRef,
): Promise<void> {
    const submitted = await page.request.post(
        `/api/production-orders/${order.ulid}/submit`,
        {
            headers: bearer(world.token),
        },
    );
    expect(submitted.ok(), await submitted.text()).toBeTruthy();
    const released = await page.request.post(
        `/api/production-orders/${order.ulid}/release`,
        {
            headers: bearer(await secondUserToken(page)),
        },
    );
    expect(released.ok(), await released.text()).toBeTruthy();
}

async function fetchOrder(
    page: Page,
    token: string,
    ulid: string,
): Promise<OrderRef> {
    const response = await page.request.get(`/api/production-orders/${ulid}`, {
        headers: bearer(token),
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    return ((await response.json()) as { data: OrderRef }).data;
}

const VIEWER_PASSWORD = 'password';

/** Pengguna hanya-lihat (izin `production_order` tanpa create/edit/delete/release/...) di cabang gudang sumber. */
function createViewer(branchId: number, suffix: string): string {
    const email = `po-viewer-${suffix.toLowerCase()}@example.com`;
    const php = [
        `$branch = \\App\\Models\\Branch::findOrFail(${branchId});`,
        `$user = \\App\\Models\\User::updateOrCreate(['email' => '${email}'], [`,
        `    'name' => 'Penampil Produksi', 'password' => \\Illuminate\\Support\\Facades\\Hash::make('${VIEWER_PASSWORD}'), 'email_verified_at' => now(),`,
        `]);`,
        `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `    'employee_id' => 'EMP-' . strtoupper(substr(md5('${email}'), 0, 8)), 'name' => 'Penampil Produksi', 'email' => '${email}',`,
        `]);`,
        `$emp->permissions()->sync(\\App\\Models\\Permission::where('name', 'production_order')->pluck('id')->all());`,
        `\\App\\Models\\Employment::factory()->create(['employee_id' => $emp->id, 'is_current' => true, 'branch_id' => $branch->id, 'company_id' => $branch->company_id]);`,
        `echo json_encode(['email' => '${email}']) . PHP_EOL;`,
    ].join('\n');

    return extractJson<{ email: string }>(runTinker(php)).email;
}

async function createReleasedAndIssued(
    page: Page,
    world: World,
    quantity = '5',
): Promise<OrderRef> {
    const order = await createOrderViaApi(page, world, quantity);
    await releaseViaApi(page, world, order);
    const issued = await page.request.post(
        `/api/production-orders/${order.ulid}/issue`,
        { headers: bearer(world.token), data: { issue_date: todayIso() } },
    );
    expect(issued.ok(), await issued.text()).toBeTruthy();

    return order;
}

async function searchOrder(page: Page, orderNumber: string): Promise<void> {
    await page.goto(ROUTE);
    const search = page.getByPlaceholder('Cari nomor order atau produk...');
    await expect(search).toBeVisible();
    await search.fill(orderNumber);
    await search.press('Enter');
}

async function openDetail(page: Page, orderNumber: string): Promise<Locator> {
    await searchOrder(page, orderNumber);
    const row = page.getByRole('row').filter({ hasText: orderNumber });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'View' }).click();
    const dialog = page.getByRole('dialog', { name: new RegExp(orderNumber) });
    await expect(dialog).toBeVisible();
    return dialog;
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
    // Popover lama harus tertutup sebelum pemilih berikutnya dibuka (hindari dua kolom `Search...`).
    await expect(page.getByPlaceholder('Search...')).toHaveCount(0);
}

async function confirmAlert(
    page: Page,
    name: RegExp,
    confirmLabel: string,
): Promise<void> {
    const alert = page.getByRole('alertdialog', { name });
    await expect(alert).toBeVisible();
    await alert
        .getByRole('button', { name: confirmLabel, exact: true })
        .click();
}

test.describe('Manufacturing — Perintah Produksi', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test('membuat perintah produksi dari BOM aktif memuat komponen otomatis', async ({
        page,
    }) => {
        const world = await createWorld(page);

        await page.goto(ROUTE);
        await page.getByTestId('add-button').click();

        const dialog = page.getByRole('dialog', {
            name: 'Buat Perintah Produksi',
        });
        await expect(dialog).toBeVisible();

        // Pengguna lintas cabang wajib memilih cabang; nama cabang diambil dari API (bukan hardcode).
        const branch = await page.request.get(
            `/api/branches/${world.source.branch_id}`,
            {
                headers: bearer(world.token),
            },
        );
        const branchName = ((await branch.json()) as { data: { name: string } })
            .data.name;
        await pickAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Cabang' }),
            branchName,
        );
        await pickAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Produk Jadi' }),
            world.finished.code,
        );
        // Versi BOM aktif dimuat otomatis lengkap dengan pratinjau komponen.
        const preview = dialog.getByTestId('production-order-bom-preview');
        await dialog.getByRole('combobox', { name: 'Versi BOM' }).click();
        await page
            .getByRole('option', { name: new RegExp(world.bomCode) })
            .click();
        await expect(preview).toContainText(world.material.code);

        await pickAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Gudang Sumber' }),
            world.source.code,
        );
        await pickAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Gudang Tujuan' }),
            world.target.code,
        );
        await dialog.getByLabel('Kuantitas').fill('5');

        const saved = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/api/production-orders',
        );
        await dialog.getByRole('button', { name: 'Buat', exact: true }).click();
        const response = await saved;
        expect(response.status(), await response.text()).toBe(201);
        await expect(dialog).toBeHidden();

        const created = ((await response.json()) as { data: OrderRef }).data;
        const detail = await fetchOrder(page, world.token, created.ulid);
        expect(detail.status).toBe('draft');
        // 5 unit x 2 bahan per unit = 10 dari ledakan BOM.
        expect(detail.items).toHaveLength(1);
        await searchOrder(page, detail.order_number);
        await expect(
            page.getByRole('row').filter({ hasText: detail.order_number }),
        ).toBeVisible();
    });

    test('alur penuh: ajukan, rilis, keluarkan bahan, catat hasil, tautan jurnal, dan balik', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const order = await createOrderViaApi(page, world);

        // Ajukan lewat UI oleh pembuat.
        let detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Ajukan', exact: true })
            .click();
        await confirmAlert(page, /Ajukan/, 'Ajukan');
        await expect(page.getByRole('alertdialog')).toBeHidden();

        // Rilis oleh pengguna kedua (SoD melarang pembuat/pengaju merilis).
        const released = await page.request.post(
            `/api/production-orders/${order.ulid}/release`,
            {
                headers: bearer(await secondUserToken(page)),
            },
        );
        expect(released.ok(), await released.text()).toBeTruthy();

        // Keluarkan bahan baku.
        detail = await openDetail(page, order.order_number);
        await expect(detail.getByText('Dirilis').first()).toBeVisible();
        await detail
            .getByRole('button', { name: 'Keluarkan Bahan', exact: true })
            .click();
        const issue = page.getByRole('dialog', {
            name: 'Keluarkan Bahan Baku',
        });
        await expect(issue).toBeVisible();
        await expect(
            issue.getByTestId('production-order-issue-row'),
        ).toHaveCount(1);
        const issued = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/issue`,
        );
        await issue
            .getByRole('button', { name: 'Keluarkan Bahan', exact: true })
            .click();
        expect((await issued).status()).toBe(200);
        await expect(issue).toBeHidden();

        let current = await fetchOrder(page, world.token, order.ulid);
        expect(current.status).toBe('in_progress');
        // 5 x 2 bahan @ 100 = 1000 material.
        expect(Number(current.material_cost)).toBe(1000);
        expect(current.wip_journal?.entry_number).toBeTruthy();

        // Catat hasil dengan overhead aktual 500.
        detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Catat Hasil', exact: true })
            .click();
        const complete = page.getByRole('dialog', {
            name: 'Catat Hasil & Scrap',
        });
        await expect(complete).toBeVisible();
        await complete.getByLabel('Kuantitas Selesai').fill('5');
        await complete.getByLabel('Kuantitas Scrap').fill('1');
        await complete.getByLabel('Overhead Aktual').fill('500');
        const completed = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/complete`,
        );
        await complete
            .getByRole('button', { name: 'Catat Hasil', exact: true })
            .click();
        expect((await completed).status()).toBe(200);
        await expect(complete).toBeHidden();

        current = await fetchOrder(page, world.token, order.ulid);
        expect(current.status).toBe('completed');
        expect(Number(current.total_cost)).toBe(1500);
        expect(current.completion_journal?.entry_number).toBeTruthy();

        // Rincian biaya dan tautan jurnal memakai nomor jurnal, bukan id/ulid.
        detail = await openDetail(page, order.order_number);
        const cost = detail.getByTestId('production-order-cost-summary');
        await expect(cost.getByTestId('cost-material')).toContainText('1.000');
        await expect(cost.getByTestId('cost-overhead')).toContainText('500');
        await expect(cost.getByTestId('cost-total')).toContainText('1.500');

        const wipNumber = current.wip_journal?.entry_number as string;
        const completionNumber = current.completion_journal
            ?.entry_number as string;
        await expect(cost.getByTestId('wip-journal-link')).toHaveAttribute(
            'href',
            `/journal-entries?search=${encodeURIComponent(wipNumber)}`,
        );
        await expect(
            cost.getByTestId('completion-journal-link'),
        ).toHaveAttribute(
            'href',
            `/journal-entries?search=${encodeURIComponent(completionNumber)}`,
        );
        await cost.getByTestId('completion-journal-link').click();
        await expect(page).toHaveURL(/\/journal-entries\?search=/);

        // Balik produksi dengan alasan.
        detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Balik', exact: true })
            .click();
        const reverse = page.getByRole('dialog', { name: 'Balik Produksi' });
        await expect(reverse).toBeVisible();
        await reverse.getByLabel('Alasan').fill('Salah input hasil produksi');
        const reversed = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/reverse`,
        );
        await reverse
            .getByRole('button', { name: 'Balik', exact: true })
            .click();
        expect((await reversed).status()).toBe(200);
        await expect(reverse).toBeHidden();

        current = await fetchOrder(page, world.token, order.ulid);
        expect(current.status).toBe('cancelled');
    });

    test('alasan pembalikan wajib diisi dan tidak mengirim permintaan saat kosong', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const order = await createOrderViaApi(page, world);
        await releaseViaApi(page, world, order);
        const issued = await page.request.post(
            `/api/production-orders/${order.ulid}/issue`,
            {
                headers: bearer(world.token),
                data: { issue_date: todayIso() },
            },
        );
        expect(issued.ok(), await issued.text()).toBeTruthy();

        const detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Balik', exact: true })
            .click();
        const reverse = page.getByRole('dialog', { name: 'Balik Produksi' });
        await expect(reverse).toBeVisible();

        let posted = false;
        page.on('request', (request) => {
            if (
                request.method() === 'POST' &&
                request.url().includes('/reverse')
            )
                posted = true;
        });
        await reverse
            .getByRole('button', { name: 'Balik', exact: true })
            .click();
        await expect(reverse.getByText('Alasan wajib diisi.')).toBeVisible();
        expect(posted).toBe(false);
        expect((await fetchOrder(page, world.token, order.ulid)).status).toBe(
            'in_progress',
        );
    });

    test('order draft dapat diubah lewat dialog Ubah dengan tombol eksplisit', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const order = await createOrderViaApi(page, world, '3');

        await searchOrder(page, order.order_number);
        const row = page
            .getByRole('row')
            .filter({ hasText: order.order_number });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Ubah Perintah Produksi',
        });
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Kuantitas').fill('8');
        const saved = page.waitForResponse(
            (response) =>
                response.request().method() === 'PUT' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}`,
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        expect((await saved).status()).toBe(200);
        await expect(dialog).toBeHidden();
    });

    test('daftar memakai 15 baris per halaman dan tidak geser horizontal di ponsel', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const token = await adminToken(page);
        const response = await page.request.get(
            '/api/production-orders?per_page=15',
            {
                headers: bearer(token),
            },
        );
        expect(response.ok()).toBeTruthy();
        expect(
            ((await response.json()) as { meta: { per_page: number } }).meta
                .per_page,
        ).toBe(15);

        await page.goto(ROUTE);
        await expect(
            page.getByTestId('production-order-summary-cards'),
        ).toBeVisible();
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(
            overflow,
            'halaman tidak boleh geser horizontal',
        ).toBeLessThanOrEqual(0);
    });
    test('selisih biaya non-nol tampil di ringkasan biaya (3 unit dari biaya 1000 + 250)', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const order = await createReleasedAndIssued(page, world);

        const detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Catat Hasil', exact: true })
            .click();
        const complete = page.getByRole('dialog', {
            name: 'Catat Hasil & Scrap',
        });
        await expect(complete).toBeVisible();
        await complete.getByLabel('Kuantitas Selesai').fill('3');
        await complete.getByLabel('Overhead Aktual').fill('250');
        const completed = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/complete`,
        );
        await complete
            .getByRole('button', { name: 'Catat Hasil', exact: true })
            .click();
        expect((await completed).status()).toBe(200);
        await expect(complete).toBeHidden();

        // 1250 / 3 = 416,67 per unit -> 3 x 416,67 = 1250,01: selisih pembulatan -0,01 ke akun varians.
        const current = await fetchOrder(page, world.token, order.ulid);
        expect(current.variance_cost).toBe('-0.01');
        expect(Number(current.total_cost)).toBe(1250);

        const reopened = await openDetail(page, order.order_number);
        const cost = reopened.getByTestId('production-order-cost-summary');
        await expect(cost.getByTestId('cost-variance')).toContainText('0,01');
        await expect(cost.getByTestId('cost-variance')).toContainText('-');
        await expect(cost.getByTestId('cost-total')).toContainText('1.250');
    });

    test('bahan ber-lot: lot karantina tidak ditawarkan, lot aktif tersimpan pada baris order', async ({
        page,
    }) => {
        const world = await createWorld(page, { lotTracked: true });
        const lots = world.lots as LotFixture;
        const order = await createOrderViaApi(page, world);
        await releaseViaApi(page, world, order);

        const detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Keluarkan Bahan', exact: true })
            .click();
        const issue = page.getByRole('dialog', {
            name: 'Keluarkan Bahan Baku',
        });
        await expect(issue).toBeVisible();

        const lotPicker = issue.getByRole('combobox', {
            name: 'Lot',
            exact: true,
        });
        await lotPicker.click();
        const prefix = lots.active.lot_number.replace(/-A$/, '');
        await page.getByPlaceholder('Search...').fill(prefix);
        await expect(
            page.getByRole('button', {
                name: new RegExp(lots.active.lot_number),
            }),
        ).toBeVisible();
        // Lot karantina tidak boleh bocor ke pemilih (backend akan menolaknya 422).
        await expect(
            page.getByRole('button', {
                name: new RegExp(lots.quarantine.lot_number),
            }),
        ).toHaveCount(0);
        await page
            .getByRole('button', {
                name: new RegExp(lots.active.lot_number),
            })
            .click();
        await expect(page.getByPlaceholder('Search...')).toHaveCount(0);

        const issued = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/issue`,
        );
        await issue
            .getByRole('button', { name: 'Keluarkan Bahan', exact: true })
            .click();
        expect((await issued).status()).toBe(200);
        await expect(issue).toBeHidden();

        const current = await fetchOrder(page, world.token, order.ulid);
        expect(current.status).toBe('in_progress');
        expect(current.items[0].product_lot?.lot_number).toBe(
            lots.active.lot_number,
        );
    });

    test('lot yang sudah ditetapkan dapat dikosongkan kembali ke Otomatis (FIFO / FEFO) dengan product_lot_id null', async ({
        page,
    }) => {
        const world = await createWorld(page, { lotTracked: true });
        const lots = world.lots as LotFixture;
        const created = await page.request.post('/api/production-orders', {
            headers: bearer(world.token),
            data: {
                product_id: world.finished.id,
                branch_id: world.source.branch_id,
                quantity: '5',
                source_warehouse_id: world.source.id,
                target_warehouse_id: world.target.id,
                planned_start_date: todayIso(),
                items: [
                    {
                        product_id: world.material.id,
                        quantity_planned: '10',
                        product_lot_id: lots.active.id,
                    },
                ],
            },
        });
        expect(created.status(), await created.text()).toBe(201);
        const order = ((await created.json()) as { data: OrderRef }).data;
        await releaseViaApi(page, world, order);
        expect(
            (await fetchOrder(page, world.token, order.ulid)).items[0]
                .product_lot?.lot_number,
        ).toBe(lots.active.lot_number);

        const detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Keluarkan Bahan', exact: true })
            .click();
        const issue = page.getByRole('dialog', {
            name: 'Keluarkan Bahan Baku',
        });
        await expect(issue).toBeVisible();

        const lotPicker = issue.getByRole('combobox', {
            name: 'Lot',
            exact: true,
        });
        await expect(lotPicker).toContainText(lots.active.lot_number);
        await lotPicker.click();
        await page
            .getByRole('button', { name: 'Otomatis (FIFO / FEFO)' })
            .click();
        await expect(page.getByPlaceholder('Search...')).toHaveCount(0);
        await expect(lotPicker).not.toContainText(lots.active.lot_number);

        const issued = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/issue`,
        );
        await issue
            .getByRole('button', { name: 'Keluarkan Bahan', exact: true })
            .click();
        const response = await issued;
        expect(response.status(), await response.text()).toBe(200);
        // Kunci `product_lot_id` tetap terkirim sebagai null (backend memakai array_key_exists).
        const body = response.request().postDataJSON() as {
            items: { product_lot_id: number | null }[];
        };
        expect(body.items[0]).toHaveProperty('product_lot_id', null);
        await expect(issue).toBeHidden();

        const current = await fetchOrder(page, world.token, order.ulid);
        expect(current.status).toBe('in_progress');
        expect(current.items[0].product_lot).toBeNull();
    });

    test('order draft dapat dibatalkan dari dialog Lihat', async ({ page }) => {
        const world = await createWorld(page);
        const order = await createOrderViaApi(page, world);

        const detail = await openDetail(page, order.order_number);
        await detail
            .getByRole('button', { name: 'Batalkan Order', exact: true })
            .click();
        const cancelled = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}/cancel`,
        );
        await confirmAlert(page, /Batalkan/, 'Batalkan Order');
        expect((await cancelled).status()).toBe(200);
        await expect(page.getByRole('alertdialog')).toBeHidden();

        expect((await fetchOrder(page, world.token, order.ulid)).status).toBe(
            'cancelled',
        );
        // Dialog tetap terbuka dan menampilkan status terbaru walau daftar difilter / disegarkan.
        await expect(detail.getByText('Dibatalkan').first()).toBeVisible();
    });

    test('order draft dapat dihapus lewat menu aksi dan konfirmasi hapus', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const order = await createOrderViaApi(page, world);

        await searchOrder(page, order.order_number);
        const row = page
            .getByRole('row')
            .filter({ hasText: order.order_number });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();

        const deleted = page.waitForResponse(
            (response) =>
                response.request().method() === 'DELETE' &&
                new URL(response.url()).pathname ===
                    `/api/production-orders/${order.ulid}`,
        );
        await confirmAlert(page, /Hapus Perintah Produksi/, 'Hapus');
        expect((await deleted).status()).toBeLessThan(300);
        await expect(page.getByRole('alertdialog')).toBeHidden();

        const gone = await page.request.get(
            `/api/production-orders/${order.ulid}`,
            { headers: bearer(world.token) },
        );
        expect(gone.status()).toBe(404);
    });

    test('pengguna tanpa izin mutasi tidak melihat tombol tambah, ubah, hapus, maupun aksi alur kerja', async ({
        page,
    }) => {
        const world = await createWorld(page);
        const order = await createOrderViaApi(page, world);
        const email = createViewer(world.source.branch_id, uniqueSuffix());

        await login(page, email, VIEWER_PASSWORD, { requireDashboard: false });
        await searchOrder(page, order.order_number);
        await expect(page.getByTestId('add-button')).toHaveCount(0);

        const row = page
            .getByRole('row')
            .filter({ hasText: order.order_number });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await expect(page.getByRole('menuitem')).toHaveCount(1);
        await expect(
            page.getByRole('menuitem', { name: 'View' }),
        ).toBeVisible();
        await page.getByRole('menuitem', { name: 'View' }).click();

        const dialog = page.getByRole('dialog', {
            name: new RegExp(order.order_number),
        });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByTestId('production-order-detail'),
        ).toBeVisible();
        await expect(
            dialog.getByTestId('production-order-actions'),
        ).toHaveCount(0);
    });

    test.describe('kartu ponsel 390x844', () => {
        test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

        test('daftar tampil sebagai kartu dan menu aksi sesuai status order', async ({
            page,
        }) => {
            const world = await createWorld(page);
            const draft = await createOrderViaApi(page, world);
            const released = await createOrderViaApi(page, world);
            await releaseViaApi(page, world, released);

            await searchOrder(page, draft.order_number);
            await expect(page.locator('table')).toHaveCount(0);
            let card = page
                .getByTestId('mobile-card')
                .filter({ hasText: draft.order_number });
            await expect(card).toHaveCount(1);
            await expect(card.getByTestId('mobile-card-title')).toContainText(
                draft.order_number,
            );
            await expect(card).toContainText('Draf');
            await card
                .getByTestId('mobile-card-actions')
                .getByRole('button')
                .click();
            // Draft: Lihat, Ubah, dan Hapus (1:1 dengan aksi baris tabel desktop).
            await expect(page.getByRole('menuitem')).toHaveCount(3);
            await expect(
                page.getByRole('menuitem', { name: 'View' }),
            ).toBeVisible();
            await expect(
                page.getByRole('menuitem', { name: 'Edit' }),
            ).toBeVisible();
            await expect(
                page.getByRole('menuitem', { name: 'Delete' }),
            ).toBeVisible();
            await page.keyboard.press('Escape');

            await searchOrder(page, released.order_number);
            card = page
                .getByTestId('mobile-card')
                .filter({ hasText: released.order_number });
            await expect(card).toHaveCount(1);
            await expect(card).toContainText('Dirilis');
            await card
                .getByTestId('mobile-card-actions')
                .getByRole('button')
                .click();
            // Order dirilis tidak lagi dapat diubah/dihapus: hanya Lihat.
            await expect(page.getByRole('menuitem')).toHaveCount(1);
            await expect(
                page.getByRole('menuitem', { name: 'View' }),
            ).toBeVisible();
            await page.keyboard.press('Escape');

            const overflow = await page.evaluate(
                () =>
                    document.documentElement.scrollWidth -
                    document.documentElement.clientWidth,
            );
            expect(overflow).toBeLessThanOrEqual(0);
        });
    });
});
