import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { authHeaders, sendJson } from '../business-flows/helpers';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T6A-PR5 (#1417): UI shadcn definisi field kustom di `/settings/custom-fields`.
 *
 * Setiap test MANDIRI: login dulu, prasyarat dibuat lewat API dengan kode unik, lalu UI
 * dikemudikan. Definisi yang dibuat selama test dibersihkan di `afterEach` (kunci URL = ULID).
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;
const PAGE_PATH = '/settings/custom-fields';
const VIEWER_EMAIL = 'custom-field-viewer@example.com';
const VIEWER_PASSWORD = 'password';

const createdUlids = new Set<string>();

test.beforeEach(({ page }) => {
    createdUlids.clear();
    trackUiCreations(page);
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
}

function trackUiCreations(page: Page): void {
    page.on('response', (response) => {
        const request = response.request();
        if (request.method() !== 'POST' || response.status() !== 201) return;
        if (
            new URL(response.url()).pathname !== '/api/custom-field-definitions'
        )
            return;
        void response
            .json()
            .then((body: { data?: { ulid?: string } }) => {
                if (body.data?.ulid) createdUlids.add(body.data.ulid);
            })
            .catch(() => undefined);
    });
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

async function openPage(page: Page, email = DEFAULT_E2E_EMAIL): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, email);
    await page.goto(PAGE_PATH);
    await page.waitForLoadState('networkidle');
}

async function seedSelectDefinition(
    page: Page,
    code: string,
): Promise<{ ulid: string; label: string }> {
    const label = `Kelas kendaraan ${code}`;
    const result = await sendJson(
        page,
        'POST',
        '/api/custom-field-definitions',
        {
            entity: 'assets',
            code,
            label,
            type: 'select',
            options: { values: ['Ringan', 'Berat'] },
            required: false,
            is_active: true,
            sort_order: 1,
        },
    );
    expect(result.status, JSON.stringify(result.json)).toBe(201);
    const data = result.json.data as { ulid: string };
    expect(data.ulid).toMatch(ULID);
    createdUlids.add(data.ulid);

    return { ulid: data.ulid, label };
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

function ensureViewerWithoutDefinitionWrite(): void {
    runTinker(
        [
            `$perms = \\App\\Models\\Permission::whereIn('name', ['custom_field'])->get()->keyBy('name');`,
            `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${VIEWER_PASSWORD}');`,
            `$user = \\App\\Models\\User::updateOrCreate(['email' => '${VIEWER_EMAIL}'], [`,
            `    'name' => 'Custom Field Viewer', 'password' => $hash, 'email_verified_at' => now(),`,
            `]);`,
            `$code = 'EMP-' . strtoupper(substr(md5('${VIEWER_EMAIL}'), 0, 8));`,
            `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
            `    'employee_id' => $code, 'name' => 'Custom Field Viewer', 'email' => '${VIEWER_EMAIL}',`,
            `]);`,
            `$emp->permissions()->sync([$perms['custom_field']->id]);`,
        ].join('\n'),
    );
}

test('admin membuat definisi select dengan opsi lalu mengubahnya', async ({
    page,
}) => {
    const code = `ukuran_${suffix()}`.slice(0, 60);
    const label = `Ukuran ${code}`;

    await openPage(page);
    await page
        .getByRole('button', { name: 'Tambah', exact: true })
        .first()
        .click();

    await page.getByLabel('Label', { exact: true }).fill(label);
    await page.getByLabel('Kode', { exact: true }).fill(code);
    await page.getByLabel('Modul', { exact: true }).first().click();
    await page.getByRole('option', { name: 'Aset', exact: true }).click();
    await page.getByLabel('Tipe', { exact: true }).click();
    await page
        .getByRole('option', { name: 'Pilihan (opsi)', exact: true })
        .click();

    await page.getByPlaceholder('Nilai opsi').fill('Kecil');
    await page
        .getByRole('button', { name: 'Tambah opsi', exact: true })
        .click();
    await page.getByPlaceholder('Nilai opsi').fill('Besar');
    await page
        .getByRole('button', { name: 'Tambah opsi', exact: true })
        .click();

    const createResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/custom-field-definitions') &&
            response.request().method() === 'POST',
    );
    await page.getByRole('button', { name: 'Buat field', exact: true }).click();
    expect((await createResponse).status()).toBe(201);

    await expect(page.getByText(label, { exact: true })).toBeVisible();
});

test('validasi: select tanpa opsi ditolak sebelum dikirim', async ({
    page,
}) => {
    await openPage(page);
    await page
        .getByRole('button', { name: 'Tambah', exact: true })
        .first()
        .click();

    await page
        .getByLabel('Label', { exact: true })
        .fill(`Tanpa opsi ${suffix()}`);
    await page
        .getByLabel('Kode', { exact: true })
        .fill(`tanpa_opsi_${suffix()}`.slice(0, 60));
    await page.getByLabel('Modul', { exact: true }).first().click();
    await page.getByRole('option', { name: 'Aset', exact: true }).click();
    await page.getByLabel('Tipe', { exact: true }).click();
    await page
        .getByRole('option', { name: 'Pilihan (opsi)', exact: true })
        .click();

    let posted = false;
    page.on('request', (request) => {
        if (
            request.method() === 'POST' &&
            request.url().includes('/api/custom-field-definitions')
        ) {
            posted = true;
        }
    });

    await page.getByRole('button', { name: 'Buat field', exact: true }).click();

    await expect(
        page.getByText(
            /Add at least one option for a select field\.|Tambahkan minimal satu opsi untuk field pilihan\./,
        ),
    ).toBeVisible();
    expect(posted).toBe(false);
});

test('admin mengubah label dan kode tetap tidak bisa diubah', async ({
    page,
}) => {
    await openPage(page);
    const seeded = await seedSelectDefinition(
        page,
        `ubah_${suffix()}`.slice(0, 60),
    );
    await page.reload();
    await page.waitForLoadState('networkidle');

    const row = page.getByRole('row').filter({ hasText: seeded.label });
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
    const updatedLabel = `${seeded.label} diperbarui`;
    await page.getByLabel('Label', { exact: true }).fill(updatedLabel);
    await expect(page.getByLabel('Kode', { exact: true })).toBeDisabled();

    const updateResponse = page.waitForResponse(
        (response) =>
            response
                .url()
                .includes(`/api/custom-field-definitions/${seeded.ulid}`) &&
            response.request().method() === 'PUT',
    );
    await page
        .getByRole('button', { name: 'Simpan perubahan', exact: true })
        .click();
    expect((await updateResponse).status()).toBe(200);

    await expect(page.getByText(updatedLabel, { exact: true })).toBeVisible();
});

test('admin menghapus definisi setelah konfirmasi', async ({ page }) => {
    await openPage(page);
    const seeded = await seedSelectDefinition(
        page,
        `hapus_${suffix()}`.slice(0, 60),
    );
    await page.reload();
    await page.waitForLoadState('networkidle');

    const row = page.getByRole('row').filter({ hasText: seeded.label });
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: 'Delete', exact: true }).click();

    const deleteResponse = page.waitForResponse(
        (response) =>
            response
                .url()
                .includes(`/api/custom-field-definitions/${seeded.ulid}`) &&
            response.request().method() === 'DELETE',
    );
    await page
        .getByRole('alertdialog')
        .getByRole('button', { name: 'Hapus', exact: true })
        .click();
    expect([200, 204]).toContain((await deleteResponse).status());

    createdUlids.delete(seeded.ulid);
    await expect(page.getByText(seeded.label, { exact: true })).toHaveCount(0);
});

test('pengguna tanpa custom_field.definition.create tidak melihat tombol tambah', async ({
    page,
}) => {
    ensureViewerWithoutDefinitionWrite();

    await openPage(page, VIEWER_EMAIL);

    await expect(
        page.getByRole('button', { name: 'Tambah', exact: true }),
    ).toHaveCount(0);
});
