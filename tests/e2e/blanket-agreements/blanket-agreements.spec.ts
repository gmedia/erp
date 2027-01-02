import { expect, test, type Page } from '@playwright/test';
import { login, openModule, selectAsyncOption } from '../helpers';

const ROUTE = '/blanket-agreements';
const API = '/api/blanket-agreements';
const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

interface ListResponse<T> {
    data: T[];
}

interface SupplierOption {
    id: number;
    name: string;
}

interface BranchOption {
    id: number;
    name: string;
}

interface ProductOption {
    id: number;
    code: string | null;
    name: string;
    unit?: { id: number; name?: string | null } | null;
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

async function apiGet<T>(page: Page, path: string): Promise<T> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token, 'api_token must exist after login').toBeTruthy();
    const response = await page.request.get(path, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    if (!response.ok()) {
        throw new Error(
            `GET ${path} failed: ${response.status()} ${await response.text()}`,
        );
    }
    return (await response.json()) as T;
}

async function cleanupAgreement(
    page: Page,
    ulid: string | undefined,
): Promise<void> {
    if (!ulid) return;
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) return;
    const response = await page.request.delete(`${API}/${ulid}`, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    expect([204, 404]).toContain(response.status());
}

test.describe('Blanket purchase agreements', () => {
    test('lists agreements, creates a draft with AsyncSelect master data, views detail, and deletes it', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        const suffix =
            `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
        const title = `E2E Blanket Contract ${suffix}`;
        let createdUlid: string | undefined;
        let deleted = false;

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await openModule(page, ROUTE, API);

            await expect(
                page.getByRole('heading', {
                    name: 'Blanket Purchase Agreements',
                    level: 1,
                }),
            ).toBeVisible();

            const suppliers = await apiGet<ListResponse<SupplierOption>>(
                page,
                '/api/suppliers?per_page=50',
            );
            const branches = await apiGet<ListResponse<BranchOption>>(
                page,
                '/api/branches?per_page=50',
            );
            const products = await apiGet<ListResponse<ProductOption>>(
                page,
                '/api/products?per_page=50',
            );
            const supplier = suppliers.data[0];
            const branch = branches.data[0];
            const product = products.data.find((item) => item.code);
            expect(supplier, 'a supplier must exist').toBeTruthy();
            expect(branch, 'a branch must exist').toBeTruthy();
            expect(product, 'a product with a code must exist').toBeTruthy();

            let unitName = product?.unit?.name ?? undefined;
            if (!unitName) {
                const units = await apiGet<
                    ListResponse<{ id: number; name: string }>
                >(page, '/api/units?per_page=50');
                unitName = units.data[0]?.name;
            }
            expect(unitName, 'a unit must exist').toBeTruthy();

            await page.getByTestId('blanket-agreement-add').click();
            const dialog = page.getByRole('dialog', {
                name: 'Create Blanket Agreement',
            });
            await expect(dialog).toBeVisible();

            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', { name: 'Supplier', exact: true }),
                supplier!.name,
            );
            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', {
                    name: 'Branch (optional)',
                    exact: true,
                }),
                branch!.name,
            );
            await dialog.locator('#bpa-title').fill(title);
            await dialog.locator('#bpa-max-amount').fill('10000000');

            const itemRow = dialog
                .getByTestId('blanket-agreement-item-row')
                .first();
            await expect(itemRow).toBeVisible();
            await selectAsyncOption(
                page,
                itemRow.getByRole('combobox', {
                    name: 'Product',
                    exact: true,
                }),
                product!.code as string,
            );
            await selectAsyncOption(
                page,
                itemRow.getByRole('combobox', { name: 'Unit', exact: true }),
                unitName as string,
            );

            const itemInputs = itemRow.locator('input');
            await itemInputs.nth(0).fill('Kertas A4 80gsm');
            await itemInputs.nth(1).fill('50000');
            await itemInputs.nth(2).fill('10');

            const listRefreshed = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === API,
            );
            const createdResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname === API,
            );
            await dialog.getByTestId('blanket-agreement-create-submit').click();
            const created = await createdResponse;
            expect(created.status()).toBe(201);
            const agreement = (
                (await created.json()) as {
                    data: { ulid: string; number: string };
                }
            ).data;
            createdUlid = agreement.ulid;
            expect(agreement.ulid).toMatch(ULID);
            expect(agreement.number).toMatch(/^BPA-\d{4}-\d{4}$/);

            await expect(dialog).toBeHidden();
            expect((await listRefreshed).status()).toBe(200);

            const row = page.locator('tbody tr', { hasText: title }).first();
            await expect(row).toBeVisible();
            await expect(row).toContainText(agreement.number);
            await expect(row).toContainText(supplier!.name);
            await expect(row).toContainText('Draft');

            await row.getByRole('button', { name: 'Actions' }).click();
            const detailLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname ===
                        `${API}/${agreement.ulid}`,
            );
            await page
                .getByRole('menuitem', { name: 'View Detail', exact: true })
                .click();
            expect((await detailLoaded).status()).toBe(200);

            await expect(page).toHaveURL(
                new RegExp(`${ROUTE}/${agreement.ulid}$`, 'i'),
            );
            await expect(
                page.getByRole('heading', {
                    level: 1,
                    name: `${agreement.number} - ${title}`,
                }),
            ).toBeVisible();
            await expect(page.getByText(supplier!.name).first()).toBeVisible();
            await expect(page.getByText(branch!.name).first()).toBeVisible();
            await expect(
                page.getByText('Draft', { exact: true }).first(),
            ).toBeVisible();
            await expect(
                page.getByText('Kertas A4 80gsm', { exact: true }).first(),
            ).toBeVisible();

            await page.getByTestId('blanket-agreement-delete').click();
            const confirmDialog = page.getByRole('alertdialog', {
                name: 'Delete Draft Agreement',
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
                    new URL(response.url()).pathname ===
                        `${API}/${agreement.ulid}`,
            );
            await confirmDialog
                .getByRole('button', { name: 'Delete', exact: true })
                .click();
            expect((await deleteResponse).status()).toBe(204);
            deleted = true;
            await expect(confirmDialog).toBeHidden();
            await expect(page).toHaveURL(/\/blanket-agreements$/i);
            expect((await listAfterDelete).status()).toBe(200);
            await expect(
                page.locator('tbody tr', { hasText: title }),
            ).toHaveCount(0);

            expect(errors).toEqual([]);
        } finally {
            if (!deleted) {
                await cleanupAgreement(page, createdUlid);
            }
        }
    });
});
