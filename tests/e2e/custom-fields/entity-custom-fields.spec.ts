import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import {
    DEFAULT_E2E_EMAIL,
    DEFAULT_E2E_PASSWORD,
    ensureAppOrigin,
    login,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T6A-PR6 (#1418): field kustom pada form dan daftar entity (Pelanggan).
 *
 * Setiap test MANDIRI: definisi dan pelanggan dibuat lewat API dengan kode unik, lalu dibersihkan
 * di `afterEach`. Cakupan: form render + submit (nilai tersimpan), kolom daftar bertipe, guard
 * multi-perusahaan, dan pengguna tanpa permission `custom_field`. Placement/hide dan filter daftar
 * belum didukung backend sehingga tidak diuji di sini.
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
const CUSTOMERS_PATH = '/customers';
const VIEWER_EMAIL = 'custom-field-entity-viewer@example.com';
const VIEWER_PASSWORD = 'password';

const createdDefinitionUlids = new Set<string>();
const createdCustomerUlids = new Set<string>();

test.beforeEach(({ page }) => {
    createdDefinitionUlids.clear();
    createdCustomerUlids.clear();
    trackCreations(page);
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
}

function trackCreations(page: Page): void {
    page.on('response', (response) => {
        if (response.request().method() !== 'POST' || response.status() !== 201)
            return;
        const path = new URL(response.url()).pathname;
        const bucket =
            path === '/api/custom-field-definitions'
                ? createdDefinitionUlids
                : path === '/api/customers'
                  ? createdCustomerUlids
                  : null;
        if (!bucket) return;
        void response
            .json()
            .then((body: { data?: { ulid?: string } }) => {
                if (body.data?.ulid) bucket.add(body.data.ulid);
            })
            .catch(() => undefined);
    });
}

async function cleanupCreated(page: Page): Promise<void> {
    const customers = [...createdCustomerUlids];
    const definitions = [...createdDefinitionUlids];
    createdCustomerUlids.clear();
    createdDefinitionUlids.clear();
    if (customers.length === 0 && definitions.length === 0) return;

    const headers = await authHeaders(page);
    for (const definition of definitions) {
        await clearValuesFor(page, definition, customers, headers);
    }
    for (const target of [
        ...customers.map((ulid) => `/api/customers/${ulid}`),
        ...definitions.map((ulid) => `/api/custom-field-definitions/${ulid}`),
    ]) {
        const response = await page.request.fetch(target, {
            method: 'DELETE',
            headers,
        });
        expect(
            [200, 204, 404],
            `DELETE ${target} -> ${response.status()}`,
        ).toContain(response.status());
    }
}

async function clearValuesFor(
    page: Page,
    definitionUlid: string,
    customers: string[],
    headers: Record<string, string>,
): Promise<void> {
    const definition = await page.request.fetch(
        `/api/custom-field-definitions/${definitionUlid}`,
        { headers },
    );
    if (!definition.ok()) return;
    const code = ((await definition.json()) as { data: { code: string } }).data
        .code;

    for (const ulid of customers) {
        const customer = await page.request.fetch(`/api/customers/${ulid}`, {
            headers,
        });
        if (!customer.ok()) continue;
        const id = ((await customer.json()) as { data: { id: number } }).data
            .id;
        await page.request.fetch(`/api/custom-field-values/customers/${id}`, {
            method: 'PUT',
            headers,
            data: { values: [{ code, value: null }] },
        });
    }
}

async function openCustomers(
    page: Page,
    email = DEFAULT_E2E_EMAIL,
): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, email);
    await page.goto(CUSTOMERS_PATH);
    await page.waitForLoadState('networkidle');
}

async function createDefinition(
    page: Page,
    body: Record<string, unknown>,
): Promise<{ ulid: string; label: string }> {
    await ensureAppOrigin(page);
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
    const data = result.json.data as { ulid: string; label: string };
    expect(data.ulid).toMatch(ULID);
    createdDefinitionUlids.add(data.ulid);

    return { ulid: data.ulid, label: data.label };
}

async function createCustomer(
    page: Page,
    name: string,
): Promise<{ ulid: string }> {
    await ensureAppOrigin(page);
    const branch = await apiGet<{ data: { id: number }[] }>(
        page,
        '/api/branches?per_page=1',
    );
    const category = await apiGet<{ data: { id: number }[] }>(
        page,
        '/api/customer-categories?per_page=1',
    );
    const result = await sendJson(page, 'POST', '/api/customers', {
        name,
        email: `${name.toLowerCase().replace(/[^a-z0-9]+/g, '.')}@example.com`,
        phone: '081234567890',
        address: 'Jl. Uji 1',
        branch_id: branch.data[0].id,
        category_id: category.data[0].id,
        status: 'active',
    });
    expect(result.status, JSON.stringify(result.json)).toBe(201);
    const ulid = (result.json.data as { ulid: string }).ulid;
    expect(ulid).toMatch(ULID);
    createdCustomerUlids.add(ulid);

    return { ulid };
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        {
            encoding: 'utf8',
            maxBuffer: 16 * 1024 * 1024,
        },
    );
}

async function loginApiToken(page: Page, email: string): Promise<string> {
    const password =
        email === VIEWER_EMAIL ? VIEWER_PASSWORD : DEFAULT_E2E_PASSWORD;
    const response = await page.context().request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email, password },
    });
    expect(
        response.ok(),
        `login ${email} -> ${response.status()}`,
    ).toBeTruthy();

    return ((await response.json()) as { token: string }).token;
}

