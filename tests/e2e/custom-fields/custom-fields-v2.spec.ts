import { expect, test, type Page } from '@playwright/test';
import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';

/**
 * T8B-CF2 (#1642): builder definisi field kustom v2 (multi_select, lookup,
 * calculated, visibility_rule) dan render nilai v2 pada form entity.
 *
 * Setiap test mandiri: definisi dan record dibuat dengan kode unik lalu
 * dibersihkan di `afterEach` (nilai dihapus dulu agar definisi bisa dihapus).
 */

const PAGE_PATH = '/settings/custom-fields';
const CUSTOMERS_PATH = '/customers';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const DERIVED_TYPES = new Set(['lookup', 'calculated']);

interface DefinitionInfo {
    code: string;
    entity: string;
    type: string;
}

interface CreatedCustomer {
    ulid: string;
    id: number;
}

interface DefinitionResponseData {
    ulid: string;
    code: string;
    label: string;
    entity: string;
    type: string;
    options?: Record<string, unknown> | null;
    visibility_rule?: Record<string, unknown> | null;
    required?: boolean;
}

const createdDefinitions = new Map<string, DefinitionInfo>();
const createdCustomers: CreatedCustomer[] = [];

test.beforeEach(({ page }) => {
    createdDefinitions.clear();
    createdCustomers.length = 0;
    trackDefinitionCreations(page);
});

test.afterEach(async ({ page }) => {
    await cleanup(page);
});

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
}

function rememberDefinition(
    data: Partial<DefinitionResponseData> | undefined,
): void {
    if (!data?.ulid) return;
    createdDefinitions.set(data.ulid, {
        code: data.code ?? '',
        entity: data.entity ?? '',
        type: data.type ?? '',
    });
}

function trackDefinitionCreations(page: Page): void {
    page.on('response', (response) => {
        if (
            response.request().method() !== 'POST' ||
            response.status() !== 201
        ) {
            return;
        }
        if (
            new URL(response.url()).pathname !== '/api/custom-field-definitions'
        ) {
            return;
        }
        void response
            .json()
            .then((body: { data?: DefinitionResponseData }) => {
                rememberDefinition(body.data);
            })
            .catch(() => undefined);
    });
}

async function hydrateDefinition(
    page: Page,
    ulid: string,
    info: DefinitionInfo,
    headers: Record<string, string>,
): Promise<DefinitionInfo> {
    if (info.code !== '' && info.entity !== '' && info.type !== '') {
        return info;
    }
    const response = await page.request.fetch(
        `/api/custom-field-definitions/${ulid}`,
        { headers },
    );
    if (!response.ok()) return info;
    const data = ((await response.json()) as { data?: DefinitionResponseData })
        .data;
    if (!data) return info;
    return {
        code: data.code,
        entity: data.entity,
        type: data.type,
    };
}

async function cleanup(page: Page): Promise<void> {
    const entries = [...createdDefinitions.entries()];
    const customers = [...createdCustomers];
    createdDefinitions.clear();
    createdCustomers.length = 0;
    if (entries.length === 0 && customers.length === 0) return;

    const headers = await authHeaders(page);
    const hydrated: Array<{ ulid: string; info: DefinitionInfo }> = [];
    for (const [ulid, info] of entries) {
        hydrated.push({
            ulid,
            info: await hydrateDefinition(page, ulid, info, headers),
        });
    }

    const customerCodes = hydrated
        .filter(
            ({ info }) =>
                info.entity === 'customers' &&
                info.code !== '' &&
                !DERIVED_TYPES.has(info.type),
        )
        .map(({ info }) => info.code);

    if (customerCodes.length > 0) {
        const payload = customerCodes.map((code) => ({ code, value: null }));
        for (const customer of customers) {
            const response = await page.request.fetch(
                `/api/custom-field-values/customers/${customer.id}`,
                {
                    method: 'PUT',
                    headers,
                    data: { values: payload },
                },
            );
            expect(
                [200, 204, 404],
                `clear values for customer ${customer.id} -> ${response.status()}`,
            ).toContain(response.status());
        }
    }

    for (const { ulid } of hydrated) {
        const response = await page.request.fetch(
            `/api/custom-field-definitions/${ulid}`,
            { method: 'DELETE', headers },
        );
        expect(
            [200, 204, 404],
            `DELETE definition ${ulid} -> ${response.status()}`,
        ).toContain(response.status());
    }

    for (const customer of customers) {
        const response = await page.request.fetch(
            `/api/customers/${customer.ulid}`,
            { method: 'DELETE', headers },
        );
        expect(
            [200, 204, 404],
            `DELETE customer ${customer.ulid} -> ${response.status()}`,
        ).toContain(response.status());
    }
}

