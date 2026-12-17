import { expect, test, type Page } from '@playwright/test';

import { authHeaders } from '../business-flows/helpers';
import { expectResponseOk, selectAsyncOption } from '../helpers';
import {
    createConnectionViaApi,
    deleteConnectionViaApi,
    loginWithLocale,
    openConnectionsPage,
    runTinker,
    uniqueSuffix,
} from './helpers';

const createdConnectionUlids = new Set<string>();

type ProductOption = {
    id: number;
    name: string;
    code: string;
};

type SafetyBufferFixture = {
    productId: number;
    productName: string;
    productCode: string;
    branchId: number;
};

type StockPushSummary = {
    pushed: number | null;
    success: number;
    failed: number;
};

function phpString(value: string): string {
    return `'${value.replaceAll('\\', '\\\\').replaceAll("'", "\\'")}'`;
}

function parseLastJsonLine<T>(output: string): T {
    const line = output
        .split('\n')
        .map((entry) => entry.trim())
        .filter((entry) => entry.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error(
            `Tinker fixture did not print JSON. Output: ${output.slice(0, 800)}`,
        );
    }

    return JSON.parse(line) as T;
}

function createStockFixture(suffix: string): SafetyBufferFixture {
    const code = `E2E-SB-${suffix}`.toUpperCase();
    const name = `Produk Buffer ${suffix}`;
    const php = [
        `$admin = \\App\\Models\\User::where('email', config('app.admin'))->firstOrFail();`,
        `$employment = $admin->employee?->currentEmployment;`,
        `$companyId = (int) ($employment?->company_id ?? \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id'));`,
        `$branchId = (int) ($employment?->branch_id ?? \\App\\Models\\Branch::query()->where('company_id', $companyId)->value('id'));`,
        `$warehouse = \\App\\Models\\Warehouse::query()->where('branch_id', $branchId)->firstOrFail();`,
        `$unit = \\App\\Models\\Unit::factory()->create();`,
        `$product = \\App\\Models\\Product::factory()->create([`,
        `    'branch_id' => $branchId,`,
        `    'unit_id' => $unit->id,`,
        `    'code' => ${phpString(code)},`,
        `    'name' => ${phpString(name)},`,
        `    'status' => 'active',`,
        `    'selling_price' => '100000.00',`,
        `]);`,
        `\\App\\Models\\StockMovement::factory()->create([`,
        `    'company_id' => $companyId,`,
        `    'product_id' => $product->id,`,
        `    'warehouse_id' => $warehouse->id,`,
        `    'movement_type' => 'goods_receipt',`,
        `    'quantity_in' => '20.0000',`,
        `    'quantity_out' => '0.0000',`,
        `    'balance_after' => '20.0000',`,
        `    'unit_cost' => '1000.0000',`,
        `    'average_cost_after' => '1000.0000',`,
        `    'moved_at' => now(),`,
        `    'created_by' => $admin->id,`,
        `]);`,
        `echo json_encode(['productId' => $product->id, 'productName' => $product->name, 'productCode' => $product->code, 'branchId' => $branchId]) . PHP_EOL;`,
    ].join('\n');

    return parseLastJsonLine<SafetyBufferFixture>(runTinker(php));
}

function pushStockValue(ulid: string): StockPushSummary {
    const php = [
        `$connection = \\App\\Models\\MarketplaceConnection::where('ulid', ${phpString(ulid)})->firstOrFail();`,
        `$adapter = new class implements \\App\\Services\\Marketplace\\Contracts\\MarketplaceAdapter {`,
        `    public function verifyWebhook(\\Illuminate\\Http\\Request $request, \\App\\Models\\MarketplaceConnection $connection): bool { return true; }`,
        `    public function parseOrderWebhook(array $payload): array { return []; }`,
        `    public function pushStock(\\App\\Models\\MarketplaceConnection $connection, \\App\\Models\\MarketplaceProductMapping $mapping, int $stock): bool { return true; }`,
        `    public function pushPrice(\\App\\Models\\MarketplaceConnection $connection, \\App\\Models\\MarketplaceProductMapping $mapping, float $price): bool { return true; }`,
        `    public function fetchOrders(\\App\\Models\\MarketplaceConnection $connection, array $options = []): array { return []; }`,
        `    public function testConnection(\\App\\Models\\MarketplaceConnection $connection): bool { return true; }`,
        `};`,
        `$manager = app(\\App\\Services\\Marketplace\\MarketplaceAdapterManager::class);`,
        `$manager->extend($connection->provider, fn () => $adapter);`,
        `app()->instance(\\App\\Services\\Marketplace\\MarketplaceAdapterManager::class, $manager);`,
        `$summary = app(\\App\\Services\\Marketplace\\MarketplaceStockSyncService::class)->sync($connection);`,
        `echo json_encode(['pushed' => $summary['results'][0]['value'] ?? null, 'success' => $summary['success'], 'failed' => $summary['failed']]) . PHP_EOL;`,
    ].join('\n');

    return parseLastJsonLine<StockPushSummary>(runTinker(php));
}

