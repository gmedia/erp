import { expect, test, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import { expectResponseOk, login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T4E-PR4 (#1117): UI admin Kunci API terlingkup & Webhook.
 *
 * Setiap test MANDIRI: prasyarat (kunci/endpoint/pengiriman) disiapkan sendiri lewat API
 * (kunci URL = ULID) dengan nama unik, lalu UI berbahasa Indonesia dikemudikan. Tidak ada
 * nama cabang/perusahaan statis dan tidak ada ketergantungan antar-test.
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
const API_KEY_PATTERN = /^erp_live_[0-9a-f]{8}_[0-9a-f]{64}$/;
const API_KEY_ANYWHERE = /erp_live_[0-9a-f]{8}_[0-9a-f]{64}/;
const WEBHOOK_SECRET_PATTERN = /^whsec_[0-9a-f]{64}$/;

interface Created {
    id: number;
    ulid: string;
}

interface OpenApiSpec {
    openapi: string;
    info: { title: string };
    paths: Record<string, unknown>;
}

const OPENAPI_SPEC_PATH = '/api/api-keys/openapi.json';
const OPENAPI_HTTP_METHODS = [
    'get',
    'post',
    'put',
    'patch',
    'delete',
    'head',
    'options',
    'trace',
] as const;

/** Satu endpoint UI = satu operasi (method + path), bukan sekadar path. */
function openApiEndpointKeys(spec: OpenApiSpec): string[] {
    return Object.entries(spec.paths).flatMap(([path, item]) => {
        if (typeof item !== 'object' || item === null) return [];

        const operations = item as Record<string, unknown>;

        return OPENAPI_HTTP_METHODS.filter(
            (method) =>
                typeof operations[method] === 'object' &&
                operations[method] !== null,
        ).map((method) => `${method}:${path}`);
    });
}

/** ULID record yang dibuat per test (seed API maupun UI); dihapus di `afterEach`. */
const createdKeyUlids = new Set<string>();
const createdWebhookUlids = new Set<string>();

/** Tangkap ULID dari POST create yang dikirim UI agar ikut dibersihkan. */
function trackUiCreations(page: Page): void {
    page.on('response', (response) => {
        const request = response.request();
        if (request.method() !== 'POST' || response.status() !== 201) return;
        const path = new URL(response.url()).pathname;
        const tracked =
            path === '/api/api-keys'
                ? createdKeyUlids
                : path === '/api/webhooks'
                  ? createdWebhookUlids
                  : null;
        if (tracked === null) return;
        void response
            .json()
            .then((body: { data?: { ulid?: string } }) => {
                if (body.data?.ulid) tracked.add(body.data.ulid);
            })
            .catch(() => undefined);
    });
}

async function cleanupCreated(page: Page): Promise<void> {
    const targets = [
        ...[...createdKeyUlids].map((ulid) => `/api/api-keys/${ulid}`),
        ...[...createdWebhookUlids].map((ulid) => `/api/webhooks/${ulid}`),
    ];
    createdKeyUlids.clear();
    createdWebhookUlids.clear();
    if (targets.length === 0) return;

    const headers = await authHeaders(page);
    for (const target of targets) {
        const response = await page.request.fetch(target, {
            method: 'DELETE',
            headers,
        });
        // 404 = sudah dihapus oleh test itu sendiri (skenario hapus).
        expect(
            [200, 204, 404],
            `DELETE ${target} -> ${response.status()}`,
        ).toContain(response.status());
    }
}

test.beforeEach(({ page }) => {
    createdKeyUlids.clear();
    createdWebhookUlids.clear();
    trackUiCreations(page);
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

function slug(name: string): string {
    return name.toLowerCase().replace(/[^a-z0-9]+/g, '-');
}

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toUpperCase();
}

async function openId(page: Page, path: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(path);
    await page.waitForLoadState('networkidle');
}

async function seedApiKey(
    page: Page,
    name: string,
): Promise<{ key: Created; plain: string }> {
    const result = await sendJson(page, 'POST', '/api/api-keys', {
        name,
        scopes: ['products:read'],
        rate_limit_per_minute: 60,
    });
    expect(result.status, JSON.stringify(result.json)).toBe(201);
    const key = result.json.data as Created;
    expect(key.ulid).toMatch(ULID);
    createdKeyUlids.add(key.ulid);

    return { key, plain: String(result.json.plain_text_key) };
}

async function seedWebhook(page: Page, name: string): Promise<Created> {
    const result = await sendJson(page, 'POST', '/api/webhooks', {
        name,
        url: `https://example.com/erp-hook-${slug(name)}`,
        events: ['sales_order.confirmed'],
    });
    expect(result.status, JSON.stringify(result.json)).toBe(201);
    const endpoint = result.json.data as Created;
    expect(endpoint.ulid).toMatch(ULID);
    createdWebhookUlids.add(endpoint.ulid);

    return endpoint;
}

function runTinker(php: string): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        {
            encoding: 'utf8',
        },
    );
}

function seedDeadLetter(endpointUlid: string): void {
    runTinker(
        [
            `$endpoint = \\App\\Models\\WebhookEndpoint::where('ulid', '${endpointUlid}')->firstOrFail();`,
            `\\App\\Models\\WebhookDelivery::factory()->create([`,
            `    'webhook_endpoint_id' => $endpoint->id,`,
            `    'company_id' => $endpoint->company_id,`,
            `    'status' => 'dead_letter',`,
            `    'attempts' => 5,`,
            `    'http_status' => 503,`,
            `    'error_message' => 'http_503',`,
            `]);`,
        ].join('\n'),
    );
}

async function searchTable(
    page: Page,
    term: string,
    apiPart: string,
): Promise<Locator> {
    const search = page.getByPlaceholder(/^Cari /).first();
    const response = page.waitForResponse((r) => r.url().includes(apiPart));
    await search.fill(term);
    await search.press('Enter');
    await expectResponseOk(await response);
    const row = page.locator('tbody tr', { hasText: term }).first();
    await expect(row).toBeVisible();

    return row;
}

/** Persempit daftar kartu ke record uji agar tidak bergantung pada baris lain di halaman 1. */
async function searchMobileCards(page: Page, term: string): Promise<void> {
    const search = page.getByPlaceholder(/^Cari /).first();
    const response = page.waitForResponse((r) =>
        r.url().includes('/api/webhooks'),
    );
    await search.fill(term);
    await search.press('Enter');
    await expectResponseOk(await response);
}

async function openRowMenu(
    page: Page,
    row: Locator,
    item: string,
): Promise<void> {
    await row.getByRole('button').last().click();
    await page.getByRole('menuitem', { name: item, exact: true }).click();
}

async function revealedValue(dialog: Locator, prefix: string): Promise<string> {
    const value = (
        await dialog.getByTestId(`${prefix}-value`).innerText()
    ).trim();
    expect(value.length).toBeGreaterThan(20);

    return value;
}

async function externalStatus(page: Page, plain: string): Promise<number> {
    const response = await page
        .context()
        .request.get('/api/external/v1/products?per_page=1', {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${plain}`,
            },
        });

    return response.status();
}

test.describe('Kunci API', () => {
    test('membuat kunci dan menampilkan secret hanya sekali tanpa disimpan di browser', async ({
        page,
    }) => {
        await openId(page, '/admin/api-keys');
        const name = `Integrasi ${suffix()}`;

        await expect(
            page.getByRole('heading', { name: 'Kunci API' }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const form = page.getByRole('dialog', { name: 'Buat Kunci API' });
        await expect(form).toBeVisible();

        await form.locator('input[name="name"]').fill(name);
        await form.getByRole('checkbox', { name: 'Produk (baca)' }).click();

        const saved = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/api-keys') &&
                r.request().method() === 'POST',
        );
        await form
            .getByRole('button', { name: 'Buat kunci', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as {
            data: Created;
            plain_text_key: string;
        };
        expect(body.data.ulid).toMatch(ULID);

        const reveal = page.getByRole('dialog', { name: 'Kunci API dibuat' });
        await expect(reveal).toBeVisible();
        const shown = await revealedValue(reveal, 'api-key-secret');
        expect(shown).toMatch(API_KEY_PATTERN);
        expect(shown).toBe(body.plain_text_key);
        await expect(
            reveal.getByText(/hanya ditampilkan sekali/),
        ).toBeVisible();
        await expect(reveal.getByTestId('api-key-secret-copy')).toBeVisible();

        await reveal
            .getByRole('button', { name: 'Sudah saya simpan, tutup' })
            .click();
        await expect(reveal).not.toBeVisible();

        // Plaintext tidak pernah dipersist di storage browser.
        const persisted = await page.evaluate(
            (secret) =>
                JSON.stringify({ ...localStorage }).includes(secret) ||
                JSON.stringify({ ...sessionStorage }).includes(secret),
            shown,
        );
        expect(persisted).toBe(false);

        const row = await searchTable(page, name, '/api/api-keys');
        await expect(row).toContainText('erp_live_');
        await expect(row).not.toContainText(shown);
        await expect(row).toContainText('Aktif');
    });

    test('merotasi kunci: kunci lama tidak berlaku dan kunci baru tampil sekali', async ({
        page,
    }) => {
        await login(page);
        const name = `Rotasi ${suffix()}`;
        const { plain: oldKey } = await seedApiKey(page, name);
        expect(await externalStatus(page, oldKey)).toBe(200);

        await openId(page, '/admin/api-keys');
        const row = await searchTable(page, name, '/api/api-keys');
        await openRowMenu(page, row, 'Rotasi kunci');

        const confirm = page.getByRole('alertdialog', {
            name: 'Rotasi kunci API ini?',
        });
        await expect(confirm).toBeVisible();
        const rotated = page.waitForResponse(
            (r) =>
                r.url().endsWith('/rotate') && r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, rotasi' }).click();
        await expectResponseOk(await rotated);

        const reveal = page.getByRole('dialog', { name: 'Kunci API dirotasi' });
        await expect(reveal).toBeVisible();
        const newKey = await revealedValue(reveal, 'api-key-secret');
        expect(newKey).toMatch(API_KEY_PATTERN);
        expect(newKey).not.toBe(oldKey);
        await reveal
            .getByRole('button', { name: 'Sudah saya simpan, tutup' })
            .click();
        await expect(reveal).not.toBeVisible();

        expect(await externalStatus(page, oldKey)).toBe(401);
        expect(await externalStatus(page, newKey)).toBe(200);
    });

    test('mencabut kunci lewat dialog konfirmasi dan status berubah menjadi Dicabut', async ({
        page,
    }) => {
        await login(page);
        const name = `Cabut ${suffix()}`;
        const { key, plain } = await seedApiKey(page, name);

        await openId(page, '/admin/api-keys');
        const row = await searchTable(page, name, '/api/api-keys');
        await openRowMenu(page, row, 'Cabut kunci');

        const confirm = page.getByRole('alertdialog', {
            name: 'Cabut kunci API ini?',
        });
        await expect(confirm).toBeVisible();
        const revoked = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/api-keys/${key.ulid}/revoke`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, cabut' }).click();
        await expectResponseOk(await revoked);

        await expect(confirm).not.toBeVisible();
        await expect(
            page.locator('tbody tr', { hasText: name }).first(),
        ).toContainText('Dicabut');
        expect(await externalStatus(page, plain)).toBe(401);
    });

    test('membuka panel log pemakaian yang memuat permintaan API eksternal', async ({
        page,
    }) => {
        await login(page);
        const name = `Log ${suffix()}`;
        const { plain } = await seedApiKey(page, name);
        expect(await externalStatus(page, plain)).toBe(200);

        await openId(page, '/admin/api-keys');
        const row = await searchTable(page, name, '/api/api-keys');
        await openRowMenu(page, row, 'Log pemakaian');

        const drawer = page.getByTestId('api-key-usage-drawer');
        await expect(drawer).toBeVisible();
        const item = drawer.getByTestId('api-key-usage-drawer-item').first();
        await expect(item).toBeVisible();
        await expect(item).toContainText('/api/external/v1/products');
        await expect(item).toContainText('200');
    });

    test('menghapus kunci lewat dialog dengan pesan bernama kunci dan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const name = `Hapus ${suffix()}`;
        const { key } = await seedApiKey(page, name);

        await openId(page, '/admin/api-keys');
        const row = await searchTable(page, name, '/api/api-keys');
        await openRowMenu(page, row, 'Delete');

        const confirm = page.getByRole('alertdialog', {
            name: 'Apakah Anda yakin?',
        });
        await expect(confirm).toBeVisible();
        await expect(confirm).toContainText(
            `Kunci API ${name} akan dihapus permanen`,
        );
        await expect(confirm).not.toContainText('{name}');

        const deleted = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/api-keys/${key.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm
            .getByRole('button', { name: 'Hapus', exact: true })
            .click();
        await expectResponseOk(await deleted);

        await expect(confirm).not.toBeVisible();
        await expect(page.locator('tbody tr', { hasText: name })).toHaveCount(
            0,
        );
    });

    test('menjelajahi kontrak OpenAPI 3.1 lalu mengunduh dan menyalin tanpa kunci asli', async ({
        page,
    }) => {
        const specRequests: string[] = [];
        page.on('request', (request) => {
            if (new URL(request.url()).pathname === OPENAPI_SPEC_PATH) {
                specRequests.push(request.url());
            }
        });

        await openId(page, '/admin/api-keys');
        const spec = await apiGet<OpenApiSpec>(page, OPENAPI_SPEC_PATH);
        const paths = Object.keys(spec.paths);
        const endpoints = openApiEndpointKeys(spec);

        expect(endpoints).toEqual(
            expect.arrayContaining([
                'post:/products',
                'patch:/products/{code}',
                'post:/sales-orders',
            ]),
        );

        // Kontrak baru diminta saat tab dibuka, bukan saat halaman dimuat.
        expect(specRequests).toHaveLength(0);
        await page.getByRole('tab', { name: 'Kontrak OpenAPI 3.1' }).click();

        const panel = page.getByTestId('openapi-contract-panel');
        await expect(panel).toBeVisible();
        expect(specRequests).toHaveLength(1);
        await expect(panel.getByTestId('openapi-title')).toHaveText(
            spec.info.title,
        );
        await expect(panel.getByTestId('openapi-version')).toHaveText(
            `OpenAPI ${spec.openapi}`,
        );
        await expect(panel.getByTestId('openapi-endpoint-count')).toHaveText(
            String(endpoints.length),
        );
        await expect(panel.getByTestId('openapi-endpoint')).toHaveCount(
            endpoints.length,
        );

        // Endpoint pertama terbuka: parameter, field respons, dan contoh curl tanpa kunci asli.
        const first = panel.locator(`[data-endpoint="${endpoints[0]}"]`);
        await expect(first.getByTestId('openapi-fields-table')).toBeVisible();
        await expect(first.getByTestId('openapi-endpoint-curl')).toContainText(
            'Authorization: Bearer <api_key>',
        );

        await panel.getByTestId('openapi-search').fill('outstanding_amount');
        await expect(
            panel.getByTestId('openapi-endpoint-path').first(),
        ).toContainText('/customer-invoices');
        const matched = await panel.getByTestId('openapi-endpoint').count();
        expect(matched).toBeGreaterThan(0);
        await expect(panel.getByTestId('openapi-endpoint-count')).toHaveText(
            `${matched} / ${endpoints.length}`,
        );

        await panel.getByTestId('openapi-search').fill('zzz-tidak-ada');
        await expect(panel.getByTestId('openapi-empty')).toContainText(
            'Tidak ada endpoint yang cocok dengan pencarian.',
        );
        await panel
            .getByTestId('openapi-empty')
            .getByRole('button', { name: 'Kosongkan pencarian' })
            .click();
        await expect(panel.getByTestId('openapi-endpoint')).toHaveCount(
            endpoints.length,
        );

        const downloading = page.waitForEvent('download');
        await panel.getByTestId('openapi-download').click();
        const download = await downloading;
        expect(download.suggestedFilename()).toBe('openapi.json');
        const downloaded = JSON.parse(
            readFileSync(await download.path(), 'utf8'),
        ) as OpenApiSpec;
        expect(downloaded.openapi).toBe(spec.openapi);
        expect(downloaded.info.title).toBe(spec.info.title);
        expect(Object.keys(downloaded.paths)).toEqual(paths);
        expect(JSON.stringify(downloaded)).not.toMatch(API_KEY_ANYWHERE);

        await page
            .context()
            .grantPermissions(['clipboard-read', 'clipboard-write']);
        await panel.getByTestId('openapi-copy-curl').click();
        await expect(
            page.getByText('Tersalin ke papan klip.').first(),
        ).toBeVisible();
        const copied = await page.evaluate(() =>
            navigator.clipboard.readText(),
        );
        expect(copied).toContain('Authorization: Bearer <api_key>');
        expect(copied).toContain('/api/external/v1/');
        expect(copied).not.toMatch(API_KEY_ANYWHERE);

        await page.getByRole('tab', { name: 'Kunci API' }).click();
        await expect(page.getByTestId('search-input')).toBeVisible();
    });

    test('menampilkan kesalahan saat kontrak OpenAPI gagal dimuat lalu pulih lewat Coba lagi', async ({
        page,
    }) => {
        let attempts = 0;
        await page.route(`**${OPENAPI_SPEC_PATH}`, async (route) => {
            attempts += 1;
            if (attempts === 1) {
                await route.fulfill({
                    status: 500,
                    contentType: 'application/json',
                    body: JSON.stringify({ message: 'Server error' }),
                });

                return;
            }
            await route.continue();
        });

        await openId(page, '/admin/api-keys');
        await page.getByRole('tab', { name: 'Kontrak OpenAPI 3.1' }).click();

        const failure = page.getByTestId('openapi-error');
        await expect(failure).toContainText('Gagal memuat kontrak OpenAPI.');
        await failure.getByRole('button', { name: 'Coba lagi' }).click();

        await expect(page.getByTestId('openapi-contract-panel')).toBeVisible();
        expect(attempts).toBe(2);
    });

    test('mengunduh paket integrator Postman v2.1 dan SDK TypeScript dari kontrak OpenAPI', async ({
        page,
    }) => {
        await openId(page, '/admin/api-keys');
        await page.getByRole('tab', { name: 'Kontrak OpenAPI 3.1' }).click();
        const panel = page.getByTestId('openapi-contract-panel');
        await expect(panel).toBeVisible();

        const openApiDownloading = page.waitForEvent('download');
        await panel.getByTestId('openapi-download').click();
        const openApiDownload = await openApiDownloading;
        expect(openApiDownload.suggestedFilename()).toBe('openapi.json');
        const openApi = JSON.parse(
            readFileSync(await openApiDownload.path(), 'utf8'),
        ) as OpenApiSpec;
        expect(openApi.openapi).toMatch(/^3\.1\./);

        const postmanResponsePromise = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    '/api/api-keys/integrator-pack/postman' &&
                response.request().method() === 'GET',
        );
        const postmanDownloading = page.waitForEvent('download');
        await panel.getByTestId('integrator-pack-postman').click();
        expect((await postmanResponsePromise).status()).toBe(200);
        const postmanDownload = await postmanDownloading;
        expect(postmanDownload.suggestedFilename()).toBe(
            'erp-external-v1-postman.json',
        );
        const postmanRaw = readFileSync(await postmanDownload.path(), 'utf8');
        const postman = JSON.parse(postmanRaw) as {
            info: { schema: string };
        };
        expect(postman.info.schema).toBe(
            'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
        );
        expect(postmanRaw).toContain('{{baseUrl}}');

        const typescriptResponsePromise = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    '/api/api-keys/integrator-pack/typescript' &&
                response.request().method() === 'GET',
        );
        const typescriptDownloading = page.waitForEvent('download');
        await panel.getByTestId('integrator-pack-typescript').click();
        expect((await typescriptResponsePromise).status()).toBe(200);
        const typescriptDownload = await typescriptDownloading;
        expect(typescriptDownload.suggestedFilename()).toBe(
            'erp-external-v1-client.ts',
        );
        const client = readFileSync(await typescriptDownload.path(), 'utf8');
        expect(client).toMatch(/export\s+class\s+ErpExternalClient\b/);
    });

    test('menampilkan tombol paket integrator pada ponsel tanpa overflow horizontal', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openId(page, '/admin/api-keys');
        await page.getByRole('tab', { name: 'Kontrak OpenAPI 3.1' }).click();

        const panel = page.getByTestId('openapi-contract-panel');
        await expect(panel).toBeVisible();
        await expect(panel.getByTestId('openapi-download')).toBeVisible();

        const postman = panel.getByTestId('integrator-pack-postman');
        const typescript = panel.getByTestId('integrator-pack-typescript');
        await expect(postman).toBeVisible();
        await expect(typescript).toBeVisible();
        await expect(postman).toContainText('Postman v2.1');
        await expect(typescript).toContainText('SDK TypeScript');

        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
    });
});