function ensureViewerWithoutCustomFieldRead(): void {
    runTinker(
        [
            `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${VIEWER_PASSWORD}');`,
            `$user = \\App\\Models\\User::updateOrCreate(['email' => '${VIEWER_EMAIL}'], [`,
            `    'name' => 'Custom Field Entity Viewer', 'password' => $hash, 'email_verified_at' => now(),`,
            `]);`,
            `$code = 'EMP-' . strtoupper(substr(md5('${VIEWER_EMAIL}'), 0, 8));`,
            `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
            `    'employee_id' => $code, 'name' => 'Custom Field Entity Viewer', 'email' => '${VIEWER_EMAIL}',`,
            `]);`,
            `$emp->permissions()->sync(\\App\\Models\\Permission::whereIn('name', ['customer'])->pluck('id'));`,
        ].join('\n'),
    );
}

function createForeignCompanyDefinition(code: string): {
    ulid: string;
    companyId: number;
} {
    const output = runTinker(
        [
            `$other = \\App\\Models\\Company::factory()->create();`,
            `$def = \\App\\Models\\CustomFieldDefinition::create(['company_id' => $other->id, 'entity' => 'customers',`,
            `    'code' => '${code}', 'label' => 'Rahasia ${code}', 'type' => 'text', 'required' => false,`,
            `    'is_active' => true, 'sort_order' => 1]);`,
            `echo json_encode(['ulid' => $def->ulid, 'company_id' => $other->id]);`,
        ].join('\n'),
    );
    const line = output
        .split('\n')
        .map((l) => l.trim())
        .filter((l) => l.startsWith('{'))
        .pop();
    if (!line)
        throw new Error(
            `Foreign definition not created. Output: ${output.slice(0, 800)}`,
        );

    const parsed = JSON.parse(line) as { ulid: string; company_id: number };
    return { ulid: parsed.ulid, companyId: Number(parsed.company_id) };
}

function cleanupForeignCompanyDefinition(
    companyId: number,
    definitionUlid: string,
): void {
    const id = Math.trunc(companyId);
    if (!Number.isFinite(id) || id < 1 || !ULID.test(definitionUlid))
        throw new Error(
            `Invalid foreign company cleanup input: company=${companyId}, definition=${definitionUlid}`,
        );

    runTinker(
        [
            `\\App\\Models\\CustomFieldDefinition::where('ulid', '${definitionUlid}')->delete();`,
            `\\App\\Models\\Company::where('id', ${id})->where('is_default', false)->delete();`,
        ].join('\n'),
    );
}

test('form pelanggan menampilkan field kustom dan mengirim nilainya', async ({
    page,
}) => {
    const code = `kontrak_${suffix()}`.slice(0, 60);
    const definition = await createDefinition(page, {
        entity: 'customers',
        code,
        label: `Nomor kontrak ${code}`,
        type: 'text',
    });
    const customer = await createCustomer(page, `Pelanggan Kustom ${suffix()}`);

    await openCustomers(page);
    const row = page
        .getByRole('row')
        .filter({ hasText: 'Pelanggan Kustom' })
        .first();
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();

    const section = page.getByTestId('entity-custom-fields');
    await expect(section).toBeVisible();
    const input = section.getByLabel(definition.label, { exact: false });
    await expect(input).toBeVisible();
    await input.fill('KTR-2026-0001');

    const updated = page.waitForResponse(
        (response) =>
            response.url().includes(`/api/customers/${customer.ulid}`) &&
            response.request().method() === 'PUT',
    );
    await page.getByRole('button', { name: 'Perbarui', exact: true }).click();
    expect((await updated).status()).toBe(200);

    const stored = await apiGet<{
        data: { custom_fields: Record<string, unknown> };
    }>(page, `/api/customers/${customer.ulid}`);
    expect(stored.data.custom_fields[code]).toBe('KTR-2026-0001');
});

test('daftar pelanggan menampilkan kolom field kustom yang terkonfigurasi', async ({
    page,
}) => {
    const code = `daftar_${suffix()}`.slice(0, 60);
    const definition = await createDefinition(page, {
        entity: 'customers',
        code,
        label: `Kolom ${code}`,
        type: 'text',
    });

    await openCustomers(page);

    await expect(
        page.getByRole('columnheader', { name: definition.label, exact: true }),
    ).toBeVisible();
});

test('guard multi-perusahaan: definisi perusahaan lain tidak pernah tampil', async ({
    page,
}) => {
    const code = `asing_${suffix()}`.slice(0, 60);
    const foreign = createForeignCompanyDefinition(code);

    try {
        await ensureAppOrigin(page);
        const showResponse = await page.request.fetch(
            `/api/custom-field-definitions/${foreign.ulid}`,
            {
                headers: await authHeaders(page),
            },
        );
        expect(showResponse.status()).toBe(404);

        await openCustomers(page);
        await expect(
            page.getByRole('columnheader', {
                name: `Rahasia ${code}`,
                exact: false,
            }),
        ).toHaveCount(0);
    } finally {
        cleanupForeignCompanyDefinition(foreign.companyId, foreign.ulid);
    }
});

test('pengguna tanpa permission custom_field tidak melihat bagian field kustom', async ({
    page,
}) => {
    const definition = await createDefinition(page, {
        entity: 'customers',
        code: `tanpa_hak_${suffix()}`.slice(0, 60),
        label: `Tanpa hak ${suffix()}`,
        type: 'text',
    });

    ensureViewerWithoutCustomFieldRead();
    const viewerToken = await loginApiToken(page, VIEWER_EMAIL);
    const viewerHeaders = {
        Accept: 'application/json',
        Authorization: `Bearer ${viewerToken}`,
    };
    for (const path of [
        '/api/custom-field-definitions?entity=customers',
        `/api/custom-field-definitions/${definition.ulid}`,
    ]) {
        const response = await page.request.fetch(path, {
            headers: viewerHeaders,
        });
        expect(response.status(), `GET ${path} as viewer`).toBe(403);
    }
});
