import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import { expectResponseOk, login, searchAndWaitForApi } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

type VarianceFixture = {
    orderNumber: string;
    productName: string;
    ulid: string;
};

type StockVarianceFixtures = {
    suffix: string;
    first: VarianceFixture;
    second: VarianceFixture;
};

const FIXTURE_PREFIX = 'E2E-VAR';

/**
 * Membuat dua baris `PosStockVariance` berstatus `pending_review` milik perusahaan/cabang admin.
 * Spec ini mandiri: tidak bergantung pada urutan seed demo maupun data statis, dan idempoten
 * karena setiap run memakai suffix ULID baru.
 *
 * Varians kedua sengaja diberi stok masuk (`StockMovement` inbound) agar dapat direkonsiliasi
 * lewat mode replenishment (Stock Transfer) tanpa memotong stok fiktif.
 */
function seedStockVariances(): StockVarianceFixtures {
    const php = [
        `$suffix = strtoupper(substr((string) str()->ulid(), -8));`,
        `$admin = \\App\\Models\\User::query()->where('email', config('app.admin'))->firstOrFail();`,
        `$employee = \\App\\Models\\Employee::query()->where('user_id', $admin->id)->first();`,
        `$employment = $employee?->currentEmployment;`,
        `$companyId = (int) ($employment?->company_id ?? \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id'));`,
        `$branchId = (int) ($employment?->branch_id ?? \\App\\Models\\Branch::query()->where('company_id', $companyId)->value('id'));`,
        `$warehouse = \\App\\Models\\Warehouse::query()->where('branch_id', $branchId)->firstOrFail();`,
        `$coa = \\App\\Models\\CoaVersion::query()->where('status', 'active')->orderByDesc('id')->firstOrFail();`,
        `$clearing = \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('code', '21160')->first();`,
        `$drawer = \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('code', '11140')->first()`,
        `    ?? \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('type', 'asset')->whereDoesntHave('children')->firstOrFail();`,
        `if ($clearing !== null) {`,
        `    \\App\\Models\\Setting::query()->updateOrCreate(`,
        `        ['key' => 'pos_inventory_shortage_clearing_account_id'],`,
        `        ['group' => 'accounting', 'value' => (string) $clearing->id, 'type' => 'string'],`,
        `    );`,
        `}`,
        `$unit = \\App\\Models\\Unit::factory()->create();`,
        `$terminal = \\App\\Models\\PosTerminal::query()->create([`,
        `    'company_id' => $companyId,`,
        `    'branch_id' => $branchId,`,
        `    'warehouse_id' => $warehouse->id,`,
        `    'code' => '${FIXTURE_PREFIX}-KSR-' . $suffix,`,
        `    'name' => 'Kasir ${FIXTURE_PREFIX} ' . $suffix,`,
        `    'cash_drawer_account_id' => $drawer->id,`,
        `    'require_payment_proof' => false,`,
        `    'rounding_step' => 0,`,
        `    'is_active' => true,`,
        `]);`,
        `$shift = \\App\\Models\\PosShift::query()->create([`,
        `    'company_id' => $companyId,`,
        `    'branch_id' => $branchId,`,
        `    'warehouse_id' => $warehouse->id,`,
        `    'pos_terminal_id' => $terminal->id,`,
        `    'shift_number' => 'SFT-${FIXTURE_PREFIX}-' . $suffix,`,
        `    'cashier_user_id' => $admin->id,`,
        `    'opened_at' => now(),`,
        `    'status' => \\App\\Models\\PosShift::STATUS_OPEN,`,
        `    'client_idempotency_key' => 'shift-${FIXTURE_PREFIX}-' . $suffix,`,
        `]);`,
        `$make = function (string $label, string $productName, string $shortage, bool $withInboundStock) use ($companyId, $branchId, $warehouse, $unit, $terminal, $shift, $admin): array {`,
        `    $product = \\App\\Models\\Product::factory()->create([`,
        `        'branch_id' => $branchId,`,
        `        'unit_id' => $unit->id,`,
        `        'code' => 'PRD-' . strtoupper(substr(md5($productName . microtime(true)), 0, 10)),`,
        `        'name' => $productName,`,
        `        'selling_price' => '100000.00',`,
        `        'cost' => '5000.00',`,
        `        'tracking_mode' => \\App\\Models\\Product::TRACKING_NONE,`,
        `        'status' => 'active',`,
        `    ]);`,
        `    $quantity = bcadd($shortage, '1.00', 2);`,
        `    $unitCost = '5000.00';`,
        `    if ($withInboundStock) {`,
        `        \\App\\Models\\StockMovement::query()->create([`,
        `            'product_id' => $product->id,`,
        `            'warehouse_id' => $warehouse->id,`,
        `            'movement_type' => 'goods_receipt',`,
        `            'quantity_in' => '5.00',`,
        `            'quantity_out' => '0.00',`,
        `            'balance_after' => '5.00',`,
        `            'unit_cost' => $unitCost,`,
        `            'average_cost_after' => $unitCost,`,
        `            'reference_number' => 'GR-${FIXTURE_PREFIX}-' . $label,`,
        `            'moved_at' => now()->subMinute(),`,
        `            'created_by' => $admin->id,`,
        `        ]);`,
        `    }`,
        `    $order = \\App\\Models\\PosOrder::query()->create([`,
        `        'company_id' => $companyId,`,
        `        'branch_id' => $branchId,`,
        `        'warehouse_id' => $warehouse->id,`,
        `        'pos_terminal_id' => $terminal->id,`,
        `        'pos_shift_id' => $shift->id,`,
        `        'order_number' => 'POS-${FIXTURE_PREFIX}-' . $label,`,
        `        'client_idempotency_key' => 'pos-${FIXTURE_PREFIX}-' . $label,`,
        `        'cashier_user_id' => $admin->id,`,
        `        'tax_treatment' => \\App\\Models\\PosOrder::TAX_TREATMENT_DIGUNGGUNG,`,
        `        'transacted_at' => now()->subMinutes(10),`,
        `        'effective_posting_date' => now()->toDateString(),`,
        `        'tax_period_year' => (int) now()->year,`,
        `        'tax_period_month' => (int) now()->month,`,
        `        'tax_status' => \\App\\Models\\PosOrder::TAX_STATUS_READY,`,
        `        'status' => \\App\\Models\\PosOrder::STATUS_COMPLETED,`,
        `        'stock_reconciliation_status' => \\App\\Models\\PosOrder::STOCK_SHORTAGE_PENDING,`,
        `        'subtotal' => bcmul($quantity, '100000.00', 2),`,
        `        'grand_total' => bcmul($quantity, '100000.00', 2),`,
        `        'paid_total' => bcmul($quantity, '100000.00', 2),`,
        `        'cogs_total' => bcmul('1.00', $unitCost, 2),`,
        `    ]);`,
        `    $item = \\App\\Models\\PosOrderItem::query()->create([`,
        `        'pos_order_id' => $order->id,`,
        `        'product_id' => $product->id,`,
        `        'unit_id' => $unit->id,`,
        `        'quantity' => $quantity,`,
        `        'allocated_quantity' => '1.00',`,
        `        'shortage_quantity' => $shortage,`,
        `        'unit_price' => '100000.00',`,
        `        'line_total' => bcmul($quantity, '100000.00', 2),`,
        `        'unit_cost_snapshot' => $unitCost,`,
        `        'lot_reconciliation_status' => \\App\\Models\\PosOrderItem::LOT_NOT_APPLICABLE,`,
        `    ]);`,
        `    $variance = \\App\\Models\\PosStockVariance::query()->create([`,
        `        'company_id' => $companyId,`,
        `        'branch_id' => $branchId,`,
        `        'warehouse_id' => $warehouse->id,`,
        `        'pos_order_id' => $order->id,`,
        `        'pos_order_item_id' => $item->id,`,
        `        'product_id' => $product->id,`,
        `        'tracking_mode' => \\App\\Models\\Product::TRACKING_NONE,`,
        `        'shortage_quantity' => $shortage,`,
        `        'provisional_unit_cost' => $unitCost,`,
        `        'provisional_cogs_amount' => bcmul($shortage, $unitCost, 2),`,
        `        'status' => \\App\\Models\\PosStockVariance::STATUS_PENDING_REVIEW,`,
        `        'notes' => 'Offline POS sync shortage awaiting reconciliation.',`,
        `    ]);`,
        `    return ['orderNumber' => $order->order_number, 'productName' => $product->name, 'ulid' => $variance->ulid];`,
        `};`,
        `$first = $make('A-' . $suffix, 'Kopi Susu ${FIXTURE_PREFIX} ' . $suffix, '2.00', false);`,
        `$second = $make('B-' . $suffix, 'Teh Melati ${FIXTURE_PREFIX} ' . $suffix, '3.00', true);`,
        `echo json_encode(['suffix' => $suffix, 'first' => $first, 'second' => $second]);`,
    ].join('\n');

    const runner = resolveArtisanRunner();
    const output = execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
    const line = output
        .split('\n')
        .map((entry) => entry.trim())
        .filter((entry) => entry.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error(`Could not create stock variance fixtures: ${output}`);
    }

    return JSON.parse(line) as StockVarianceFixtures;
}