test.describe('Webhook', () => {
    test('membuat endpoint dan menampilkan signing secret hanya sekali', async ({
        page,
    }) => {
        await openId(page, '/admin/webhooks');
        const name = `Sinkron ${suffix()}`;

        await expect(
            page.getByRole('heading', { name: 'Webhook' }),
        ).toBeVisible();
        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const form = page.getByRole('dialog', {
            name: 'Buat Endpoint Webhook',
        });
        await expect(form).toBeVisible();

        await form.locator('input[name="name"]').fill(name);
        await form
            .locator('input[name="url"]')
            .fill(`https://example.com/erp-hook-${slug(name)}`);
        await form
            .getByRole('checkbox', { name: /sales_order\.confirmed/ })
            .click();

        const saved = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/webhooks') &&
                r.request().method() === 'POST',
        );
        await form
            .getByRole('button', { name: 'Buat endpoint', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as {
            data: Created;
            signing_secret: string;
        };
        expect(body.data.ulid).toMatch(ULID);

        const reveal = page.getByRole('dialog', {
            name: 'Endpoint webhook dibuat',
        });
        await expect(reveal).toBeVisible();
        const shown = await revealedValue(reveal, 'webhook-secret');
        expect(shown).toMatch(WEBHOOK_SECRET_PATTERN);
        expect(shown).toBe(body.signing_secret);
        await expect(
            reveal.getByText(/hanya ditampilkan sekali/),
        ).toBeVisible();
        await reveal
            .getByRole('button', { name: 'Sudah saya simpan, tutup' })
            .click();
        await expect(reveal).not.toBeVisible();

        const row = await searchTable(page, name, '/api/webhooks');
        await expect(row).toContainText('sales_order.confirmed');
        await expect(row).toContainText('Aktif');
        await expect(row).not.toContainText(shown);
    });

    test('merotasi secret: secret baru tampil sekali dengan banner jendela tenggang', async ({
        page,
    }) => {
        await login(page);
        const name = `Rotasi ${suffix()}`;
        await seedWebhook(page, name);

        await openId(page, '/admin/webhooks');
        const row = await searchTable(page, name, '/api/webhooks');
        await openRowMenu(page, row, 'Rotasi secret');

        const confirm = page.getByRole('alertdialog', {
            name: 'Rotasi signing secret?',
        });
        await expect(confirm).toBeVisible();
        const rotated = page.waitForResponse(
            (r) =>
                r.url().endsWith('/rotate-secret') &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ya, rotasi' }).click();
        await expectResponseOk(await rotated);

        const reveal = page.getByRole('dialog', {
            name: 'Signing secret dirotasi',
        });
        await expect(reveal).toBeVisible();
        expect(await revealedValue(reveal, 'webhook-secret')).toMatch(
            WEBHOOK_SECRET_PATTERN,
        );
        await expect(reveal.getByTestId('webhook-secret-notice')).toContainText(
            'tanpa downtime',
        );
        await reveal
            .getByRole('button', { name: 'Sudah saya simpan, tutup' })
            .click();
        await expect(reveal).not.toBeVisible();

        await expect(
            page.locator('tbody tr', { hasText: name }).first(),
        ).toContainText('Dua secret aktif');
    });

    test('mengirim ping uji dan membuka log pengiriman dengan kirim ulang untuk dead letter', async ({
        page,
    }) => {
        await login(page);
        const name = `Pengiriman ${suffix()}`;
        const endpoint = await seedWebhook(page, name);
        seedDeadLetter(endpoint.ulid);

        await openId(page, '/admin/webhooks');
        const row = await searchTable(page, name, '/api/webhooks');
        await openRowMenu(page, row, 'Kirim ping uji');

        const pingConfirm = page.getByRole('alertdialog', {
            name: 'Kirim ping uji?',
        });
        const pinged = page.waitForResponse(
            (r) =>
                r.url().endsWith('/test-ping') &&
                r.request().method() === 'POST',
        );
        await pingConfirm.getByRole('button', { name: 'Kirim ping' }).click();
        expect((await pinged).status()).toBe(202);

        await openRowMenu(page, row, 'Log pengiriman');
        const drawer = page.getByTestId('webhook-deliveries-drawer');
        await expect(drawer).toBeVisible();

        const deadLetter = drawer
            .getByTestId('webhook-deliveries-drawer-item')
            .filter({ hasText: 'Dead letter' })
            .first();
        await expect(deadLetter).toBeVisible();
        await expect(deadLetter).toContainText('503');

        const replayed = page.waitForResponse(
            (r) =>
                r.url().includes('/replay') && r.request().method() === 'POST',
        );
        await deadLetter.getByTestId('webhook-delivery-replay').click();
        expect((await replayed).status()).toBe(202);

        // Endpoint juga menerima ping uji: ada pengiriman lain di riwayat (bukan hanya dead letter).
        const history = await apiGet<{ data: Array<{ event: string }> }>(
            page,
            `/api/webhooks/${endpoint.ulid}/deliveries?per_page=15`,
        );
        expect(
            history.data.some((delivery) => delivery.event === 'webhook.ping'),
        ).toBe(true);
    });

    test('menampilkan daftar endpoint sebagai kartu di ponsel', async ({
        page,
    }) => {
        await login(page);
        const name = `Ponsel ${suffix()}`;
        await seedWebhook(page, name);
        await page.setViewportSize({ width: 390, height: 844 });

        await openId(page, '/admin/webhooks');
        await expect(page.getByTestId('mobile-card-list')).toBeVisible();
        await searchMobileCards(page, name);
        const card = page
            .getByTestId('mobile-card')
            .filter({ hasText: name })
            .first();
        await expect(card).toBeVisible();
        await expect(card).toContainText('sales_order.confirmed');
    });

    test('menghapus endpoint lewat dialog dengan pesan bernama endpoint dan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const name = `Hapus ${suffix()}`;
        const endpoint = await seedWebhook(page, name);

        await openId(page, '/admin/webhooks');
        const row = await searchTable(page, name, '/api/webhooks');
        await openRowMenu(page, row, 'Delete');

        const confirm = page.getByRole('alertdialog', {
            name: 'Apakah Anda yakin?',
        });
        await expect(confirm).toBeVisible();
        await expect(confirm).toContainText(
            `Endpoint webhook ${name} beserta riwayat pengirimannya akan dihapus permanen`,
        );
        await expect(confirm).not.toContainText('{name}');

        const deleted = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/webhooks/${endpoint.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm
            .getByRole('button', { name: 'Hapus', exact: true })
            .click();
        await expectResponseOk(await deleted);

        await expect(confirm).not.toBeVisible();
        await expect(page.locator('tbody tr', { hasText: name })).toHaveCount(
            0,
        );
    });

    test('menu aksi kartu ponsel sama dengan desktop dan tidak kosong', async ({
        page,
    }) => {
        await login(page);
        const name = `Menu ${suffix()}`;
        await seedWebhook(page, name);
        await page.setViewportSize({ width: 390, height: 844 });

        await openId(page, '/admin/webhooks');
        await searchMobileCards(page, name);
        const card = page
            .getByTestId('mobile-card')
            .filter({ hasText: name })
            .first();
        await expect(card).toBeVisible();

        await card
            .getByTestId('mobile-card-actions')
            .getByRole('button')
            .click();
        for (const item of [
            'Edit',
            'Delete',
            'Log pengiriman',
            'Rotasi secret',
            'Kirim ping uji',
        ]) {
            await expect(
                page.getByRole('menuitem', { name: item, exact: true }),
            ).toBeVisible();
        }
    });
});
