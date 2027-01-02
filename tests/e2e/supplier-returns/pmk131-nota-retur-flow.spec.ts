import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import { apiGet, sendJson } from '../business-flows/helpers';
import { pickLeafAccounts } from '../fixtures/accounting';
import {
    expectResponseOk,
    login,
    openModule,
    searchAndWaitForApi,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

function confirmPurchaseOrderFixture(poUlid: string): void {
    const runner = resolveArtisanRunner();
    const php = `\\App\\Models\\PurchaseOrder::where('ulid', '${poUlid}')->update(['status' => 'confirmed', 'approved_at' => now()]);`;
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
}

test.describe('PMK 131/2024 PO to supplier bill to nota retur', () => {
    test('preserves the PO DPP snapshot through the bill and nota retur after the live tax rule changes', async ({
        page,
    }) => {
        test.setTimeout(240000);
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'en'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });

        const suffix = uniqueSuffix();
        const today = new Date().toISOString().slice(0, 10);
        const groupCode = `PMK-G-${suffix}`;
        const ruleCode = `PMK-R-${suffix}`;
        const noteNumber = `NR-${suffix}`;
        const taxInvoiceNumber = `0400260${String(Date.now()).slice(-10)}`;

        const suppliers = await apiGet<{
            data: Array<{ id: number; name: string }>;
        }>(page, '/api/suppliers?per_page=1');
        const warehouses = await apiGet<{
            data: Array<{ id: number; name: string; branch_id: number }>;
        }>(page, '/api/warehouses?per_page=1');
        const branches = await apiGet<{
            data: Array<{ id: number; name: string }>;
        }>(page, '/api/branches?per_page=100');
        const products = await apiGet<{
            data: Array<{ id: number; name: string }>;
        }>(page, '/api/products?search=Meja%20Kerja%20Eksekutif&per_page=1');
        const units = await apiGet<{
            data: Array<{ id: number; name: string }>;
        }>(page, '/api/units?search=Buah&per_page=1');
        const fiscalYears = await apiGet<{
            data: Array<{
                id: number;
                name: string;
                status: string;
                start_date: string;
                end_date: string;
            }>;
        }>(page, '/api/fiscal-years?per_page=50');
        const [expenseAccount] = await pickLeafAccounts(page, {
            type: 'expense',
        });
        const [assetAccount] = await pickLeafAccounts(page, {
            type: 'asset',
        });

        const supplier = suppliers.data[0];
        const warehouse = warehouses.data[0];
        const branch = branches.data.find(
            (row) => row.id === warehouse.branch_id,
        );
        const product = products.data[0];
        const unit = units.data[0];
        const fiscalYear = fiscalYears.data.find(
            (row) =>
                row.status === 'open' &&
                row.start_date.slice(0, 10) <= today &&
                row.end_date.slice(0, 10) >= today,
        );
        expect(supplier, 'a supplier must exist').toBeTruthy();
        expect(warehouse, 'a warehouse must exist').toBeTruthy();
        expect(branch, 'the warehouse branch must exist').toBeTruthy();
        expect(product, 'Meja Kerja Eksekutif must exist').toBeTruthy();
        expect(unit, 'Buah unit must exist').toBeTruthy();
        expect(
            fiscalYear,
            'an open fiscal year for today must exist',
        ).toBeTruthy();

        const group = await sendJson(page, 'POST', '/api/tax-groups', {
            code: groupCode,
            name: `Grup PMK ${suffix}`,
            tax_category: 'vat',
            description: null,
            is_active: true,
        });
        expect(group.status, JSON.stringify(group.json)).toBe(201);
        const groupId = (group.json.data as { id: number }).id;

        const rule = await sendJson(page, 'POST', '/api/tax-rules', {
            tax_group_id: groupId,
            code: ruleCode,
            name: `PPN Masukan 12% DPP 11/12 ${suffix}`,
            tax_type: 'ppn_input',
            tax_object_code: null,
            rate_percent: '12.0000',
            dpp_basis_type: 'dpp_nilai_lain',
            dpp_multiplier: '0.91666667',
            calculation_formula: null,
            is_inclusive: false,
            is_withholding: false,
            is_creditable: true,
            account_id: assetAccount.id,
            effective_from: '2026-01-01',
            effective_to: null,
            is_active: true,
        });
        expect(rule.status, JSON.stringify(rule.json)).toBe(201);
        const ruleUlid = (rule.json.data as { ulid: string }).ulid;

        // PO via UI with the PMK 131/2024 tax rule.
        await openModule(page, '/purchase-orders', '/api/purchase-orders');
        await page.getByRole('button', { name: /^Add$/i }).first().click();
        const poDialog = page.getByRole('dialog', {
            name: 'Add New Purchase Order',
        });
        await expect(poDialog).toBeVisible();
        await selectAsyncOption(
            page,
            poDialog.getByRole('combobox', { name: 'Supplier', exact: true }),
            supplier.name,
        );
        await selectAsyncOption(
            page,
            poDialog.getByRole('combobox', { name: 'Warehouse', exact: true }),
            warehouse.name,
        );
        await poDialog.getByRole('button', { name: /Add Item/i }).click();
        const poItemDialog = page.getByRole('dialog', { name: /^Add Item$/i });
        await selectAsyncOption(
            page,
            poItemDialog.getByRole('combobox', {
                name: 'Product',
                exact: true,
            }),
            product.name,
        );
        await selectAsyncOption(
            page,
            poItemDialog.getByRole('combobox', { name: 'Unit', exact: true }),
            unit.name,
        );
        await selectAsyncOption(
            page,
            poItemDialog.getByRole('combobox', {
                name: 'Tax Rule',
                exact: true,
            }),
            ruleCode,
        );
        await poItemDialog.getByLabel('Quantity').fill('10');
        await poItemDialog.getByLabel('Unit Price').fill('100000');
        await poItemDialog.getByRole('button', { name: /Save Item/i }).click();
        await expect(poItemDialog).toBeHidden();

        const poCreatedResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/api/purchase-orders',
        );
        await poDialog
            .getByRole('button', { name: 'Add', exact: true })
            .click();
        const poCreated = await poCreatedResponse;
        expect(poCreated.status()).toBe(201);
        const po = (
            (await poCreated.json()) as {
                data: {
                    id: number;
                    ulid: string;
                    po_number: string;
                    subtotal: string;
                    tax_amount: string;
                    grand_total: string;
                    items: Array<{
                        id: number;
                        tax_rule_id: number;
                        tax_percent: string;
                        dpp_multiplier_snapshot: string;
                        dpp_amount: string;
                        tax_amount: string;
                        line_total: string;
                    }>;
                };
            }
        ).data;
        expect(po.subtotal).toBe('1000000.00');
        expect(po.tax_amount).toBe('110000.00');
        expect(po.grand_total).toBe('1110000.00');
        expect(po.items[0]).toMatchObject({
            tax_rule_id: (rule.json.data as { id: number }).id,
            tax_percent: '12.00',
            dpp_multiplier_snapshot: '0.91666667',
            dpp_amount: '916666.67',
            tax_amount: '110000.00',
            line_total: '1110000.00',
        });
        await expect(poDialog).toBeHidden();

        await searchAndWaitForApi(
            page,
            page.getByPlaceholder(/search/i),
            po.po_number,
            '/api/purchase-orders',
        );
        const poRow = page
            .locator('tbody tr')
            .filter({ hasText: po.po_number })
            .first();
        await expect(poRow).toBeVisible();
        await poRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        const poView = page.getByRole('dialog', {
            name: 'Purchase Order Details',
        });
        await expect(poView).toBeVisible();
        await expect(poView).toContainText(ruleCode);
        await expect(poView).toContainText(/916[.,]666/);
        await page.keyboard.press('Escape');
        await expect(poView).toBeHidden();

        confirmPurchaseOrderFixture(po.ulid);
        const receipt = await sendJson(page, 'POST', '/api/goods-receipts', {
            purchase_order_id: po.id,
            warehouse_id: warehouse.id,
            receipt_date: today,
            supplier_delivery_note: `SJ-E2E-${suffix}`,
            status: 'confirmed',
            items: [
                {
                    purchase_order_item_id: po.items[0].id,
                    product_id: product.id,
                    unit_id: unit.id,
                    quantity_received: 10,
                    quantity_accepted: 10,
                    quantity_rejected: 0,
                    unit_price: 100000,
                },
            ],
        });
        expect(receipt.status, JSON.stringify(receipt.json)).toBe(201);
        const grNumber = (receipt.json.data as { gr_number: string }).gr_number;

        // Mutate the live rule through the tax rule edit dialog.
        const rulesLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname === '/api/tax-rules',
        );
        await page.goto('/tax-rules');
        await expectResponseOk(await rulesLoaded);
        await searchAndWaitForApi(
            page,
            page.getByPlaceholder('Search tax rules...'),
            ruleCode,
            '/api/tax-rules',
        );
        const ruleRow = page.locator('tr', { hasText: ruleCode }).first();
        await expect(ruleRow).toBeVisible();
        await ruleRow
            .getByRole('button', { name: 'Actions', exact: true })
            .first()
            .click();
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const ruleDialog = page.getByRole('dialog', {
            name: 'Edit Tax Rule',
        });
        await expect(ruleDialog).toBeVisible();
        await ruleDialog
            .locator('input[name="dpp_multiplier"]')
            .fill('1.00000000');
        const ruleUpdated = page.waitForResponse(
            (response) =>
                response.request().method() === 'PUT' &&
                new URL(response.url()).pathname ===
                    `/api/tax-rules/${ruleUlid}`,
        );
        await ruleDialog.locator('button[type="submit"]').click();
        expect((await ruleUpdated).status()).toBe(200);
        await expect(ruleDialog).toBeHidden();

        const liveRule = await apiGet<{ data: { dpp_multiplier: string } }>(
            page,
            `/api/tax-rules/${ruleUlid}`,
        );
        expect(liveRule.data.dpp_multiplier).toBe('1.00000000');

        // Supplier bill via UI from the PO line; must inherit the PO snapshot, not the live rule.
        await openModule(page, '/supplier-bills', '/api/supplier-bills');
        await page.getByRole('button', { name: 'Add', exact: true }).click();
        const billDialog = page.getByRole('dialog', {
            name: 'Add New Supplier Bill',
        });
        await expect(billDialog).toBeVisible();
        await selectAsyncOption(
            page,
            billDialog.getByRole('combobox', { name: 'Supplier', exact: true }),
            supplier.name,
        );
        await selectAsyncOption(
            page,
            billDialog.getByRole('combobox', { name: 'Branch', exact: true }),
            branch.name,
        );
        await selectAsyncOption(
            page,
            billDialog.getByRole('combobox', {
                name: 'Fiscal Year',
                exact: true,
            }),
            fiscalYear.name,
        );
        await selectAsyncOption(
            page,
            billDialog.getByRole('combobox', {
                name: 'Purchase Order',
                exact: true,
            }),
            po.po_number,
        );
        await billDialog.getByRole('button', { name: 'Add Item' }).click();
        const billItemDialog = page.getByRole('dialog', {
            name: 'Add Item',
        });
        await selectAsyncOption(
            page,
            billItemDialog.getByRole('combobox', {
                name: 'PO Item',
                exact: true,
            }),
            product.name,
        );
        await expect(
            billItemDialog.getByRole('combobox', {
                name: 'Tax Rule',
                exact: true,
            }),
        ).toContainText(ruleCode);
        await selectAsyncOption(
            page,
            billItemDialog.getByRole('combobox', {
                name: 'Account',
                exact: true,
            }),
            expenseAccount.code,
        );
        await billItemDialog.getByRole('button', { name: 'Save Item' }).click();
        await expect(billItemDialog).toBeHidden();

        const billCreatedResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/api/supplier-bills',
        );
        await billDialog
            .getByRole('button', { name: 'Add', exact: true })
            .click();
        const billCreated = await billCreatedResponse;
        expect(billCreated.status()).toBe(201);
        const bill = (
            (await billCreated.json()) as {
                data: {
                    id: number;
                    ulid: string;
                    bill_number: string;
                    subtotal: string;
                    tax_amount: string;
                    grand_total: string;
                    items: Array<{
                        dpp_multiplier_snapshot: string;
                        dpp_amount: string;
                        tax_amount: string;
                    }>;
                };
            }
        ).data;
        expect(bill.subtotal).toBe('1000000.00');
        expect(bill.tax_amount).toBe('110000.00');
        expect(bill.grand_total).toBe('1110000.00');
        expect(bill.items[0]).toMatchObject({
            dpp_multiplier_snapshot: '0.91666667',
            dpp_amount: '916666.67',
            tax_amount: '110000.00',
        });
        await expect(billDialog).toBeHidden();

        await searchAndWaitForApi(
            page,
            page.getByPlaceholder(/search/i),
            bill.bill_number,
            '/api/supplier-bills',
        );
        const billRow = page
            .locator('tbody tr')
            .filter({ hasText: bill.bill_number })
            .first();
        await expect(billRow).toBeVisible();
        await billRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        const billView = page.getByRole('dialog', {
            name: 'Supplier Bill Details',
        });
        await expect(billView).toBeVisible();
        await expect(billView).toContainText(ruleCode);
        await expect(billView).toContainText(/916[.,]666/);
        await expect(billView).toContainText(/110[.,]000/);
        await page.keyboard.press('Escape');
        await expect(billView).toBeHidden();

        await billRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const billEditDialog = page.getByRole('dialog', {
            name: 'Edit Supplier Bill',
        });
        await expect(billEditDialog).toBeVisible();
        await billEditDialog
            .getByRole('combobox', { name: 'Status', exact: true })
            .click();
        await page
            .getByRole('option', { name: 'Confirmed', exact: true })
            .click();
        const billUpdated = page.waitForResponse(
            (response) =>
                response.request().method() === 'PUT' &&
                new URL(response.url()).pathname ===
                    `/api/supplier-bills/${bill.ulid}`,
        );
        await billEditDialog
            .getByRole('button', { name: 'Update', exact: true })
            .click();
        const billUpdatedResponse = await billUpdated;
        expect(billUpdatedResponse.status()).toBe(200);
        const confirmedBill = (
            (await billUpdatedResponse.json()) as {
                data: {
                    status: string;
                    items: Array<{
                        dpp_multiplier_snapshot: string;
                        dpp_amount: string;
                        tax_amount: string;
                    }>;
                };
            }
        ).data;
        expect(confirmedBill.status).toBe('confirmed');
        expect(confirmedBill.items[0]).toMatchObject({
            dpp_multiplier_snapshot: '0.91666667',
            dpp_amount: '916666.67',
            tax_amount: '110000.00',
        });
        await expect(billEditDialog).toBeHidden();

        const taxInvoice = await sendJson(page, 'POST', '/api/tax-invoices', {
            source_type: 'App\\Models\\SupplierBill',
            source_id: bill.id,
            tax_invoice_number: taxInvoiceNumber,
            tax_date: today,
            dpp_idr: '916666.67',
            ppn_idr: '110000.00',
        });
        expect(taxInvoice.status, JSON.stringify(taxInvoice.json)).toBe(201);
        const taxInvoiceUlid = (taxInvoice.json.data as { ulid: string }).ulid;
        const ready = await sendJson(
            page,
            'POST',
            `/api/tax-invoices/${taxInvoiceUlid}/ready`,
            {},
        );
        expect(ready.status, JSON.stringify(ready.json)).toBe(200);

        // Supplier return via UI, confirmed on create.
        await openModule(page, '/supplier-returns', '/api/supplier-returns');
        await page.getByRole('button', { name: /^Add$/i }).first().click();
        const returnDialog = page.getByRole('dialog', {
            name: 'Add New Supplier Return',
        });
        await expect(returnDialog).toBeVisible();
        await returnDialog
            .getByRole('combobox', { name: 'Status', exact: true })
            .click();
        await page
            .getByRole('option', { name: 'Confirmed', exact: true })
            .click();
        await selectAsyncOption(
            page,
            returnDialog.getByRole('combobox', {
                name: 'Purchase Order',
                exact: true,
            }),
            po.po_number,
        );
        await selectAsyncOption(
            page,
            returnDialog.getByRole('combobox', {
                name: 'Goods Receipt',
                exact: true,
            }),
            grNumber,
        );
        await selectAsyncOption(
            page,
            returnDialog.getByRole('combobox', {
                name: 'Supplier',
                exact: true,
            }),
            supplier.name,
        );
        await selectAsyncOption(
            page,
            returnDialog.getByRole('combobox', {
                name: 'Warehouse',
                exact: true,
            }),
            warehouse.name,
        );
        await returnDialog.getByRole('button', { name: 'Add Item' }).click();
        const returnItemDialog = page.getByRole('dialog', {
            name: 'Add Item',
        });
        await selectAsyncOption(
            page,
            returnItemDialog.getByRole('combobox', {
                name: 'GR Item',
                exact: true,
            }),
            product.name,
        );
        await returnItemDialog.getByLabel('Quantity Returned').fill('3');
        await returnItemDialog
            .getByRole('button', { name: 'Save Item' })
            .click();
        await expect(returnItemDialog).toBeHidden();

        const returnCreatedResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname === '/api/supplier-returns',
        );
        await returnDialog
            .getByRole('button', { name: 'Add', exact: true })
            .click();
        const returnCreated = await returnCreatedResponse;
        expect(returnCreated.status()).toBe(201);
        const supplierReturn = (
            (await returnCreated.json()) as {
                data: { ulid: string; return_number: string; status: string };
            }
        ).data;
        expect(supplierReturn.status).toBe('confirmed');
        await expect(returnDialog).toBeHidden();

        await searchAndWaitForApi(
            page,
            page.getByPlaceholder(/search/i),
            supplierReturn.return_number,
            '/api/supplier-returns',
        );
        const returnRow = page
            .locator('tbody tr')
            .filter({ hasText: supplierReturn.return_number })
            .first();
        await expect(returnRow).toContainText('Confirmed');
        const notaLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    `/api/supplier-returns/${supplierReturn.ulid}/nota-retur`,
        );
        await returnRow.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        const returnView = page.getByRole('dialog', {
            name: 'Supplier Return Details',
        });
        await expect(returnView).toBeVisible();
        expect((await notaLoaded).status()).toBe(200);
        const notaSection = page.getByTestId('supplier-return-nota-retur');
        await expect(notaSection).toBeVisible();
        await notaSection.getByTestId('open-create-nota-retur').click();

        const notaDialog = page.getByRole('dialog', {
            name: 'Create purchase return note',
        });
        await expect(notaDialog).toBeVisible();
        await expect(
            notaDialog.getByRole('combobox', {
                name: 'Original tax invoice',
            }),
        ).toContainText(taxInvoiceNumber);
        const preview = notaDialog.getByTestId('nota-retur-preview');
        await expect(preview).toContainText(/275[.,]000/);
        await expect(preview).toContainText(/33[.,]000/);

        await notaDialog.getByLabel('Return note number').fill(noteNumber);
        const notaCreated = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/supplier-returns/${supplierReturn.ulid}/nota-retur`,
        );
        await notaDialog
            .getByRole('button', { name: 'Create', exact: true })
            .click();
        const notaCreatedResponse = await notaCreated;
        expect(notaCreatedResponse.status()).toBe(201);
        expect(
            ((await notaCreatedResponse.json()) as { data: unknown }).data,
        ).toMatchObject({
            direction: 'input',
            document_kind: 'nota_retur',
            dpp_idr: '275000.00',
            ppn_idr: '33000.00',
        });
        await expect(notaDialog).toBeHidden();

        const summary = notaSection.getByTestId('nota-retur-summary');
        await expect(summary).toContainText(noteNumber);
        await expect(summary).toContainText('Draft');
        await expect(summary).toContainText(/275[.,]000/);
        await expect(summary).toContainText(/33[.,]000/);
        await expect(
            notaSection.getByTestId('open-create-nota-retur'),
        ).toBeHidden();

        const finalRule = await apiGet<{ data: { dpp_multiplier: string } }>(
            page,
            `/api/tax-rules/${ruleUlid}`,
        );
        expect(finalRule.data.dpp_multiplier).toBe('1.00000000');

        const finalPo = await apiGet<{
            data: {
                items: Array<{
                    dpp_multiplier_snapshot: string;
                    dpp_amount: string;
                }>;
            };
        }>(page, `/api/purchase-orders/${po.ulid}`);
        expect(finalPo.data.items[0]).toMatchObject({
            dpp_multiplier_snapshot: '0.91666667',
            dpp_amount: '916666.67',
        });

        const finalBill = await apiGet<{
            data: {
                items: Array<{
                    dpp_multiplier_snapshot: string;
                    dpp_amount: string;
                    tax_amount: string;
                }>;
            };
        }>(page, `/api/supplier-bills/${bill.ulid}`);
        expect(finalBill.data.items[0]).toMatchObject({
            dpp_multiplier_snapshot: '0.91666667',
            dpp_amount: '916666.67',
            tax_amount: '110000.00',
        });
    });
});
