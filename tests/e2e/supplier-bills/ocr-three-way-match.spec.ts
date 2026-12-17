import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    accountId,
    apiGet,
    getFiscalYearId,
    sendJson,
    toNumber,
} from '../business-flows/helpers';
import { expectResponseOk, login, searchAndWaitForApi } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

const RESET_DEMO_PHP = [
    `$job = \\App\\Models\\SupplierBillOcrJob::query()`,
    `    ->where('source_path', 'like', 'ap-ocr/documents/demo-ocr-%-0001.pdf')`,
    `    ->first();`,
    `$invoice = is_array($job?->extracted_payload_json)`,
    `    ? ($job->extracted_payload_json['supplier_invoice_number'] ?? null)`,
    `    : null;`,
    `$bills = \\App\\Models\\SupplierBill::query()`,
    `    ->where(function ($query) use ($invoice) {`,
    `        $query->where('notes', 'like', 'E2E-OCR-3WM-%');`,
    `        if (is_string($invoice) && $invoice !== '') {`,
    `            $query->orWhere('supplier_invoice_number', $invoice);`,
    `        }`,
    `    })->get();`,
    `foreach ($bills as $bill) {`,
    `    \\App\\Models\\SupplierBillMatchException::query()`,
    `        ->where('supplier_bill_id', $bill->id)->delete();`,
    `    \\App\\Models\\SupplierBillItem::query()`,
    `        ->where('supplier_bill_id', $bill->id)->delete();`,
    `    $bill->delete();`,
    `}`,
    `\\App\\Models\\SupplierBillOcrJob::query()`,
    `    ->where('source_path', 'like', 'ap-ocr/documents/e2e-%')->delete();`,
    `\\Illuminate\\Support\\Facades\\Artisan::call('db:seed', [`,
    `    '--class' => \\Database\\Seeders\\DemoApOcrThreeWayMatchSeeder::class,`,
    `    '--force' => true,`,
    `]);`,
].join('\n');

