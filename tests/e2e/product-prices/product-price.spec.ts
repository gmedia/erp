import { expect, Locator, Page, test } from '@playwright/test';
import { randomUUID } from 'node:crypto';
import { expectResponseOk, login } from '../helpers';

const OPEN_DIALOG = '[data-slot="dialog-content"][data-state="open"]';
const OPEN_POPOVER = '[data-slot="popover-content"][data-state="open"]';
const SUBMIT_BUTTON = /Add|Save|Simpan|Update|Perbarui/i;

const uniqueToken = () => `e2e${randomUUID().slice(0, 8).toLowerCase()}`;
const DOCUMENT_SEQUENCE_ULID_PATH =
    /^\/api\/document-sequences\/[0-9a-z]{26}$/i;

async function gotoListPage(page: Page, route: string, apiPath: string) {
    await login(page, undefined, undefined, { requireDashboard: false });
    const listResponse = page.waitForResponse(
        (r) =>
            r.request().method() === 'GET' &&
            new URL(r.url()).pathname === apiPath,
        { timeout: 30000 },
    );
    await page.goto(route);
    await expectResponseOk(await listResponse);
}

function openDialog(page: Page): Locator {
    return page.locator(OPEN_DIALOG);
}

async function pickFirstAsyncOption(
    page: Page,
    comboboxIndex: number,
): Promise<string> {
    await openDialog(page).getByRole('combobox').nth(comboboxIndex).click();
    const option = page.locator(OPEN_POPOVER).locator('li button').first();
    await expect(option).toBeVisible();
    const label = (await option.innerText()).trim();
    await option.click();
    return label;
}

async function rowContaining(page: Page, text: string): Promise<Locator> {
    const row = page.locator('tbody tr').filter({ hasText: text }).first();
    await expect(row).toBeVisible();
    return row;
}

async function openRowActions(page: Page, text: string) {
    const row = await rowContaining(page, text);
    await row.getByRole('button').last().click();
}

test.describe('Product Prices E2E', () => {
    test('can add a product price through the dialog and see it in the list', async ({
        page,
    }) => {
        await gotoListPage(page, '/product-prices', '/api/product-prices');

        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await expect(dialog).toBeVisible();

        const productLabel = await pickFirstAsyncOption(page, 0);
        await dialog.locator('input[name="price"]').fill('150000');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();

        await expect(dialog).toBeHidden({ timeout: 10000 });
        await expect(await rowContaining(page, productLabel)).toBeVisible();
    });

    test('shows a validation message when the price is empty', async ({
        page,
    }) => {
        await gotoListPage(page, '/product-prices', '/api/product-prices');

        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await expect(dialog).toBeVisible();

        await pickFirstAsyncOption(page, 0);
        await dialog.locator('input[name="price"]').fill('');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();

        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('Price is required')).toBeVisible();
    });

    test('can edit and then delete a product price', async ({ page }) => {
        await gotoListPage(page, '/product-prices', '/api/product-prices');

        await page.getByRole('button', { name: /Add/i }).click();
        const createDialog = openDialog(page);
        const productLabel = await pickFirstAsyncOption(page, 0);
        await createDialog.locator('input[name="price"]').fill('200000');
        await createDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(createDialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, productLabel);
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = openDialog(page);
        await expect(editDialog).toBeVisible();
        await editDialog.locator('input[name="min_qty"]').fill('10');
        await editDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(editDialog).toBeHidden({ timeout: 10000 });

        const rowsBefore = await page
            .locator('tbody tr')
            .filter({ hasText: productLabel })
            .count();
        await openRowActions(page, productLabel);
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        await page.getByRole('button', { name: 'Delete' }).click();
        await expect(
            page.locator('tbody tr').filter({ hasText: productLabel }),
        ).toHaveCount(rowsBefore - 1, { timeout: 10000 });
    });
});

test.describe('Document Sequences E2E', () => {
    test('can preview the next number of a saved document sequence', async ({
        page,
    }) => {
        const documentType = `e2e_${uniqueToken()}`;
        await gotoListPage(
            page,
            '/document-sequences',
            '/api/document-sequences',
        );

        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await expect(dialog).toBeVisible();

        await dialog.locator('input[name="document_type"]').fill(documentType);
        await dialog.locator('input[name="prefix"]').fill('INV');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(dialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, documentType);
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = openDialog(page);
        await expect(editDialog).toBeVisible();

        const previewResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'POST' &&
                new URL(r.url()).pathname === '/api/document-sequences/preview',
            { timeout: 30000 },
        );
        await editDialog
            .getByRole('button', { name: /Preview Number|Pratinjau Nomor/i })
            .click();
        await expectResponseOk(await previewResponse);
        await expect(page.getByText(/INV-\d{4}-/)).toBeVisible();
    });

    test('rejects a number format that lacks the {SEQ} placeholder', async ({
        page,
    }) => {
        await gotoListPage(
            page,
            '/document-sequences',
            '/api/document-sequences',
        );

        await page.getByRole('button', { name: /Add/i }).click();
        const dialog = openDialog(page);
        await dialog
            .locator('input[name="document_type"]')
            .fill(`e2e_${uniqueToken()}`);
        await dialog.locator('input[name="prefix"]').fill('PO');
        await dialog
            .locator('input[name="format_pattern"]')
            .fill('{PREFIX}-{YYYY}');
        await dialog.getByRole('button', { name: SUBMIT_BUTTON }).click();

        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('{SEQ}', { exact: false })).toBeVisible();
    });

    test('can edit and then delete a document sequence by ulid', async ({
        page,
    }) => {
        const documentType = `e2e_${uniqueToken()}`;
        await gotoListPage(
            page,
            '/document-sequences',
            '/api/document-sequences',
        );

        await page.getByRole('button', { name: /Add/i }).click();
        const createDialog = openDialog(page);
        await expect(createDialog).toBeVisible();
        await createDialog
            .locator('input[name="document_type"]')
            .fill(documentType);
        await createDialog.locator('input[name="prefix"]').fill('DS');
        await createDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expect(createDialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, documentType);
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = openDialog(page);
        await expect(editDialog).toBeVisible();
        await editDialog.locator('input[name="padding"]').fill('8');

        const updateResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'PUT' &&
                DOCUMENT_SEQUENCE_ULID_PATH.test(new URL(r.url()).pathname),
            { timeout: 30000 },
        );
        await editDialog.getByRole('button', { name: SUBMIT_BUTTON }).click();
        await expectResponseOk(await updateResponse);
        await expect(editDialog).toBeHidden({ timeout: 10000 });

        await openRowActions(page, documentType);
        await page.getByRole('menuitem', { name: 'Delete' }).click();

        const deleteResponse = page.waitForResponse(
            (r) =>
                r.request().method() === 'DELETE' &&
                DOCUMENT_SEQUENCE_ULID_PATH.test(new URL(r.url()).pathname),
            { timeout: 30000 },
        );
        await page.getByRole('button', { name: 'Delete' }).click();
        await expectResponseOk(await deleteResponse);
        await expect(
            page.locator('tbody tr').filter({ hasText: documentType }),
        ).toHaveCount(0, { timeout: 10000 });
    });
});