async function openDetailPage(
    page: Page,
    ulid: string,
    name: string,
): Promise<void> {
    const mappingsResponse = page.waitForResponse(
        (response) =>
            response
                .url()
                .includes(
                    `/api/marketplace/connections/${ulid}/product-mappings`,
                ) && response.request().method() === 'GET',
    );
    await page.goto(`/marketplace/connections/${ulid}`);
    await expect(page.getByRole('heading', { name })).toBeVisible();
    await expectResponseOk(await mappingsResponse);
    await expect(
        page.getByRole('tab', { name: 'Pemetaan Produk' }),
    ).toBeVisible();
}

async function expectNoHorizontalOverflow(
    page: Page,
    container: 'dialog' | string,
): Promise<void> {
    const metrics = await page.evaluate((target) => {
        const root = document.documentElement;
        const element =
            target === 'dialog'
                ? document.querySelector('[role="dialog"]')
                : document.querySelector(`[data-testid="${target}"]`);

        return {
            documentScrollWidth: root.scrollWidth,
            documentClientWidth: root.clientWidth,
            containerScrollWidth: element ? element.scrollWidth : 0,
            containerClientWidth: element ? element.clientWidth : 0,
        };
    }, container);

    expect(metrics.documentScrollWidth).toBeLessThanOrEqual(
        metrics.documentClientWidth,
    );
    expect(metrics.containerScrollWidth).toBeLessThanOrEqual(
        metrics.containerClientWidth,
    );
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

test.describe('Safety buffer desktop (1280x800)', () => {
    test.use({ viewport: { width: 1280, height: 800 } });

    test('membuat dan mengubah koneksi dengan safety buffer 5 dan menampilkan tabular-nums', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Buffer ${suffix}`;
        const updatedName = `Toko Buffer Utama ${suffix}`;

        await loginWithLocale(page);
        await openConnectionsPage(page);

        await page.getByRole('button', { name: 'Tambah Koneksi' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Koneksi',
        });
        await expect(createDialog).toBeVisible();
        await createDialog.getByLabel('Nama Koneksi').fill(connectionName);
        await createDialog.getByLabel('Jumlah Buffer Pengaman').fill('5');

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
            data: { ulid: string; safety_buffer_qty: string };
        };
        createdConnectionUlids.add(createdBody.data.ulid);
        expect(createdBody.data.safety_buffer_qty).toBe('5.0000');

        await expect(
            page.getByText('Koneksi marketplace berhasil dibuat.').first(),
        ).toBeVisible();
        const createdRow = page
            .getByRole('row')
            .filter({ hasText: connectionName });
        await expect(createdRow).toBeVisible();
        const bufferCell = createdRow.getByTestId('connection-safety-buffer');
        await expect(bufferCell).toHaveText('5');
        await expect(bufferCell).toHaveCSS(
            'font-variant-numeric',
            'tabular-nums',
        );
        await expect(bufferCell).toHaveCSS('text-align', 'right');

        await createdRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Koneksi' });
        await expect(editDialog).toBeVisible();
        await expect(
            editDialog.getByLabel('Jumlah Buffer Pengaman'),
        ).toHaveValue('5');
        await editDialog.getByLabel('Nama Koneksi').fill(updatedName);

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/marketplace/connections/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        const updated = await updateResponse;
        await expectResponseOk(updated);
        const updatedBody = (await updated.json()) as {
            data: { safety_buffer_qty: string };
        };
        expect(updatedBody.data.safety_buffer_qty).toBe('5.0000');
        await expect(editDialog).toBeHidden();

        const updatedRow = page
            .getByRole('row')
            .filter({ hasText: updatedName });
        await expect(
            updatedRow.getByTestId('connection-safety-buffer'),
        ).toHaveText('5');
    });

    test('mengatur override buffer pemetaan 2, mengembalikannya ke ikut koneksi, dan sinkron stok memakai ATP ber-buffer', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Sync Buffer ${suffix}`;
        const externalProductId = `MP-SB-${suffix}`;

        await loginWithLocale(page);
        const fixture = createStockFixture(suffix);
        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            branch_id: fixture.branchId,
            safety_buffer_qty: '5',
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);

        await openDetailPage(page, connection.ulid, connectionName);
        await expect(
            page.getByTestId('connection-detail-safety-buffer'),
        ).toHaveText('5');

        await page.getByRole('button', { name: 'Tambah Pemetaan' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Pemetaan Produk',
        });
        await expect(createDialog).toBeVisible();
        await selectAsyncOption(
            page,
            createDialog.getByRole('combobox', { name: 'Produk' }),
            fixture.productCode,
        );
        await createDialog
            .getByLabel('ID Produk Eksternal')
            .fill(externalProductId);
        await createDialog.getByLabel('SKU Eksternal').fill(`SKU-SB-${suffix}`);
        await createDialog
            .getByLabel('Jumlah Buffer Pengaman (Opsional)')
            .fill('2');

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/product-mappings') &&
                response.request().method() === 'POST',
        );
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        const created = await createResponse;
        await expectResponseOk(created);
        expect(created.status()).toBe(201);
        const createdBody = (await created.json()) as {
            data: { safety_buffer_qty: string | null };
        };
        expect(createdBody.data.safety_buffer_qty).toBe('2.0000');

        const row = page
            .getByRole('row')
            .filter({ hasText: externalProductId });
        await expect(row).toBeVisible();
        const overrideCell = row.getByTestId('mapping-safety-buffer');
        await expect(overrideCell).toHaveText('2');
        await expect(overrideCell).toHaveCSS(
            'font-variant-numeric',
            'tabular-nums',
        );
        await expect(overrideCell).toHaveCSS('text-align', 'right');

        expect(pushStockValue(connection.ulid)).toEqual({
            pushed: 18,
            success: 1,
            failed: 0,
        });

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Pemetaan Produk',
        });
        await expect(editDialog).toBeVisible();
        await expect(
            editDialog.getByLabel('Jumlah Buffer Pengaman (Opsional)'),
        ).toHaveValue('2');
        await editDialog
            .getByLabel('Jumlah Buffer Pengaman (Opsional)')
            .fill('');

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/product-mappings/') &&
                response.request().method() === 'PUT',
        );
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        const updated = await updateResponse;
        await expectResponseOk(updated);
        const updatedBody = (await updated.json()) as {
            data: { safety_buffer_qty: string | null };
        };
        expect(updatedBody.data.safety_buffer_qty).toBeNull();
        await expect(editDialog).toBeHidden();

        const updatedRow = page
            .getByRole('row')
            .filter({ hasText: externalProductId });
        await expect(
            updatedRow.getByTestId('mapping-safety-buffer'),
        ).toHaveText('Ikuti (5)');

        expect(pushStockValue(connection.ulid)).toEqual({
            pushed: 15,
            success: 1,
            failed: 0,
        });
    });
});