function resetDemo(): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${RESET_DEMO_PHP}`],
        { stdio: 'ignore' },
    );
}

interface OcrJobRow {
    ulid: string;
    status: string;
    source_original_name: string;
    matched_supplier_id: number | null;
    applied_supplier_bill_id: number | null;
    extracted_payload_json: {
        supplier_invoice_number?: string | null;
        vendor_name?: string | null;
        total?: string | null;
        line_items?: unknown[] | null;
    } | null;
}

interface VarianceSource {
    grId: number;
    grUlid: string;
    grItemId: number;
    poId: number;
    poUlid: string;
    poItemId: number;
    productId: number | null;
    unitPrice: number;
    supplierId: number;
    branchId: number;
}

async function openSupplierBills(page: Page): Promise<void> {
    const listed = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') ===
                '/api/supplier-bills',
        { timeout: 30000 },
    );
    await page.goto('/supplier-bills');
    await expectResponseOk(await listed);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
}

async function listOcrJobs(page: Page): Promise<OcrJobRow[]> {
    const body = await apiGet<{ data?: OcrJobRow[] }>(
        page,
        '/api/supplier-bill-ocr-jobs?per_page=50',
    );

    return body.data ?? [];
}

function requireJobByInvoiceSuffix(
    jobs: OcrJobRow[],
    suffix: string,
): OcrJobRow {
    const job = jobs.find((row) =>
        (row.extracted_payload_json?.supplier_invoice_number ?? '').endsWith(
            suffix,
        ),
    );
    expect(job, `seeded OCR job ending with ${suffix}`).toBeTruthy();
    if (!job) {
        throw new Error(`Missing seeded OCR job ending with ${suffix}`);
    }

    return job;
}

async function openOcrDialog(page: Page) {
    const jobsLoaded = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname === '/api/supplier-bill-ocr-jobs',
    );
    await page.getByTestId('supplier-bill-ocr-open').click();
    await expectResponseOk(await jobsLoaded);
    const dialog = page.getByRole('dialog', {
        name: 'Supplier Bill OCR Upload & Prefill',
    });
    await expect(dialog).toBeVisible();

    return dialog;
}

async function openPolicyDialog(page: Page) {
    const policyLoaded = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname === '/api/three-way-match/policy',
    );
    await page.getByTestId('three-way-match-policy-open').click();
    await expectResponseOk(await policyLoaded);
    const dialog = page.getByRole('dialog', {
        name: 'Three-Way Match Policy',
    });
    await expect(dialog).toBeVisible();

    return dialog;
}

async function configureStrictHoldPolicy(page: Page): Promise<void> {
    const dialog = await openPolicyDialog(page);
    await dialog.locator('#three-way-qty-tolerance').fill('0');
    await dialog.locator('#three-way-price-tolerance').fill('0');
    await dialog.locator('#three-way-amount-tolerance').fill('0');
    await dialog.locator('#three-way-action-on-variance').click();
    await page.getByRole('option', { name: 'Hold for approval' }).click();
    const activeSwitch = dialog.locator('#three-way-is-active');
    if ((await activeSwitch.getAttribute('aria-checked')) !== 'true') {
        await activeSwitch.click();
    }

    const saved = page.waitForResponse(
        (response) =>
            response.request().method() === 'PUT' &&
            new URL(response.url()).pathname === '/api/three-way-match/policy',
    );
    await dialog.getByRole('button', { name: 'Save Policy' }).click();
    const response = await saved;
    expect(response.status()).toBe(200);
    const body = (await response.json()) as {
        data: { is_active: boolean; action_on_variance: string };
    };
    expect(body.data.is_active).toBe(true);
    expect(body.data.action_on_variance).toBe('hold_for_approval');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
}

async function pickVarianceSource(page: Page): Promise<VarianceSource> {
    const seededBills = await apiGet<{
        data?: Array<{ ulid: string; bill_number: string | null }>;
    }>(page, '/api/supplier-bills?search=700001&per_page=10');
    const seededDraft = (seededBills.data ?? []).find((row) =>
        (row.bill_number ?? '').endsWith('700001'),
    );
    let skipGrId: number | null = null;
    let skipPoItemId: number | null = null;

    if (seededDraft) {
        const detail = await apiGet<{
            data: {
                goods_receipt?: { id: number } | null;
                items?: Array<{ purchase_order_item_id?: number | null }>;
            };
        }>(page, `/api/supplier-bills/${seededDraft.ulid}`);
        skipGrId = detail.data.goods_receipt?.id ?? null;
        skipPoItemId = detail.data.items?.[0]?.purchase_order_item_id ?? null;
    }

    const warehouses = await apiGet<{
        data?: Array<{ id: number; branch_id: number }>;
    }>(page, '/api/warehouses?per_page=100');
    const branchByWarehouse = new Map(
        (warehouses.data ?? []).map((row) => [row.id, row.branch_id]),
    );

    const receipts = await apiGet<{
        data?: Array<{
            id: number;
            ulid: string;
            status: string;
            purchase_order?: {
                id: number;
                ulid: string;
                supplier?: { id: number } | null;
            } | null;
            warehouse?: { id: number } | null;
        }>;
    }>(page, '/api/goods-receipts?per_page=100');

    for (const receipt of receipts.data ?? []) {
        if (receipt.status !== 'confirmed' || !receipt.purchase_order?.ulid) {
            continue;
        }
        if (skipGrId !== null && receipt.id === skipGrId) {
            continue;
        }

        const gr = await apiGet<{
            data: {
                id: number;
                ulid: string;
                items: Array<{
                    id: number;
                    purchase_order_item_id: number | null;
                    product?: { id: number | null } | null;
                    quantity_accepted: string;
                }>;
            };
        }>(page, `/api/goods-receipts/${receipt.ulid}`);
        const grItem = gr.data.items.find(
            (item) =>
                item.purchase_order_item_id !== null &&
                toNumber(item.quantity_accepted) >= 1,
        );

        if (!grItem || grItem.purchase_order_item_id === null) {
            continue;
        }
        if (
            skipPoItemId !== null &&
            grItem.purchase_order_item_id === skipPoItemId
        ) {
            continue;
        }

        const po = await apiGet<{
            data: {
                id: number;
                ulid: string;
                status: string;
                supplier?: { id: number } | null;
                warehouse?: { id: number } | null;
                items: Array<{
                    id: number;
                    product?: { id: number | null } | null;
                    unit_price: string;
                }>;
            };
        }>(page, `/api/purchase-orders/${receipt.purchase_order.ulid}`);
        const poItem = po.data.items.find(
            (item) => item.id === grItem.purchase_order_item_id,
        );

        if (!poItem) {
            continue;
        }
        if (
            !['confirmed', 'partially_received', 'fully_received'].includes(
                po.data.status,
            )
        ) {
            continue;
        }

        const warehouseId = po.data.warehouse?.id ?? receipt.warehouse?.id ?? 0;
        const branchId = branchByWarehouse.get(warehouseId) ?? 0;
        const supplierId =
            po.data.supplier?.id ?? receipt.purchase_order.supplier?.id ?? 0;

        if (branchId === 0 || supplierId === 0) {
            continue;
        }

        return {
            grId: gr.data.id,
            grUlid: gr.data.ulid,
            grItemId: grItem.id,
            poId: po.data.id,
            poUlid: po.data.ulid,
            poItemId: poItem.id,
            productId: grItem.product?.id ?? poItem.product?.id ?? null,
            unitPrice: toNumber(poItem.unit_price),
            supplierId,
            branchId,
        };
    }

    throw new Error(
        'No confirmed goods receipt item available for variance test',
    );
}

test.describe('AP OCR and 3-way match UI (desktop 1440x900)', () => {
    test.use({ viewport: { width: 1440, height: 900 }, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'en'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test.afterEach(() => {
        resetDemo();
    });

    test('reviews seeded OCR jobs and creates a draft bill from a matched job', async ({
        page,
    }) => {
        test.setTimeout(120000);

        const jobs = await listOcrJobs(page);
        const matchedJob = requireJobByInvoiceSuffix(jobs, '/0412');
        const unmatchedJob = requireJobByInvoiceSuffix(jobs, '/0287');

        await openSupplierBills(page);
        const dialog = await openOcrDialog(page);

        const matchedCard = dialog.getByTestId(`ocr-job-${matchedJob.ulid}`);
        await expect(matchedCard).toBeVisible();
        await expect(matchedCard).toContainText(
            matchedJob.source_original_name,
        );
        await expect(matchedCard).toContainText('Completed');
        await expect(matchedCard).toContainText(
            matchedJob.extracted_payload_json?.vendor_name ?? '',
        );
        await expect(matchedCard).toContainText(
            matchedJob.extracted_payload_json?.supplier_invoice_number ?? '',
        );

        const unmatchedCard = dialog.getByTestId(
            `ocr-job-${unmatchedJob.ulid}`,
        );
        await expect(unmatchedCard).toBeVisible();
        await expect(unmatchedCard).toContainText(
            'No supplier matched automatically',
        );
        await expect(unmatchedCard.getByRole('combobox')).toBeVisible();

        const createResponsePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/supplier-bill-ocr-jobs/${matchedJob.ulid}/create-draft-bill`,
        );
        const listRefreshPromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === '/api/supplier-bills',
        );
        await matchedCard
            .getByRole('button', { name: 'Create Draft Bill' })
            .click();
        const createResponse = await createResponsePromise;
        expect(createResponse.status()).toBe(201);
        const created = (
            (await createResponse.json()) as {
                data: {
                    ulid: string;
                    bill_number: string;
                    status: string;
                    amount_due: string;
                };
            }
        ).data;
        expect(created.status).toBe('draft');
        expect(created.amount_due).toBe('0.00');
        expect(created.ulid).toMatch(/^[0-9a-z]{26}$/);
        await expectResponseOk(await listRefreshPromise);
        await expect(dialog).toBeHidden();

        await searchAndWaitForApi(
            page,
            page.getByPlaceholder(/search/i),
            created.bill_number,
            '/api/supplier-bills',
        );
        const row = page
            .locator('tbody tr')
            .filter({ hasText: created.bill_number })
            .first();
        await expect(row).toBeVisible();
        await expect(row).toContainText('Draft');
    });

    test('configures 3-way match policy, shows pending approval badge, and enforces SoD on variance override', async ({
        page,
    }) => {
        test.setTimeout(120000);

        const source = await pickVarianceSource(page);
        const fiscalYearId = await getFiscalYearId(page);
        const expenseId = await accountId(page, '51000');
        const today = new Date().toISOString().slice(0, 10);

        await openSupplierBills(page);
        await configureStrictHoldPolicy(page);

        const created = await sendJson(page, 'POST', '/api/supplier-bills', {
            supplier_id: source.supplierId,
            branch_id: source.branchId,
            fiscal_year_id: fiscalYearId,
            purchase_order_id: source.poId,
            goods_receipt_id: source.grId,
            bill_date: today,
            due_date: today,
            currency: 'IDR',
            status: 'draft',
            notes: 'E2E-OCR-3WM-VARIANCE',
            items: [
                {
                    account_id: expenseId,
                    product_id: source.productId,
                    purchase_order_item_id: source.poItemId,
                    goods_receipt_item_id: source.grItemId,
                    description: 'E2E three-way match variance',
                    quantity: 1,
                    unit_price: source.unitPrice * 1.5,
                    discount_percent: 0,
                    tax_percent: 0,
                },
            ],
        });
        expect(created.status).toBe(201);
        const bill = created.json.data as {
            ulid: string;
            bill_number: string;
        };

        const confirmed = await sendJson(
            page,
            'PUT',
            `/api/supplier-bills/${bill.ulid}`,
            { status: 'confirmed' },
        );
        expect(confirmed.status).toBe(200);
        expect((confirmed.json.data as { status: string }).status).toBe(
            'pending_match_approval',
        );

        await searchAndWaitForApi(
            page,
            page.getByPlaceholder(/search/i),
            bill.bill_number,
            '/api/supplier-bills',
        );
        const row = page
            .locator('tbody tr')
            .filter({ hasText: bill.bill_number })
            .first();
        await expect(row).toBeVisible();
        await expect(row).toContainText(/Pending match approval/i);

        await row.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'View' }).click();
        const viewDialog = page.getByRole('dialog', {
            name: 'Supplier Bill Details',
        });
        await expect(viewDialog).toBeVisible();
        await expect(viewDialog).toContainText(/Pending match approval/i);
        await page.keyboard.press('Escape');
        await expect(viewDialog).toBeHidden();

        const pendingBillsLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === '/api/supplier-bills' &&
                new URL(response.url()).searchParams.get('per_page') === '100',
        );
        await page.getByTestId('three-way-match-exceptions-open').click();
        await expectResponseOk(await pendingBillsLoaded);
        const matchDialog = page.getByRole('dialog', {
            name: 'Three-Way Match Exceptions',
        });
        await expect(matchDialog).toBeVisible();
        const pendingBillChoice = matchDialog.getByTestId(
            `match-pending-bill-${bill.ulid}`,
        );
        await expect(pendingBillChoice).toContainText(bill.bill_number);

        const exceptionsLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    `/api/supplier-bills/${bill.ulid}/match-exceptions`,
        );
        await pendingBillChoice.click();
        await expectResponseOk(await exceptionsLoaded);
        await expect(matchDialog).toContainText('Price variance');
        await expect(matchDialog).toContainText(bill.bill_number);

        await matchDialog
            .locator('#three-way-override-reason')
            .fill('Koreksi harga pemasok disetujui untuk pembelian mendesak');
        const approvePromise = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/supplier-bills/${bill.ulid}/approve-match-variance`,
        );
        await matchDialog
            .getByRole('button', { name: 'Approve Variance' })
            .click();
        const approveResponse = await approvePromise;
        expect(approveResponse.status()).toBe(422);
        const approveBody = (await approveResponse.json()) as {
            error_code?: string;
        };
        expect(approveBody.error_code).toBe('three_way_match.sod_violation');
        await expect(matchDialog.getByRole('alert')).toContainText(
            'cannot approve their own',
        );
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`AP OCR and 3-way match UI mobile 390x844 (${scheme})`, () => {
        test.use({
            viewport: { width: 390, height: 844 },
            hasTouch: true,
            colorScheme: scheme,
        });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'en'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test.afterEach(() => {
            resetDemo();
        });

        test('keeps supplier bills page and dialogs within viewport', async ({
            page,
        }) => {
            await openSupplierBills(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');

            const expectNoHorizontalOverflow = async () => {
                const overflow = await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth -
                        document.documentElement.clientWidth,
                );
                expect(
                    overflow,
                    'no horizontal page overflow at 390x844',
                ).toBeLessThanOrEqual(1);
            };

            await expectNoHorizontalOverflow();

            const toolbar = page.getByTestId('data-table-toolbar');
            await expect(toolbar).toBeVisible();
            const toolbarOverflow = await toolbar.evaluate(
                (element) => element.scrollWidth - element.clientWidth,
            );
            expect(toolbarOverflow).toBeLessThanOrEqual(1);

            const ocrDialog = await openOcrDialog(page);
            await expect(ocrDialog).toBeVisible();
            await expectNoHorizontalOverflow();
            const ocrOverflow = await ocrDialog.evaluate(
                (element) => element.scrollWidth - element.clientWidth,
            );
            expect(ocrOverflow).toBeLessThanOrEqual(1);
            await page.keyboard.press('Escape');
            await expect(ocrDialog).toBeHidden();

            const policyDialog = await openPolicyDialog(page);
            await expect(policyDialog).toBeVisible();
            await expectNoHorizontalOverflow();
            const policyOverflow = await policyDialog.evaluate(
                (element) => element.scrollWidth - element.clientWidth,
            );
            expect(policyOverflow).toBeLessThanOrEqual(1);
            await page.keyboard.press('Escape');
            await expect(policyDialog).toBeHidden();
        });
    });
}
