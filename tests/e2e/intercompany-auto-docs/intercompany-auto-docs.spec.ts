import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    login,
    openModule,
    searchAndWaitForApi,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

const ROUTE = '/intercompany-auto-docs';
const API = '/api/intercompany-auto-doc-rules';
const LINKS_API = '/api/intercompany-auto-doc-links';
const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

interface ApiCompany {
    id: number;
    ulid: string;
    code: string;
    name: string;
    is_default: boolean;
}

interface ApiList<T> {
    data: T[];
}

interface World {
    token: string;
    defaultCompany: ApiCompany;
    secondCompany: ApiCompany;
    branchId: number;
    branchName: string;
    supplierId: number;
    supplierName: string;
    customerId: number;
    customerName: string;
    defaultBranchId: number;
    companyCode: string;
    notes: string;
    ruleUlid?: string;
}

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

async function apiRequest<T>(
    page: Page,
    token: string,
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    path: string,
    options: { data?: unknown; companyId?: number } = {},
): Promise<{ status: number; json: T }> {
    const headers: Record<string, string> = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
    };
    if (options.data !== undefined) {
        headers['Content-Type'] = 'application/json';
    }
    if (options.companyId !== undefined) {
        headers['X-Company-Id'] = String(options.companyId);
    }

    const response = await page.request.fetch(path, {
        method,
        headers,
        data: options.data,
    });
    const status = response.status();
    let json: T;
    try {
        json = (await response.json()) as T;
    } catch {
        json = {} as T;
    }
    return { status, json };
}

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
}

async function createWorld(page: Page, token: string): Promise<World> {
    const companies = await apiRequest<ApiList<ApiCompany>>(
        page,
        token,
        'GET',
        '/api/companies?per_page=100',
    );
    expect(companies.status).toBe(200);
    const defaultCompany =
        companies.json.data.find((company) => company.is_default) ??
        companies.json.data[0];
    expect(defaultCompany, 'a default company must exist').toBeTruthy();

    const currencies = await apiRequest<ApiList<{ id: number; code: string }>>(
        page,
        token,
        'GET',
        '/api/currencies?search=IDR&per_page=5',
    );
    expect(currencies.status).toBe(200);
    const idr = currencies.json.data.find(
        (currency) => currency.code === 'IDR',
    );
    expect(idr, 'IDR currency must exist').toBeTruthy();

    const suffix = uniqueSuffix();
    const companyCode = `IC${suffix}`;
    const createdCompany = await apiRequest<{ data: ApiCompany }>(
        page,
        token,
        'POST',
        '/api/companies',
        {
            data: {
                code: companyCode,
                name: `PT Mitra ${suffix}`,
                base_currency_id: idr!.id,
                is_active: true,
            },
        },
    );
    expect(createdCompany.status, JSON.stringify(createdCompany.json)).toBe(
        201,
    );
    const secondCompany = createdCompany.json.data;

    const branchName = `Cabang Mitra ${suffix}`;
    const createdBranch = await apiRequest<{ data: { id: number } }>(
        page,
        token,
        'POST',
        '/api/branches',
        {
            data: { name: branchName },
            companyId: secondCompany.id,
        },
    );
    expect(createdBranch.status, JSON.stringify(createdBranch.json)).toBe(201);
    const branchId = createdBranch.json.data.id;

    const categories = await apiRequest<ApiList<{ id: number }>>(
        page,
        token,
        'GET',
        '/api/supplier-categories?per_page=50',
    );
    expect(categories.status).toBe(200);
    const categoryId = categories.json.data[0]?.id;
    expect(categoryId, 'a supplier category must exist').toBeTruthy();

    const supplierName = `Pemasok Mitra ${suffix}`;
    const createdSupplier = await apiRequest<{ data: { id: number } }>(
        page,
        token,
        'POST',
        '/api/suppliers',
        {
            companyId: secondCompany.id,
            data: {
                name: supplierName,
                email: `supplier.${suffix.toLowerCase()}@example.com`,
                branch_id: branchId,
                category_id: categoryId,
                status: 'active',
            },
        },
    );
    expect(createdSupplier.status, JSON.stringify(createdSupplier.json)).toBe(
        201,
    );
    const supplierId = createdSupplier.json.data.id;

    const customers = await apiRequest<ApiList<{ id: number; name: string }>>(
        page,
        token,
        'GET',
        '/api/customers?per_page=50',
        {
            companyId: defaultCompany!.id,
        },
    );
    expect(customers.status).toBe(200);
    const customer = customers.json.data[0];
    expect(
        customer,
        'a customer must exist for the seller company',
    ).toBeTruthy();

    const defaultBranches = await apiRequest<ApiList<{ id: number }>>(
        page,
        token,
        'GET',
        '/api/branches?per_page=1',
        { companyId: defaultCompany!.id },
    );
    expect(defaultBranches.status).toBe(200);
    const defaultBranchId = defaultBranches.json.data[0]?.id;
    expect(
        defaultBranchId,
        'a branch must exist for the seller company',
    ).toBeTruthy();

    return {
        token,
        defaultCompany: defaultCompany!,
        secondCompany,
        branchId,
        branchName,
        supplierId,
        supplierName,
        customerId: customer!.id,
        customerName: customer!.name,
        defaultBranchId: defaultBranchId!,
        companyCode,
        notes: `Aturan otomatis ${suffix}`,
    };
}