async function openPage(page: Page, path = PAGE_PATH): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, DEFAULT_E2E_EMAIL);
    await page.goto(path);
    await page.waitForLoadState('networkidle');
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow, 'no horizontal page overflow').toBeLessThanOrEqual(1);

    const list = page.getByTestId('mobile-card-list');
    if ((await list.count()) > 0) {
        const listOverflow = await list.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(
            listOverflow,
            'mobile card list fits viewport',
        ).toBeLessThanOrEqual(1);
    }
}

async function createCustomerViaApi(
    page: Page,
    name: string,
): Promise<CreatedCustomer> {
    const branch = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/branches?per_page=1',
    );
    const category = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/customer-categories?per_page=1',
    );
    const email = `cfv2.${suffix()}@example.com`;
    const result = await sendJson(page, 'POST', '/api/customers', {
        name,
        email,
        phone: '081234567890',
        address: 'Jl. Uji 1',
        branch_id: branch.data[0].id,
        category_id: category.data[0].id,
        status: 'active',
    });
    expect(result.status, JSON.stringify(result.json)).toBe(201);
    const data = result.json.data as { ulid: string; id: number };
    const customer = { ulid: data.ulid, id: data.id };
    createdCustomers.push(customer);
    return customer;
}

async function createDefinitionViaApi(
    page: Page,
    body: Record<string, unknown>,
): Promise<DefinitionResponseData> {
    const result = await sendJson(
        page,
        'POST',
        '/api/custom-field-definitions',
        {
            required: false,
            is_active: true,
            sort_order: 1,
            ...body,
        },
    );
    expect(result.status, JSON.stringify(result.json)).toBe(201);
    const data = result.json.data as DefinitionResponseData;
    rememberDefinition(data);
    return data;
}

