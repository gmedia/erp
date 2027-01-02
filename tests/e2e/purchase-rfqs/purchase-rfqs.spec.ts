import { expect, test, type Page } from '@playwright/test';
import { login, openModule, selectAsyncOption } from '../helpers';

const ROUTE = '/purchase-rfqs';
const API = '/api/purchase-rfqs';
const ULID = /^[0-9A-HJKMNP-TV-Z]{26}$/i;

interface ListResponse<T> {
    data: T[];
}

interface NamedOption {
    id: number;
    name: string;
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

async function cleanupRfq(page: Page, ulid: string | undefined): Promise<void> {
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

function isSafeOptionName(value: string): boolean {
    return !/[.*+?^${}()|[\]\\]/.test(value);
}

test.describe('Purchase RFQs', () => {
    test('lists RFQs, creates a draft with branch, item, and supplier, views detail, and deletes it without 404 refetch', async ({
        page,
    }) => {
        const errors = collectErrors(page);
        const notFoundResponses: string[] = [];
        page.on('response', (response) => {
            if (response.status() === 404) {
                notFoundResponses.push(
                    `${response.request().method()} ${response.url()}`,
                );
            }
        });

        const suffix =
            `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`.toUpperCase();
        const title = `E2E RFQ ${suffix}`;
        const itemDescription = `E2E Office Chair ${suffix}`;
        let createdUlid: string | undefined;
        let deleted = false;
        let deleteRequested = false;
        let detailRefetchesAfterDelete = 0;

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await openModule(page, ROUTE, API);

            await expect(
                page.getByRole('heading', {
                    name: 'Purchase RFQs',
                    level: 1,
                }),
            ).toBeVisible();

            const branches = await apiGet<ListResponse<NamedOption>>(
                page,
                '/api/branches?per_page=50',
            );
            const products = await apiGet<ListResponse<NamedOption>>(
                page,
                '/api/products?per_page=50',
            );
            const units = await apiGet<ListResponse<NamedOption>>(
                page,
                '/api/units?per_page=50',
            );
            const suppliers = await apiGet<ListResponse<NamedOption>>(
                page,
                '/api/suppliers?per_page=50',
            );

            const branch = branches.data.find((item) =>
                isSafeOptionName(item.name),
            );
            const product = products.data.find((item) =>
                isSafeOptionName(item.name),
            );
            const unit = units.data.find((item) => isSafeOptionName(item.name));
            const supplier = suppliers.data.find((item) =>
                isSafeOptionName(item.name),
            );

            expect(branch, 'a branch must exist').toBeTruthy();
            expect(product, 'a product must exist').toBeTruthy();
            expect(unit, 'a unit must exist').toBeTruthy();
            expect(supplier, 'a supplier must exist').toBeTruthy();

            await page.getByTestId('add-button').click();
            const dialog = page.getByRole('dialog', {
                name: 'New Purchase RFQ',
            });
            await expect(dialog).toBeVisible();

            await selectAsyncOption(
                page,
                dialog.getByRole('combobox', { name: 'Branch', exact: true }),
                branch!.name,
            );
            await dialog.locator('#rfq-title').fill(title);

            const itemSection = dialog
                .locator('section')
                .filter({ hasText: 'Requested Items' });
            const itemRow = itemSection.locator('div.grid').first();
            await expect(itemRow).toBeVisible();

            await selectAsyncOption(
                page,
                itemRow.getByRole('combobox', {
                    name: 'Product',
                    exact: true,
                }),
                product!.name,
            );
            await selectAsyncOption(
                page,
                itemRow.getByRole('combobox', { name: 'Unit', exact: true }),
                unit!.name,
            );

            const itemInputs = itemRow.locator('input');
            await itemInputs.nth(0).fill(itemDescription);
            await itemInputs.nth(1).fill('5');
            await itemInputs.nth(2).fill('150000');

            const supplierSection = dialog
                .locator('section')
                .filter({ hasText: 'Invited Suppliers' });
            const supplierRow = supplierSection.locator('div.grid').first();
            await expect(supplierRow).toBeVisible();
            await selectAsyncOption(
                page,
                supplierRow.getByRole('combobox', {
                    name: 'Supplier',
                    exact: true,
                }),
                supplier!.name,
            );

            const detailLoaded = page.waitForResponse((response) => {
                if (response.request().method() !== 'GET') return false;
                const path = new URL(response.url()).pathname;
                return /^\/api\/purchase-rfqs\/[0-9A-HJKMNP-TV-Z]{26}$/i.test(
                    path,
                );
            });
            const comparisonLoaded = page.waitForResponse((response) => {
                if (response.request().method() !== 'GET') return false;
                const path = new URL(response.url()).pathname;
                return /^\/api\/purchase-rfqs\/[0-9A-HJKMNP-TV-Z]{26}\/comparison$/i.test(
                    path,
                );
            });
            const createdResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    new URL(response.url()).pathname === API,
            );
            await dialog
                .getByRole('button', { name: 'Save', exact: true })
                .click();

            const created = await createdResponse;
            expect(created.status()).toBe(201);
            const rfq = (
                (await created.json()) as {
                    data: { ulid: string; number: string };
                }
            ).data;
            createdUlid = rfq.ulid;
            expect(rfq.ulid).toMatch(ULID);
            expect(rfq.number).toMatch(/^RFQ-\d{4}-\d{4}$/);

            await expect(dialog).toBeHidden();
            expect((await detailLoaded).status()).toBe(200);
            expect((await comparisonLoaded).status()).toBe(200);
            await expect(page).toHaveURL(
                new RegExp(`${ROUTE}/${rfq.ulid}$`, 'i'),
            );

            await expect(page.getByRole('heading', { level: 1 })).toContainText(
                rfq.number,
            );
            await expect(
                page.getByText(title, { exact: true }).first(),
            ).toBeVisible();
            await expect(
                page.getByText(branch!.name, { exact: true }).first(),
            ).toBeVisible();
            await expect(
                page.getByText(itemDescription, { exact: true }).first(),
            ).toBeVisible();
            await expect(
                page.getByText(supplier!.name, { exact: true }).first(),
            ).toBeVisible();
            await expect(
                page.getByText('Draft', { exact: true }).first(),
            ).toBeVisible();

            page.on('request', (request) => {
                if (!deleteRequested) return;
                if (request.method() !== 'GET') return;
                const path = new URL(request.url()).pathname;
                if (path === `${API}/${rfq.ulid}`) {
                    detailRefetchesAfterDelete += 1;
                }
            });

            await page
                .getByRole('button', { name: 'Delete', exact: true })
                .click();
            const confirmDialog = page.getByRole('alertdialog');
            await expect(confirmDialog).toBeVisible();
            await expect(confirmDialog).toContainText(rfq.number);

            const listAfterDelete = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === API,
            );
            const deleteResponse = page.waitForResponse(
                (response) =>
                    response.request().method() === 'DELETE' &&
                    new URL(response.url()).pathname === `${API}/${rfq.ulid}`,
            );
            deleteRequested = true;
            await confirmDialog
                .getByRole('button', { name: 'Delete', exact: true })
                .click();
            expect((await deleteResponse).status()).toBe(204);
            deleted = true;
            await expect(confirmDialog).toBeHidden();
            await expect(page).toHaveURL(/\/purchase-rfqs$/i);
            expect((await listAfterDelete).status()).toBe(200);
            await expect(
                page.locator('tbody tr', { hasText: title }),
            ).toHaveCount(0);

            expect(detailRefetchesAfterDelete).toBe(0);
            expect(notFoundResponses).toEqual([]);
            expect(errors).toEqual([]);
        } finally {
            if (!deleted) {
                await cleanupRfq(page, createdUlid);
            }
        }
    });
});