const SEARCH_PLACEHOLDER = 'Search order number, product code, or name...';

/**
 * Membuka antrean lalu mencari suffix unik run ini agar tahan paginasi saat seeder demo
 * menambah banyak varians lain.
 */
async function searchQueue(page: Page, term: string) {
    await page.goto('/pos/variances');
    await expect(page).toHaveTitle(/POS Stock Variances/);

    await searchAndWaitForApi(
        page,
        page.getByPlaceholder(SEARCH_PLACEHOLDER),
        term,
        (url) => {
            if (!url.includes('/api/pos/stock-variances')) {
                return false;
            }

            return new URL(url).searchParams.get('search') === term;
        },
    );
}

async function openFilters(page: Page) {
    await page.getByTestId('filter-button').click();

    return page.getByRole('dialog', { name: 'Filters' });
}

async function applyStatusFilter(page: Page, label: string) {
    const dialog = await openFilters(page);
    await dialog.getByRole('combobox').first().click();
    await page.getByRole('option', { name: label, exact: true }).click();

    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            response.url().includes('/api/pos/stock-variances') &&
            new URL(response.url()).searchParams.has('status'),
    );

    await dialog.getByRole('button', { name: 'Apply Filters' }).click();
    await expect(dialog).toBeHidden();
    await expectResponseOk(await responsePromise);
}