test.describe('Safety buffer mobile (390x844)', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test('dialog dan kartu koneksi serta pemetaan menampilkan safety buffer tanpa overflow horizontal', async ({
        page,
    }) => {
        const suffix = uniqueSuffix();
        const connectionName = `Toko Buffer Mobile ${suffix}`;
        const externalProductId = `MP-SB-M-${suffix}`;

        await loginWithLocale(page);
        const headers = await authHeaders(page);
        const productResponse = await page.request.get(
            '/api/products?per_page=1',
            { headers },
        );
        expect(productResponse.ok()).toBeTruthy();
        const productBody = (await productResponse.json()) as {
            data: ProductOption[];
        };
        expect(productBody.data.length).toBeGreaterThan(0);
        const product = productBody.data[0];

        const connection = await createConnectionViaApi(page, {
            provider: 'shopee',
            name: connectionName,
            safety_buffer_qty: '5',
            is_active: true,
        });
        createdConnectionUlids.add(connection.ulid);

        const mappingResponse = await page.request.post(
            `/api/marketplace/connections/${connection.ulid}/product-mappings`,
            {
                headers,
                data: {
                    product_id: product.id,
                    external_product_id: externalProductId,
                    external_sku: `SKU-SB-M-${suffix}`,
                    safety_buffer_qty: '2',
                },
            },
        );
        expect(mappingResponse.status(), await mappingResponse.text()).toBe(
            201,
        );

        await openConnectionsPage(page);
        const cards = page.getByTestId('marketplace-connection-cards');
        await expect(cards).toBeVisible();
        const card = cards
            .locator('article')
            .filter({ hasText: connectionName });
        await expect(card).toBeVisible();
        await expect(
            card.getByTestId('connection-safety-buffer-mobile'),
        ).toHaveText('5');
        await expectNoHorizontalOverflow(page, 'marketplace-connection-cards');

        await card.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const connectionDialog = page.getByRole('dialog', {
            name: 'Ubah Koneksi',
        });
        await expect(connectionDialog).toBeVisible();
        await expect(
            connectionDialog.getByLabel('Jumlah Buffer Pengaman'),
        ).toHaveValue('5');
        await expectNoHorizontalOverflow(page, 'dialog');
        await page.keyboard.press('Escape');
        await expect(connectionDialog).toBeHidden();

        await openDetailPage(page, connection.ulid, connectionName);
        await expect(
            page.getByTestId('connection-detail-safety-buffer'),
        ).toHaveText('5');
        const mappingCards = page.getByTestId('marketplace-mapping-cards');
        await expect(mappingCards).toBeVisible();
        const mappingCard = mappingCards
            .locator('article')
            .filter({ hasText: externalProductId });
        await expect(mappingCard).toBeVisible();
        await expect(
            mappingCard.getByTestId('mapping-safety-buffer-mobile'),
        ).toHaveText('2');
        await expectNoHorizontalOverflow(page, 'marketplace-mapping-cards');

        await mappingCard.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Ubah' }).click();
        const mappingDialog = page.getByRole('dialog', {
            name: 'Ubah Pemetaan Produk',
        });
        await expect(mappingDialog).toBeVisible();
        await expect(
            mappingDialog.getByLabel('Jumlah Buffer Pengaman (Opsional)'),
        ).toHaveValue('2');
        await expectNoHorizontalOverflow(page, 'dialog');
        await page.keyboard.press('Escape');
        await expect(mappingDialog).toBeHidden();
    });
});
