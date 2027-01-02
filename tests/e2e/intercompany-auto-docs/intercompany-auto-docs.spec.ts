import { expect, test, type Page } from '@playwright/test';
import {
    login,
    openModule,
    searchAndWaitForApi,
    selectAsyncOption,
} from '../helpers';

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
    customerName: string;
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

    return {
        token,
        defaultCompany: defaultCompany!,
        secondCompany,
        branchId,
        branchName,
        supplierId,
        supplierName,
        customerName: customer!.name,
        companyCode,
        notes: `Aturan otomatis ${suffix}`,
    };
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
});