test.describe.serial('POS Stock Variances', () => {
    let fixtures!: StockVarianceFixtures;

    test.beforeAll(() => {
        fixtures = seedStockVariances();
    });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('reconciles a pending variance in stocktake-absorbed mode', async ({
        page,
    }) => {
        await searchQueue(page, fixtures.suffix);

        const firstRow = page
            .getByRole('row')
            .filter({ hasText: fixtures.first.orderNumber });
        const secondRow = page
            .getByRole('row')
            .filter({ hasText: fixtures.second.orderNumber });

        await expect(firstRow).toBeVisible();
        await expect(secondRow).toBeVisible();
        await expect(firstRow).toContainText(fixtures.first.productName);
        await expect(firstRow).toContainText('Pending Review');
        await expect(firstRow).toContainText('Tax ready');

        await firstRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Reconcile' }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Reconcile Stock Variance',
        });
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText(fixtures.first.orderNumber);
        await expect(dialog).toContainText('Stocktake-Absorbed Mode');
        await expect(dialog).toContainText('Tax status');

        await dialog
            .getByLabel('Notes')
            .fill('Selisih fisik sudah diserap opname rak (E2E).');

        const responsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/api/pos/stock-variances/') &&
                response.url().endsWith('/reconcile') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Post Reconciliation' })
            .click();
        await expectResponseOk(await responsePromise);

        await expect(dialog).toBeHidden();
        await expect(firstRow).toContainText('Resolved: Stocktake Absorbed');
        await expect(secondRow).toContainText('Pending Review');
    });

    test('filters the queue by reconciliation status', async ({ page }) => {
        await searchQueue(page, fixtures.suffix);

        const firstRow = page
            .getByRole('row')
            .filter({ hasText: fixtures.first.orderNumber });
        const secondRow = page
            .getByRole('row')
            .filter({ hasText: fixtures.second.orderNumber });

        await expect(firstRow).toContainText('Resolved: Stocktake Absorbed');

        await applyStatusFilter(page, 'Pending Review');
        await expect(secondRow).toBeVisible();
        await expect(firstRow).toHaveCount(0);

        await applyStatusFilter(page, 'Resolved: Stocktake Absorbed');
        await expect(firstRow).toBeVisible();
        await expect(secondRow).toHaveCount(0);
    });

    test('reconciles via replenishment stock transfer and keeps the radio checked', async ({
        page,
    }) => {
        await searchQueue(page, fixtures.suffix);

        const secondRow = page
            .getByRole('row')
            .filter({ hasText: fixtures.second.orderNumber });

        await expect(secondRow).toBeVisible();
        await expect(secondRow).toContainText('Pending Review');

        await secondRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Reconcile' }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Reconcile Stock Variance',
        });
        await expect(dialog).toBeVisible();

        const replenishmentRadio = dialog.locator(
            '#pos-variance-mode-replenishment',
        );
        const stocktakeRadio = dialog.locator('#pos-variance-mode-stocktake');

        await expect(stocktakeRadio).toHaveAttribute('aria-checked', 'true');

        await replenishmentRadio.click();
        await expect(replenishmentRadio).toHaveAttribute(
            'aria-checked',
            'true',
        );

        await dialog.getByRole('button', { name: 'Stock Transfer' }).click();
        await expect(replenishmentRadio).toHaveAttribute(
            'aria-checked',
            'true',
        );
        await expect(stocktakeRadio).toHaveAttribute('aria-checked', 'false');

        await dialog
            .getByLabel('Notes')
            .fill('Stok susulan ditransfer dari gudang pusat (E2E).');

        const responsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/api/pos/stock-variances/') &&
                response.url().endsWith('/reconcile') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Post Reconciliation' })
            .click();
        await expectResponseOk(await responsePromise);

        await expect(dialog).toBeHidden();
        await expect(secondRow).toContainText('Resolved: Transfer');
    });
});