async function openCreateDialog(
    page: Page,
): Promise<ReturnType<Page['getByRole']>> {
    await page.getByTestId('add-button').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

async function selectOption(
    page: Page,
    dialog: ReturnType<Page['getByRole']>,
    label: string,
    optionName: string,
): Promise<void> {
    await dialog.getByLabel(label, { exact: true }).first().click();
    await page.getByRole('option', { name: optionName, exact: true }).click();
}

interface UiDefinitionSpec {
    label: string;
    code: string;
    typeLabel: string;
    options?: string[];
    relationEntity?: string;
    lookupSource?: string;
    lookupAttribute?: string;
    formula?: string;
    scale?: string;
    visibility?: { field: string; operator: string; value?: string };
    required?: boolean;
    expectedStatus?: number;
}

async function createDefinitionViaUi(
    page: Page,
    spec: UiDefinitionSpec,
): Promise<{ status: number; body: Record<string, unknown> }> {
    const dialog = await openCreateDialog(page);
    await dialog.getByLabel('Label', { exact: true }).fill(spec.label);
    await dialog.getByLabel('Key', { exact: true }).fill(spec.code);
    await selectOption(page, dialog, 'Module', 'Customers');
    await selectOption(page, dialog, 'Type', spec.typeLabel);

    for (const option of spec.options ?? []) {
        await dialog.getByPlaceholder('Option value').fill(option);
        await dialog
            .getByRole('button', { name: 'Add option', exact: true })
            .click();
    }

    if (spec.relationEntity) {
        await selectOption(page, dialog, 'Related module', spec.relationEntity);
    }
    if (spec.lookupSource) {
        await selectOption(
            page,
            dialog,
            'Source relation field',
            spec.lookupSource,
        );
    }
    if (spec.lookupAttribute) {
        await selectOption(
            page,
            dialog,
            'Target attribute',
            spec.lookupAttribute,
        );
    }
    if (spec.formula !== undefined) {
        await dialog.getByLabel('Formula', { exact: true }).fill(spec.formula);
    }
    if (spec.scale !== undefined) {
        await selectOption(page, dialog, 'Decimal scale (0-6)', spec.scale);
    }
    if (spec.visibility) {
        await dialog
            .getByRole('switch', { name: 'Show conditionally' })
            .click();
        await selectOption(
            page,
            dialog,
            'Depends on field',
            spec.visibility.field,
        );
        await selectOption(page, dialog, 'Condition', spec.visibility.operator);
        if (spec.visibility.value !== undefined) {
            await dialog
                .getByLabel('Comparison value', { exact: true })
                .fill(spec.visibility.value);
        }
    }
    if (spec.required) {
        await dialog.getByRole('switch', { name: 'Required' }).click();
    }

    const expectedStatus = spec.expectedStatus ?? 201;
    const responsePromise = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname ===
                '/api/custom-field-definitions' &&
            response.request().method() === 'POST',
    );
    await dialog
        .getByRole('button', { name: 'Create field', exact: true })
        .click();
    const response = await responsePromise;
    const body = (await response.json()) as Record<string, unknown>;
    expect(response.status(), JSON.stringify(body)).toBe(expectedStatus);
    if (expectedStatus === 201) {
        rememberDefinition(body.data as DefinitionResponseData);
        await expect(dialog).toBeHidden({ timeout: 10000 });
    }

    return { status: response.status(), body };
}

async function verifyEntityOptions(
    page: Page,
    dialog: ReturnType<Page['getByRole']>,
): Promise<void> {
    await dialog.getByLabel('Module', { exact: true }).first().click();
    await expect(page.getByRole('option')).toHaveCount(15);
    for (const name of [
        'Production Orders',
        'Customer Invoices',
        'Journal Entries',
    ]) {
        await expect(
            page.getByRole('option', { name, exact: true }),
        ).toBeVisible();
    }
}

