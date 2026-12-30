import { expect, test, type Locator, type Page } from '@playwright/test';

import { expectResponseOk, login } from '../helpers';
import {
    generateModuleTests,
    ModuleTestConfig,
} from '../shared-test-factories';
import {
    createPurchaseOrder,
    editPurchaseOrder,
    searchPurchaseOrder,
} from './helpers';

async function getFirstAsyncOption(page: Page, url: string) {
    return page.evaluate(async (endpoint) => {
        const apiToken = localStorage.getItem('api_token') || '';
        const separator = endpoint.includes('?') ? '&' : '?';
        const response = await fetch(`${endpoint}${separator}per_page=1`, {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${apiToken}`,
            },
        });
        const payload = await response.json();
        const rows = payload.data || payload;
        const [firstRow] = rows;

        return {
            id: String(firstRow.id),
            name: String(firstRow.name),
        };
    }, url);
}

async function selectAsyncOption(
    page: Page,
    container: Page | Locator,
    label: string,
    optionName: string,
) {
    await container.getByRole('combobox', { name: label }).click();
    const escapedOptionName = optionName.replaceAll(
        /[.*+?^${}()|[\]\\]/g,
        String.raw`\$&`,
    );
    const optionPattern = new RegExp(escapedOptionName, 'i');

    // The list only holds the 50 newest rows, so a seeded option must be searched for.
    const picker = page.getByRole('dialog').last();
    await picker.getByPlaceholder('Search...').fill(optionName);
    const option = picker
        .locator('ul[aria-busy] button')
        .filter({ hasText: optionPattern })
        .first();

    await expect(option).toBeVisible();
    await option.click();
}

const config: ModuleTestConfig = {
    entityName: 'Purchase Order',
    entityNamePlural: 'Purchase Orders',
    route: '/purchase-orders',
    apiPath: '/api/purchase-orders',
    exportApiPath: '/api/purchase-orders/export',
    createEntity: createPurchaseOrder,
    searchEntity: searchPurchaseOrder,
    editEntity: editPurchaseOrder,
    editUpdates: { po_number: `PO-E2E-UPDATED-${Date.now()}` },
    expectedExportColumns: [
        'ID',
        'PO Number',
        'Supplier',
        'Warehouse',
        'Order Date',
        'Expected Delivery Date',
        'Payment Terms',
        'Currency',
        'Status',
        'Subtotal',
        'Tax Amount',
        'Discount Amount',
        'Grand Total',
        'Notes',
        'Created At',
    ],
    sortableColumns: [
        'PO Number',
        'Supplier',
        'Order Date',
        'Status',
        'Grand Total',
    ],
    viewType: 'dialog',
    viewDialogTitle: 'Purchase Order Details',
};

test.describe('Purchase Orders Module', () => {
    generateModuleTests(config);

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const listResponse = page.waitForResponse((response) =>
            response.url().includes('/api/purchase-orders'),
        );
        await page.goto('/purchase-orders');
        await expectResponseOk(await listResponse);
    });

    test('add dialog starts with empty items and add item opens a dedicated dialog', async ({
        page,
    }) => {
        await page.getByRole('button', { name: /^Add$/i }).first().click();

        const dialog = page.getByRole('dialog', {
            name: /Add New Purchase Order/i,
        });
        const addItemButton = dialog.getByRole('button', { name: /Add Item/i });

        await expect(dialog.getByText('No items added yet.')).toBeVisible();
        await expect(addItemButton.locator('svg')).toBeVisible();

        await addItemButton.click();

        await expect(
            page.getByRole('dialog', { name: /^Add Item$/i }),
        ).toBeVisible();
    });

    test('add dialog item table shows product and unit names after saving item dialog', async ({
        page,
    }) => {
        const [product, unit] = await Promise.all([
            getFirstAsyncOption(
                page,
                '/api/products?search=Meja%20Kerja%20Eksekutif',
            ),
            getFirstAsyncOption(page, '/api/units?search=Buah'),
        ]);

        await page.getByRole('button', { name: /^Add$/i }).first().click();

        const purchaseOrderDialog = page.getByRole('dialog', {
            name: /Add New Purchase Order/i,
        });
        await purchaseOrderDialog
            .getByRole('button', { name: /Add Item/i })
            .click();

        const itemDialog = page.getByRole('dialog', { name: /^Add Item$/i });

        await selectAsyncOption(page, itemDialog, 'Product', product.name);
        await selectAsyncOption(page, itemDialog, 'Unit', unit.name);
        await itemDialog.getByLabel('Quantity').fill('2');
        await itemDialog.getByLabel('Unit Price').fill('1000');
        await itemDialog.getByRole('button', { name: /Save Item/i }).click();

        const firstRow = purchaseOrderDialog.locator('tbody tr').first();

        await expect(firstRow).toContainText(product.name);
        await expect(firstRow).toContainText(unit.name);
        await expect(
            firstRow.getByRole('button', { name: /Edit item 1/i }),
        ).toBeVisible();
        await expect(
            firstRow.getByRole('button', { name: /Remove item 1/i }),
        ).toBeVisible();
        await expect(firstRow.getByText(/^Remove$/)).toHaveCount(0);
    });

    test('edit dialog opens dedicated edit item dialog and keeps item labels', async ({
        page,
    }) => {
        const [product, unit] = await Promise.all([
            getFirstAsyncOption(
                page,
                '/api/products?search=Meja%20Kerja%20Eksekutif',
            ),
            getFirstAsyncOption(page, '/api/units?search=Buah'),
        ]);

        const purchaseOrderNumber = await createPurchaseOrder(page);

        await searchPurchaseOrder(page, purchaseOrderNumber);

        const firstRow = page.locator('tbody tr').first();

        await firstRow.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const dialog = page.getByRole('dialog', {
            name: /Edit Purchase Order/i,
        });
        const itemRow = dialog.locator('tbody tr').first();

        await expect(itemRow).toContainText(product.name);
        await expect(itemRow).toContainText(unit.name);

        await itemRow.getByRole('button', { name: /Edit item 1/i }).click();

        const itemDialog = page.getByRole('dialog', { name: /^Edit Item$/i });

        await expect(itemDialog).toBeVisible();
        await expect(
            itemDialog.getByRole('combobox', { name: 'Product' }),
        ).toContainText(product.name);
        await expect(
            itemDialog.getByRole('combobox', { name: 'Unit' }),
        ).toContainText(unit.name);
    });

    test('Grand Total header is sticky left of Actions', async ({ page }) => {
        const listResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/purchase-orders') &&
                response.request().method() === 'GET',
        );
        await page.goto('/purchase-orders');
        await listResponse;

        const grandTotalHead = page.locator(
            'thead [data-sticky-column="grand_total"]',
        );
        const actionsHead = page.locator(
            'thead [data-sticky-column="actions"]',
        );

        await expect(grandTotalHead).toBeVisible();
        await expect(actionsHead).toBeVisible();
        await expect(grandTotalHead).toHaveCSS('position', 'sticky');
        await expect(actionsHead).toHaveCSS('position', 'sticky');
    });
});
