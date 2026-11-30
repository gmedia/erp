import { expect, test, type Locator, type Page } from '@playwright/test';

import { expectResponseOk, login } from '../helpers';
import {
    generateModuleTests,
    ModuleTestConfig,
} from '../shared-test-factories';
import {
    createDraftPurchaseOrder,
    createGoodsReceipt,
    editGoodsReceipt,
    searchGoodsReceipt,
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

    const picker = page.getByRole('dialog').last();
    await picker.getByPlaceholder('Search...').fill(optionName);
    const option = picker
        .getByRole('listitem')
        .filter({ hasText: optionPattern })
        .first();

    await expect(option).toBeVisible();
    await option.getByRole('button').click();
}

const config: ModuleTestConfig = {
    entityName: 'Goods Receipt',
    entityNamePlural: 'Goods Receipts',
    route: '/goods-receipts',
    apiPath: '/api/goods-receipts',
    exportApiPath: '/api/goods-receipts/export',
    createEntity: createGoodsReceipt,
    searchEntity: searchGoodsReceipt,
    editEntity: editGoodsReceipt,
    editUpdates: { gr_number: `GR-E2E-UPDATED-${Date.now()}` },
    expectedExportColumns: [
        'ID',
        'GR Number',
        'PO Number',
        'Supplier',
        'Warehouse',
        'Receipt Date',
        'Supplier Delivery Note',
        'Status',
        'Received By',
        'Notes',
        'Confirmed At',
        'Created At',
    ],
    sortableColumns: [
        'GR Number',
        'PO Number',
        'Warehouse',
        'Receipt Date',
        'Supplier Delivery Note',
        'Status',
    ],
    viewType: 'dialog',
    viewDialogTitle: 'Goods Receipt Details',
};

test.describe('Goods Receipts Module', () => {
    generateModuleTests(config);

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const listResponse = page.waitForResponse((response) =>
            response.url().includes('/api/goods-receipts'),
        );
        await page.goto('/goods-receipts');
        await expectResponseOk(await listResponse);
    });

    test('add dialog starts with empty items and add item opens a dedicated dialog', async ({
        page,
    }) => {
        await page.getByRole('button', { name: /^Add$/i }).first().click();

        const dialog = page.getByRole('dialog', {
            name: /Add New Goods Receipt/i,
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
        const po = await createDraftPurchaseOrder(page);

        await page.getByRole('button', { name: /^Add$/i }).first().click();

        const goodsReceiptDialog = page.getByRole('dialog', {
            name: /Add New Goods Receipt/i,
        });
        await goodsReceiptDialog
            .getByRole('combobox', { name: 'Purchase Order' })
            .click();
        const poPicker = page.getByRole('dialog').last();
        await poPicker.getByPlaceholder('Search...').fill(po.poNumber);
        const poOption = poPicker
            .getByRole('listitem')
            .filter({ hasText: po.poNumber })
            .first();
        await expect(poOption).toBeVisible();
        await poOption.getByRole('button').click();
        await goodsReceiptDialog
            .getByRole('button', { name: /Add Item/i })
            .click();

        const itemDialog = page.getByRole('dialog', { name: /^Add Item$/i });

        await itemDialog.getByRole('combobox', { name: 'PO Item' }).click();
        await page
            .getByRole('dialog')
            .last()
            .getByRole('listitem')
            .first()
            .getByRole('button')
            .click();
        await selectAsyncOption(page, itemDialog, 'Product', po.productName);
        await selectAsyncOption(page, itemDialog, 'Unit', po.unitName);
        await itemDialog
            .getByLabel('Quantity Received', { exact: true })
            .fill('5');
        await itemDialog.getByLabel('Quantity Accepted').fill('5');
        await itemDialog.getByLabel('Unit Price').fill('1000');
        await itemDialog.getByRole('button', { name: /Save Item/i }).click();

        const firstRow = goodsReceiptDialog.locator('tbody tr').first();

        await expect(firstRow).toContainText(po.productName);
        await expect(firstRow).toContainText(po.unitName);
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

        const goodsReceiptNumber = await createGoodsReceipt(page);

        await searchGoodsReceipt(page, goodsReceiptNumber);

        const firstRow = page.locator('tbody tr').first();

        await firstRow.getByRole('button').last().click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const dialog = page.getByRole('dialog', {
            name: /Edit Goods Receipt/i,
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
        await expect(
            itemDialog.getByRole('combobox', { name: 'PO Item' }),
        ).not.toContainText('Select PO item');
    });
});
