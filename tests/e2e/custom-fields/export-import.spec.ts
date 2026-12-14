import { expect, test, type Page } from '@playwright/test';
import { authHeaders } from '../business-flows/helpers';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';

/**
 * T6A-PR7 (#1419): smoke ekspor/impor definisi field kustom di `/settings/custom-fields`.
 *
 * Setiap test MANDIRI: login, unggah berkas lewat UI (chunk upload), lalu periksa hasil dari respons API.
 * Definisi yang dibuat impor dibersihkan di `afterEach` lewat kunci ULID (bukan `id`).
 */

const PAGE_PATH = '/settings/custom-fields';
const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;

const createdUlids = new Set<string>();

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
}

async function openPage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, DEFAULT_E2E_EMAIL);
    await page.goto(PAGE_PATH);
    await page.waitForLoadState('networkidle');
}

async function cleanupCreated(page: Page): Promise<void> {
    const targets = [...createdUlids].map(
        (ulid) => `/api/custom-field-definitions/${ulid}`,
    );
    createdUlids.clear();
    if (targets.length === 0) return;

    const headers = await authHeaders(page);
    for (const target of targets) {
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

/**
 * Berkas CSV impor. Kolom mengikuti kontrak `CustomFieldSpreadsheet::DEFINITION_COLUMNS`.
 */
function definitionCsv(code: string, label: string): string {
    return [
        'entity,code,label,type,options,validation,required,is_active,sort_order',
        `assets,${code},"${label}",text,,,0,1,1`,
        `assets,BAD-CODE,Kode salah,text,,,0,1,2`,
    ].join('\n');
}

test('ekspor definisi mengembalikan tautan unduhan berkas xlsx', async ({
    page,
}) => {
    await openPage(page);

    const exportResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname ===
                '/api/custom-field-definitions/export' &&
            response.request().method() === 'GET',
    );

    await page
        .getByRole('button', { name: 'Ekspor Excel', exact: true })
        .click();

    const response = await exportResponse;
    expect(response.status()).toBe(200);
    const body = (await response.json()) as { url: string; filename: string };
    expect(body.filename).toMatch(/^custom_field_definitions_export_.*\.xlsx$/);
    expect(body.url).toMatch(/^https?:\/\/|^\//);
});

test('impor definisi lewat chunk upload menampilkan ringkasan dan baris gagal', async ({
    page,
}) => {
    const code = `impor_${suffix()}`.slice(0, 60);
    const label = `Impor ${code}`;

    await openPage(page);

    await page
        .getByRole('button', { name: 'Impor Excel', exact: true })
        .click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    await dialog.locator('input[type="file"]').setInputFiles({
        name: 'definisi.csv',
        mimeType: 'text/csv',
        buffer: Buffer.from(definitionCsv(code, label), 'utf8'),
    });

    const importResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname ===
                '/api/custom-field-definitions/import' &&
            response.request().method() === 'POST',
    );
    await dialog
        .getByRole('button', { name: 'Mulai impor', exact: true })
        .click();

    const response = await importResponse;
    expect(response.status()).toBe(200);
    const body = (await response.json()) as {
        created: number;
        updated: number;
        errors: { row: number; message: string }[];
    };

    expect(body.created).toBe(1);
    expect(body.errors).toHaveLength(1);
    expect(body.errors[0].row).toBe(2);

    // Ringkasan tampil di dialog (bukan hanya di jaringan).
    await expect(dialog.getByRole('status')).toContainText('Dibuat: 1');
    await expect(dialog.getByRole('status')).toContainText('Baris gagal: 1');

    // Bersihkan definisi yang dibuat impor (ULID dari daftar, bukan id).
    const list = await page.request.get(
        `/api/custom-field-definitions?entity=assets`,
        {
            headers: await authHeaders(page),
        },
    );
    const items = (await list.json()) as {
        data: { ulid: string; code: string }[];
    };
    for (const item of items.data) {
        if (item.code === code && ULID.test(item.ulid))
            createdUlids.add(item.ulid);
    }
});