test.describe('Custom Fields v2 — desktop 1440x900', () => {
    test.use({ viewport: DESKTOP, colorScheme: 'light' });

    test('builds multi_select, lookup, conditional, and calculated definitions with DAG validation', async ({
        page,
    }) => {
        await openPage(page);
        const tag = suffix();
        const customer = await createCustomerViaApi(page, `V2 Builder ${tag}`);

        const inspectDialog = await openCreateDialog(page);
        await verifyEntityOptions(page, inspectDialog);
        await page
            .getByRole('option', { name: 'Customers', exact: true })
            .click();
        await inspectDialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click();
        await expect(inspectDialog).toBeHidden();

        const tagsLabel = `Tags ${tag}`;
        const tagsCode = `tags_${tag}`;
        const tagsResult = await createDefinitionViaUi(page, {
            label: tagsLabel,
            code: tagsCode,
            typeLabel: 'Multi-select (options)',
            options: ['Alpha', 'Beta'],
        });
        expect(tagsResult.body.data).toMatchObject({
            code: tagsCode,
            type: 'multi_select',
            options: { values: ['Alpha', 'Beta'] },
        });

        const controllingLabel = `Needs note ${tag}`;
        const controllingCode = `needs_note_${tag}`;
        await createDefinitionViaUi(page, {
            label: controllingLabel,
            code: controllingCode,
            typeLabel: 'Yes / No',
        });

        const noteLabel = `Extra note ${tag}`;
        const noteCode = `extra_note_${tag}`;
        const noteResult = await createDefinitionViaUi(page, {
            label: noteLabel,
            code: noteCode,
            typeLabel: 'Text',
            visibility: {
                field: `${controllingLabel} (${controllingCode})`,
                operator: 'Is filled / true',
            },
            required: true,
        });
        expect(noteResult.body.data).toMatchObject({
            required: true,
            visibility_rule: {
                field_code: controllingCode,
                operator: 'truthy',
            },
        });

        const relationLabel = `Supplier ref ${tag}`;
        const relationCode = `supplier_ref_${tag}`;
        await createDefinitionViaUi(page, {
            label: relationLabel,
            code: relationCode,
            typeLabel: 'Relation to a record',
            relationEntity: 'Suppliers',
        });

        const lookupLabel = `Supplier name ${tag}`;
        const lookupCode = `supplier_name_${tag}`;
        const lookupResult = await createDefinitionViaUi(page, {
            label: lookupLabel,
            code: lookupCode,
            typeLabel: 'Lookup from a relation',
            lookupSource: `${relationLabel} (${relationCode})`,
            lookupAttribute: 'name',
        });
        expect(lookupResult.body.data).toMatchObject({
            type: 'lookup',
            options: {
                source_field_code: relationCode,
                target_attribute: 'name',
            },
        });

        const qtyALabel = `Qty A ${tag}`;
        const qtyACode = `qty_a_${tag}`;
        const qtyBLabel = `Qty B ${tag}`;
        const qtyBCode = `qty_b_${tag}`;
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: qtyACode,
            label: qtyALabel,
            type: 'number',
            sort_order: 20,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: qtyBCode,
            label: qtyBLabel,
            type: 'number',
            sort_order: 21,
        });

        const totalLabel = `Total ${tag}`;
        const totalCode = `total_${tag}`;
        const totalResult = await createDefinitionViaUi(page, {
            label: totalLabel,
            code: totalCode,
            typeLabel: 'Calculated (formula)',
            formula: `{${qtyACode}} * {${qtyBCode}}`,
            scale: '2',
        });
        expect(totalResult.body.data).toMatchObject({
            type: 'calculated',
            options: {
                formula: `{${qtyACode}} * {${qtyBCode}}`,
                scale: 2,
            },
        });

        const cycleACode = `cycle_a_${tag}`;
        const cycleBCode = `cycle_b_${tag}`;
        await createDefinitionViaUi(page, {
            label: `Cycle A ${tag}`,
            code: cycleACode,
            typeLabel: 'Calculated (formula)',
            formula: `{${cycleBCode}} + 1`,
            scale: '2',
        });

        const cycleDialog = await openCreateDialog(page);
        await cycleDialog
            .getByLabel('Label', { exact: true })
            .fill(`Cycle B ${tag}`);
        await cycleDialog.getByLabel('Key', { exact: true }).fill(cycleBCode);
        await selectOption(page, cycleDialog, 'Module', 'Customers');
        await selectOption(page, cycleDialog, 'Type', 'Calculated (formula)');
        await cycleDialog
            .getByLabel('Formula', { exact: true })
            .fill(`{${cycleACode}} + 1`);
        const cycleResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    '/api/custom-field-definitions' &&
                response.request().method() === 'POST',
        );
        await cycleDialog
            .getByRole('button', { name: 'Create field', exact: true })
            .click();
        const cycleResult = await cycleResponse;
        const cycleBody = (await cycleResult.json()) as Record<string, unknown>;
        expect(cycleResult.status(), JSON.stringify(cycleBody)).toBe(422);
        expect(cycleBody.error_code).toBe('custom_fields.circular_dependency');
        await expect(
            page.getByText('Circular field dependency detected.'),
        ).toBeVisible();
        await cycleDialog
            .getByRole('button', { name: 'Cancel', exact: true })
            .click();
        await expect(cycleDialog).toBeHidden();

        const suppliers = await apiGet<{
            data: Array<{ id: number; name: string }>;
        }>(page, '/api/suppliers?per_page=1');
        const supplier = suppliers.data[0];
        expect(supplier, 'at least one supplier must exist').toBeTruthy();

        const setValues = (values: Array<Record<string, unknown>>) =>
            sendJson(
                page,
                'PUT',
                `/api/custom-field-values/customers/${customer.id}`,
                { values },
            );

        const saved = await setValues([
            { code: tagsCode, value: ['Alpha'] },
            { code: relationCode, value: supplier.id },
            { code: controllingCode, value: false },
            { code: noteCode, value: null },
            { code: qtyACode, value: 2 },
            { code: qtyBCode, value: 3 },
        ]);
        expect(saved.status, JSON.stringify(saved.json)).toBe(200);
        const savedValues = (
            saved.json.data as { values: Record<string, unknown> }
        ).values;
        expect(savedValues[totalCode]).toBe('6.00');
        expect(savedValues[lookupCode]).toBe(supplier.name);
        expect(savedValues[tagsCode]).toEqual(['Alpha']);

        const missingNote = await setValues([
            { code: controllingCode, value: true },
            { code: noteCode, value: null },
        ]);
        expect(missingNote.status).toBe(422);
        const errors = missingNote.json.errors as Record<string, string[]>;
        expect(errors[`values.${noteCode}`]).toBeTruthy();

        const withNote = await setValues([
            { code: controllingCode, value: true },
            { code: noteCode, value: 'Final note' },
        ]);
        expect(withNote.status, JSON.stringify(withNote.json)).toBe(200);

        const hiddenAgain = await setValues([
            { code: controllingCode, value: false },
            { code: noteCode, value: null },
        ]);
        expect(hiddenAgain.status, JSON.stringify(hiddenAgain.json)).toBe(200);

        const fetched = await apiGet<{
            data: { values: Record<string, unknown> };
        }>(page, `/api/custom-field-values/customers/${customer.id}`);
        expect(fetched.data.values[totalCode]).toBe('6.00');
        expect(fetched.data.values[lookupCode]).toBe(supplier.name);
        expect(fetched.data.values[tagsCode]).toEqual(['Alpha']);
        expect(fetched.data.values[controllingCode]).toBe(false);

        await expectNoHorizontalOverflow(page);
        await page.emulateMedia({ colorScheme: 'dark' });
        await page.reload();
        await page.waitForLoadState('networkidle');
        expect(
            await page.evaluate(() =>
                document.documentElement.classList.contains('dark'),
            ),
        ).toBe(true);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Custom Fields' }),
        ).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('renders live conditional visibility and derived values in customer custom fields section', async ({
        page,
    }) => {
        await openPage(page);
        const tag = suffix();
        const customerName = `V2 Values ${tag}`;
        const customer = await createCustomerViaApi(page, customerName);

        const controllingLabel = `Needs note ${tag}`;
        const controllingCode = `needs_note_${tag}`;
        const noteLabel = `Extra note ${tag}`;
        const noteCode = `extra_note_${tag}`;
        const qtyACode = `qty_a_${tag}`;
        const qtyBCode = `qty_b_${tag}`;
        const totalCode = `total_${tag}`;
        const relationCode = `supplier_ref_${tag}`;
        const lookupCode = `supplier_name_${tag}`;
        const tagsCode = `tags_${tag}`;

        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: controllingCode,
            label: controllingLabel,
            type: 'boolean',
            sort_order: 10,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: noteCode,
            label: noteLabel,
            type: 'text',
            required: true,
            visibility_rule: {
                field_code: controllingCode,
                operator: 'truthy',
            },
            sort_order: 11,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: qtyACode,
            label: `Qty A ${tag}`,
            type: 'number',
            sort_order: 12,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: qtyBCode,
            label: `Qty B ${tag}`,
            type: 'number',
            sort_order: 13,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: totalCode,
            label: `Total ${tag}`,
            type: 'calculated',
            options: {
                formula: `{${qtyACode}} * {${qtyBCode}}`,
                scale: 2,
            },
            sort_order: 14,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: relationCode,
            label: `Supplier ref ${tag}`,
            type: 'relation',
            options: { entity: 'suppliers' },
            sort_order: 15,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: lookupCode,
            label: `Supplier name ${tag}`,
            type: 'lookup',
            options: {
                source_field_code: relationCode,
                target_attribute: 'name',
            },
            sort_order: 16,
        });
        await createDefinitionViaApi(page, {
            entity: 'customers',
            code: tagsCode,
            label: `Tags ${tag}`,
            type: 'multi_select',
            options: { values: ['Alpha', 'Beta'] },
            sort_order: 17,
        });

        const suppliers = await apiGet<{
            data: Array<{ id: number; name: string }>;
        }>(page, '/api/suppliers?per_page=1');
        const supplier = suppliers.data[0];
        expect(supplier, 'at least one supplier must exist').toBeTruthy();

        const saved = await sendJson(
            page,
            'PUT',
            `/api/custom-field-values/customers/${customer.id}`,
            {
                values: [
                    { code: controllingCode, value: false },
                    { code: qtyACode, value: 2 },
                    { code: qtyBCode, value: 3 },
                    { code: relationCode, value: supplier.id },
                    { code: tagsCode, value: ['Alpha'] },
                ],
            },
        );
        expect(saved.status, JSON.stringify(saved.json)).toBe(200);

        await page.goto(CUSTOMERS_PATH);
        await page.waitForLoadState('networkidle');

        const row = page
            .getByRole('row')
            .filter({ hasText: customerName })
            .first();
        await expect(row).toBeVisible({ timeout: 15000 });
        await row.getByRole('button', { name: 'Actions' }).click();
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        const section = dialog.getByTestId('entity-custom-fields');
        await expect(section).toBeVisible({ timeout: 15000 });

        const noteInput = dialog.getByLabel(new RegExp(noteLabel));
        await expect(noteInput).toHaveCount(0);

        const controllingSwitch = dialog.getByRole('switch', {
            name: controllingLabel,
            exact: true,
        });
        await controllingSwitch.click();
        await expect(noteInput).toBeVisible();
        await controllingSwitch.click();
        await expect(noteInput).toHaveCount(0);

        const calculated = dialog.getByTestId(
            `custom-field-derived-${totalCode}`,
        );
        await expect(calculated).toHaveValue('6.00');
        expect(
            await calculated.evaluate(
                (element) => (element as HTMLInputElement).readOnly,
            ),
        ).toBe(true);
        expect(
            await calculated.evaluate(
                (element) => getComputedStyle(element).fontVariantNumeric,
            ),
        ).toContain('tabular-nums');

        const lookup = dialog.getByTestId(`custom-field-derived-${lookupCode}`);
        await expect(lookup).toHaveValue(supplier.name);
        expect(
            await lookup.evaluate(
                (element) => (element as HTMLInputElement).readOnly,
            ),
        ).toBe(true);

        await expect(
            dialog.getByRole('checkbox', { name: 'Alpha' }).first(),
        ).toBeChecked();
        await expect(
            dialog.getByRole('checkbox', { name: 'Beta' }).first(),
        ).not.toBeChecked();
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`Custom Fields v2 — mobile 390x844 (${scheme})`, () => {
        test.use({ viewport: MOBILE, colorScheme: scheme });

        test('shows all 15 entities and v2 builder fields without horizontal overflow', async ({
            page,
        }) => {
            await openPage(page);
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');
            await expect(
                page.getByRole('heading', { level: 1, name: 'Custom Fields' }),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);

            const dialog = await openCreateDialog(page);
            await verifyEntityOptions(page, dialog);
            await page
                .getByRole('option', { name: 'Customers', exact: true })
                .click();
            await selectOption(page, dialog, 'Type', 'Calculated (formula)');
            await expect(
                dialog.getByLabel('Formula', { exact: true }),
            ).toBeVisible();
            await expect(
                dialog.getByLabel('Decimal scale (0-6)', { exact: true }),
            ).toBeVisible();
            await expectNoHorizontalOverflow(page);

            await dialog
                .getByRole('button', { name: 'Cancel', exact: true })
                .click();
            await expect(dialog).toBeHidden();
            await expectNoHorizontalOverflow(page);
        });
    });
}