function createGlobalProduct(): { id: number; name: string } {
    const suffix = uniqueSuffix();
    const code = `E2E-GLOBAL-${suffix}`;
    const name = `Produk Global ${suffix}`;
    const runner = resolveArtisanRunner();
    const php = [
        '$unit = \\App\\Models\\Unit::query()->orderBy("id")->first();',
        `$product = \\App\\Models\\Product::factory()->create(["code" => "${code}", "name" => "${name}", "type" => "finished_good", "unit_id" => $unit->id, "branch_id" => null, "status" => "active", "cost" => 1000, "selling_price" => 2000]);`,
        '$product->forceFill(["company_id" => null, "branch_id" => null])->save();',
        'echo json_encode(["id" => $product->id, "name" => $product->name]);',
    ].join(' ');
    const output = execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
    const line = output
        .trim()
        .split(/\r?\n/)
        .filter((value) => value.trim() !== '')
        .pop();
    expect(line, 'tinker must return the global product').toBeTruthy();

    return JSON.parse(line as string) as { id: number; name: string };
}

function confirmPurchaseOrderFixture(poUlid: string): void {
    const runner = resolveArtisanRunner();
    const php = `\\App\\Models\\PurchaseOrder::where('ulid', '${poUlid}')->update(['status' => 'confirmed', 'approved_at' => now()]);`;
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

async function cleanupWorld(
    page: Page,
    world: World | undefined,
): Promise<void> {
    if (!world) return;

    if (world.ruleUlid) {
        const deletedRule = await apiRequest<unknown>(
            page,
            world.token,
            'DELETE',
            `${API}/${world.ruleUlid}`,
        );
        expect([204, 404]).toContain(deletedRule.status);
    }

    const deletedSupplier = await apiRequest<unknown>(
        page,
        world.token,
        'DELETE',
        `/api/suppliers/${world.supplierId}`,
        { companyId: world.secondCompany.id },
    );
    expect([204, 404]).toContain(deletedSupplier.status);

    const deletedBranch = await apiRequest<unknown>(
        page,
        world.token,
        'DELETE',
        `/api/branches/${world.branchId}`,
        { companyId: world.secondCompany.id },
    );
    expect([204, 404]).toContain(deletedBranch.status);

    const deletedCompany = await apiRequest<unknown>(
        page,
        world.token,
        'DELETE',
        `/api/companies/${world.secondCompany.ulid}`,
    );
    if (![204, 404].includes(deletedCompany.status)) {
        const deactivated = await apiRequest<unknown>(
            page,
            world.token,
            'PUT',
            `/api/companies/${world.secondCompany.ulid}`,
            { data: { is_active: false } },
        );
        expect(deactivated.status, JSON.stringify(deactivated.json)).toBe(200);
    }
}

test.describe('Intercompany auto-docs', () => {
    test('lists rules, creates a pairing rule for two companies, views it, and deletes it', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        let world: World | undefined;

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            const token = await page.evaluate(() =>
                localStorage.getItem('api_token'),
            );
            expect(token, 'api_token must exist after login').toBeTruthy();
            world = await createWorld(page, token as string);

            await openModule(page, ROUTE, API);

            await expect(
                page.getByRole('heading', {
                    name: 'Intercompany Auto-Docs',
                    level: 1,
                }),
            ).toBeVisible();
            await expect(
                page.getByRole('tab', { name: 'Pairing Rules' }),
            ).toBeVisible();

            const linksLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === LINKS_API,
            );
            await page.getByRole('tab', { name: 'Mirror History' }).click();
            expect((await linksLoaded).status()).toBe(200);
            await expect(
                page.getByText('No mirrored documents yet.'),
            ).toBeVisible();

            const rulesReloaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === API,
            );
            await page.getByRole('tab', { name: 'Pairing Rules' }).click();
            expect((await rulesReloaded).status()).toBe(200);

            await page.getByTestId('add-button').click();
            const dialog = page.getByRole('dialog', {
                name: 'Add Pairing Rule',
            });
            await expect(dialog).toBeVisible();

            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', {
                    name: 'Buyer Company',
                    exact: true,
                }),
                world.secondCompany.code,
            );
            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', {
                    name: 'Seller Company',
                    exact: true,
                }),
                world.defaultCompany.code,
            );
            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', {
                    name: 'Buyer Supplier',
                    exact: true,
                }),
                world.supplierName,
            );
            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', {
                    name: 'Seller Customer',
                    exact: true,
                }),
                world.customerName,
            );

            const enableSwitch = dialog.getByRole('switch', {
                name: 'Enable this pairing rule',
                exact: true,
            });
            await enableSwitch.click();
            await expect(enableSwitch).toBeChecked();
            await dialog.getByLabel('Notes', { exact: true }).fill(world.notes);

            const listAfterCreate = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === API,
            );
            const createdResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname === API,
            );
            await dialog
                .getByRole('button', { name: 'Add', exact: true })
                .click();
            const created = await createdResponse;
            expect(created.status()).toBe(201);
            const rule = ((await created.json()) as { data: { ulid: string } })
                .data;
            world.ruleUlid = rule.ulid;
            expect(rule.ulid).toMatch(ULID);

            await expect(dialog).toBeHidden();
            expect((await listAfterCreate).status()).toBe(200);

            await searchAndWaitForApi(
                page,
                page.getByTestId('search-input'),
                world.companyCode,
                API,
            );
            const row = page
                .locator('tbody tr')
                .filter({ hasText: world.notes })
                .first();
            await expect(row).toBeVisible();
            await expect(row).toContainText(
                `${world.secondCompany.code} - ${world.secondCompany.name}`,
            );
            await expect(row).toContainText(
                `${world.defaultCompany.code} - ${world.defaultCompany.name}`,
            );
            await expect(row).toContainText('Enabled');

            await row.getByRole('button', { name: 'Actions' }).click();
            await page
                .getByRole('menuitem', { name: 'Edit', exact: true })
                .click();
            const editDialog = page.getByRole('dialog', {
                name: 'Edit Pairing Rule',
            });
            await expect(editDialog).toBeVisible();
            await expect(
                editDialog.getByLabel('Notes', { exact: true }),
            ).toHaveValue(world.notes);
            await expect(
                editDialog.getByRole('combobox', {
                    name: 'Buyer Company',
                    exact: true,
                }),
            ).toContainText(world.secondCompany.code);
            await expect(
                editDialog.getByRole('combobox', {
                    name: 'Seller Customer',
                    exact: true,
                }),
            ).toContainText(world.customerName);
            await editDialog
                .getByRole('button', { name: 'Cancel', exact: true })
                .click();
            await expect(editDialog).toBeHidden();

            await row.getByRole('button', { name: 'Actions' }).click();
            await page
                .getByRole('menuitem', { name: 'Delete', exact: true })
                .click();
            const confirmDialog = page.getByRole('alertdialog', {
                name: 'Delete Pairing Rule',
            });
            await expect(confirmDialog).toBeVisible();

            const listAfterDelete = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === API,
            );
            const deleteResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'DELETE' &&
                    new URL(response.url()).pathname === `${API}/${rule.ulid}`,
            );
            await confirmDialog
                .getByRole('button', { name: 'Delete', exact: true })
                .click();
            expect((await deleteResponse).status()).toBe(204);
            world.ruleUlid = undefined;
            await expect(confirmDialog).toBeHidden();
            expect((await listAfterDelete).status()).toBe(200);
            await expect(
                page.locator('tbody tr').filter({ hasText: world.notes }),
            ).toHaveCount(0);

            expect(errors).toEqual([]);
        } finally {
            await cleanupWorld(page, world);
        }
    });

    test('mirrors a confirmed PO to a draft SO and a sent invoice to a draft supplier bill through the UI', async ({
        page,
    }) => {
        test.setTimeout(180000);

        await login(page, undefined, undefined, { requireDashboard: false });
        const token = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        expect(token, 'api_token must exist after login').toBeTruthy();
        const world = await createWorld(page, token as string);

        const suffix = uniqueSuffix();
        const today = new Date().toISOString().slice(0, 10);
        const dueDate = new Date(Date.now() + 30 * 24 * 60 * 60 * 1000)
            .toISOString()
            .slice(0, 10);

        const createdWarehouse = await apiRequest<{ data: { id: number } }>(
            page,
            token as string,
            'POST',
            '/api/warehouses',
            {
                companyId: world.secondCompany.id,
                data: {
                    branch_id: world.branchId,
                    code: `WH-${suffix}`,
                    name: `Gudang Mitra ${suffix}`,
                },
            },
        );
        expect(
            createdWarehouse.status,
            JSON.stringify(createdWarehouse.json),
        ).toBe(201);
        const buyerWarehouseId = createdWarehouse.json.data.id;

        const globalProduct = createGlobalProduct();
        const units = await apiRequest<ApiList<{ id: number; name: string }>>(
            page,
            token as string,
            'GET',
            '/api/units?search=Buah&per_page=1',
        );
        expect(units.status).toBe(200);
        const unitId = units.json.data[0]?.id;
        expect(unitId, 'a unit must exist').toBeTruthy();

        const accounts = await apiRequest<
            ApiList<{ id: number; code: string }>
        >(page, token as string, 'GET', '/api/accounts?per_page=100');
        expect(accounts.status).toBe(200);
        const account = accounts.json.data.find((row) => row.code === '11110');
        expect(account, 'postable account 11110 must exist').toBeTruthy();

        const fiscalYears = await apiRequest<
            ApiList<{
                id: number;
                status: string;
                start_date: string;
                end_date: string;
            }>
        >(page, token as string, 'GET', '/api/fiscal-years?per_page=50');
        expect(fiscalYears.status).toBe(200);
        const fiscalYear = fiscalYears.json.data.find(
            (row) =>
                row.status === 'open' &&
                row.start_date.slice(0, 10) <= today &&
                row.end_date.slice(0, 10) >= today,
        );
        expect(
            fiscalYear,
            'open fiscal year for today must exist',
        ).toBeTruthy();

        const poResponse = await apiRequest<{
            data: {
                id: number;
                ulid: string;
                po_number: string;
                subtotal: string;
                discount_amount: string;
                tax_amount: string;
                grand_total: string;
            };
        }>(page, token as string, 'POST', '/api/purchase-orders', {
            companyId: world.secondCompany.id,
            data: {
                supplier_id: world.supplierId,
                warehouse_id: buyerWarehouseId,
                order_date: today,
                currency: 'IDR',
                status: 'draft',
                notes: `PO mirror ${suffix}`,
                items: [
                    {
                        product_id: globalProduct.id,
                        unit_id: unitId,
                        quantity: 2,
                        unit_price: 1000,
                        discount_percent: 0,
                        tax_percent: 10,
                    },
                ],
            },
        });
        expect(poResponse.status, JSON.stringify(poResponse.json)).toBe(201);
        const po = poResponse.json.data;
        expect(po.subtotal).toBe('2000.00');
        expect(po.tax_amount).toBe('200.00');
        expect(po.grand_total).toBe('2200.00');
        confirmPurchaseOrderFixture(po.ulid);

        const invoiceResponse = await apiRequest<{
            data: {
                id: number;
                ulid: string;
                invoice_number: string;
                subtotal: string;
                tax_amount: string;
                grand_total: string;
            };
        }>(page, token as string, 'POST', '/api/customer-invoices', {
            data: {
                customer_id: world.customerId,
                branch_id: world.defaultBranchId,
                fiscal_year_id: fiscalYear!.id,
                invoice_date: today,
                due_date: dueDate,
                currency: 'IDR',
                status: 'sent',
                notes: `Invoice mirror ${suffix}`,
                items: [
                    {
                        product_id: globalProduct.id,
                        account_id: account!.id,
                        description: 'Jasa antar perusahaan',
                        quantity: 3,
                        unit_price: 1000,
                        discount_percent: 0,
                        tax_percent: 11,
                    },
                ],
            },
        });
        expect(
            invoiceResponse.status,
            JSON.stringify(invoiceResponse.json),
        ).toBe(201);
        const invoice = invoiceResponse.json.data;
        expect(invoice.subtotal).toBe('3000.00');
        expect(invoice.tax_amount).toBe('330.00');
        expect(invoice.grand_total).toBe('3330.00');

        const ruleResponse = await apiRequest<{ data: { ulid: string } }>(
            page,
            token as string,
            'POST',
            API,
            {
                data: {
                    buyer_company_id: world.secondCompany.id,
                    seller_company_id: world.defaultCompany.id,
                    buyer_branch_id: world.branchId,
                    seller_branch_id: world.defaultBranchId,
                    buyer_supplier_id: world.supplierId,
                    seller_customer_id: world.customerId,
                    buyer_warehouse_id: buyerWarehouseId,
                    seller_warehouse_id: null,
                    is_enabled: true,
                    auto_generate_so_from_po: true,
                    auto_generate_bill_from_invoice: true,
                    notes: world.notes,
                },
            },
        );
        expect(ruleResponse.status, JSON.stringify(ruleResponse.json)).toBe(
            201,
        );
        const ruleUlid = ruleResponse.json.data.ulid;

        await openModule(page, ROUTE, API);
        await searchAndWaitForApi(
            page,
            page.getByTestId('search-input'),
            world.notes,
            API,
        );
        const ruleRow = page
            .locator('tbody tr')
            .filter({ hasText: world.notes })
            .first();
        await expect(ruleRow).toBeVisible();

        await ruleRow.getByRole('button', { name: 'Actions' }).click();
        await page
            .getByRole('menuitem', { name: 'Mirror PO to SO', exact: true })
            .click();
        const poDialog = page.getByRole('dialog', {
            name: 'Mirror Purchase Order to Draft Sales Order',
        });
        await expect(poDialog).toBeVisible();
        await poDialog.locator('#mirror-document-ulid').fill(po.ulid);
        const poMirrorResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `${API}/${ruleUlid}/mirror-purchase-order`,
        );
        await poDialog
            .getByRole('button', {
                name: 'Create Draft Sales Order',
                exact: true,
            })
            .click();
        const poMirrored = await poMirrorResponse;
        expect(poMirrored.status()).toBe(201);
        const poLink = (
            (await poMirrored.json()) as {
                data: {
                    link_ulid: string;
                    target_ulid: string;
                    target_number: string;
                    target_status: string;
                    source_ulid: string;
                };
            }
        ).data;
        expect(poLink.source_ulid).toBe(po.ulid);
        expect(poLink.target_status).toBe('draft');
        expect(poLink.target_number).toMatch(/^SO-/);
        await expect(poDialog).toBeHidden();

        await ruleRow.getByRole('button', { name: 'Actions' }).click();
        await page
            .getByRole('menuitem', {
                name: 'Mirror Invoice to Bill',
                exact: true,
            })
            .click();
        const invoiceDialog = page.getByRole('dialog', {
            name: 'Mirror Customer Invoice to Draft Supplier Bill',
        });
        await expect(invoiceDialog).toBeVisible();
        await invoiceDialog.locator('#mirror-document-ulid').fill(invoice.ulid);
        const invoiceMirrorResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `${API}/${ruleUlid}/mirror-customer-invoice`,
        );
        await invoiceDialog
            .getByRole('button', {
                name: 'Create Draft Supplier Bill',
                exact: true,
            })
            .click();
        const invoiceMirrored = await invoiceMirrorResponse;
        expect(invoiceMirrored.status()).toBe(201);
        const billLink = (
            (await invoiceMirrored.json()) as {
                data: {
                    link_ulid: string;
                    target_ulid: string;
                    target_number: string;
                    target_status: string;
                    source_ulid: string;
                };
            }
        ).data;
        expect(billLink.source_ulid).toBe(invoice.ulid);
        expect(billLink.target_status).toBe('draft');
        expect(billLink.target_number).toMatch(/^BILL-/);
        await expect(invoiceDialog).toBeHidden();

        await ruleRow.getByRole('button', { name: 'Actions' }).click();
        await page
            .getByRole('menuitem', { name: 'Mirror PO to SO', exact: true })
            .click();
        const duplicateDialog = page.getByRole('dialog', {
            name: 'Mirror Purchase Order to Draft Sales Order',
        });
        await expect(duplicateDialog).toBeVisible();
        await duplicateDialog.locator('#mirror-document-ulid').fill(po.ulid);
        const duplicateResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `${API}/${ruleUlid}/mirror-purchase-order`,
        );
        await duplicateDialog
            .getByRole('button', {
                name: 'Create Draft Sales Order',
                exact: true,
            })
            .click();
        expect((await duplicateResponse).status()).toBe(409);
        await expect(duplicateDialog.getByRole('alert')).toContainText(
            'This source document has already been mirrored.',
        );
        await duplicateDialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click();
        await expect(duplicateDialog).toBeHidden();

        const linksLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === LINKS_API,
        );
        await page.getByRole('tab', { name: 'Mirror History' }).click();
        expect((await linksLoaded).status()).toBe(200);

        const poHistoryRow = page
            .locator('tbody tr')
            .filter({ hasText: po.po_number })
            .first();
        await expect(poHistoryRow).toBeVisible();
        await expect(poHistoryRow).toContainText(poLink.target_number);
        const soAnchor = poHistoryRow.getByRole('link', {
            name: poLink.target_number,
        });
        await expect(soAnchor).toBeVisible();
        const soHref = await soAnchor.getAttribute('href');
        expect(soHref).toContain('/sales-orders?');
        expect(soHref).toContain(
            `document_ulid=${encodeURIComponent(poLink.target_ulid)}`,
        );

        const billHistoryRow = page
            .locator('tbody tr')
            .filter({ hasText: invoice.invoice_number })
            .first();
        await expect(billHistoryRow).toBeVisible();
        await expect(billHistoryRow).toContainText(billLink.target_number);
        const billAnchor = billHistoryRow.getByRole('link', {
            name: billLink.target_number,
        });
        await expect(billAnchor).toBeVisible();
        const billHref = await billAnchor.getAttribute('href');
        expect(billHref).toContain('/supplier-bills?');
        expect(billHref).toContain(
            `document_ulid=${encodeURIComponent(billLink.target_ulid)}`,
        );

        const soDetail = await apiRequest<{
            data: {
                status: string;
                company: { id: number } | null;
                customer: { id: number } | null;
                subtotal: string;
                discount_amount: string;
                tax_amount: string;
                grand_total: string;
                items: Array<{ quantity: string; unit_price: string }>;
            };
        }>(
            page,
            token as string,
            'GET',
            `/api/sales-orders/${poLink.target_ulid}`,
        );
        expect(soDetail.status).toBe(200);
        expect(soDetail.json.data).toMatchObject({
            status: 'draft',
            company: { id: world.defaultCompany.id },
            customer: { id: world.customerId },
            subtotal: po.subtotal,
            discount_amount: po.discount_amount,
            tax_amount: po.tax_amount,
            grand_total: po.grand_total,
        });
        expect(soDetail.json.data.items[0]).toMatchObject({
            quantity: '2.00',
            unit_price: '1000.00',
        });

        const billDetail = await apiRequest<{
            data: {
                status: string;
                supplier: { id: number };
                branch: { id: number };
                subtotal: string;
                tax_amount: string;
                grand_total: string;
                amount_due: string;
                items: Array<{ quantity: string; unit_price: string }>;
            };
        }>(
            page,
            token as string,
            'GET',
            `/api/supplier-bills/${billLink.target_ulid}`,
            { companyId: world.secondCompany.id },
        );
        expect(billDetail.status).toBe(200);
        expect(billDetail.json.data).toMatchObject({
            status: 'draft',
            supplier: { id: world.supplierId },
            branch: { id: world.branchId },
            subtotal: invoice.subtotal,
            tax_amount: invoice.tax_amount,
            grand_total: invoice.grand_total,
            amount_due: '0.00',
        });
        expect(billDetail.json.data.items[0]).toMatchObject({
            quantity: '3.00',
            unit_price: '1000.00',
        });
    });
});
