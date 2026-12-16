import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    DEFAULT_E2E_EMAIL,
    DEFAULT_E2E_PASSWORD,
    expectResponseOk,
    login,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T6A-PR10 (#1422): E2E Pivot BI builder di `/reports/pivot-builder`.
 *
 * Aplikasi berjalan dalam locale `id`, sehingga label yang dipakai adalah teks Indonesia dari
 * `lang/id/pivot_bi.json`. Setiap test MANDIRI: pengguna tanpa izin dibuat lewat tinker (idempoten),
 * tidak bergantung pada akun atau urutan test lain.
 */

const PAGE_PATH = '/reports/pivot-builder';
const NO_RUN_EMAIL = 'pivot-no-run@example.com';
const NO_RUN_PASSWORD = 'password';

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

async function openBuilder(page: Page): Promise<void> {
    const datasetsResponse = page.waitForResponse(
        (r) => r.url().includes('/api/pivot-datasets'),
        { timeout: 30000 },
    );
    await page.goto(PAGE_PATH);
    await page.waitForURL(`**${PAGE_PATH}`, { timeout: 15000 });
    await expectResponseOk(await datasetsResponse);
}

async function pickDataset(page: Page, label: string): Promise<void> {
    await page.getByRole('combobox', { name: 'Dataset' }).click();
    await page.getByRole('option', { name: label, exact: true }).click();
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

/**
 * Pengguna tanpa `pivot_report.run` (hanya izin `customer`), idempoten per email.
 */
function ensureUserWithoutRun(): void {
    runTinker(
        [
            `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${NO_RUN_PASSWORD}');`,
            `$user = \\App\\Models\\User::updateOrCreate(['email' => '${NO_RUN_EMAIL}'], [`,
            `    'name' => 'Pivot Tanpa Run', 'password' => $hash, 'email_verified_at' => now(),`,
            `]);`,
            `$code = 'EMP-' . strtoupper(substr(md5('${NO_RUN_EMAIL}'), 0, 8));`,
            `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
            `    'employee_id' => $code, 'name' => 'Pivot Tanpa Run', 'email' => '${NO_RUN_EMAIL}',`,
            `]);`,
            `$emp->permissions()->sync(\\App\\Models\\Permission::whereIn('name', ['customer'])->pluck('id'));`,
        ].join('\n'),
    );
}

async function loginApiToken(
    page: Page,
    email: string,
    password: string,
): Promise<string> {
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

const savedPivotUlids: string[] = [];

test.afterEach(async ({ page }) => {
    if (savedPivotUlids.length === 0) return;

    const token = await loginApiToken(
        page,
        DEFAULT_E2E_EMAIL,
        DEFAULT_E2E_PASSWORD,
    );
    for (const ulid of savedPivotUlids.splice(0)) {
        await page.request.delete(`/api/pivot-report-definitions/${ulid}`, {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
        });
    }
});

const PIVOT_PAYLOAD = {
    dataset: 'sales_orders',
    date_from: '2027-01-01',
    date_to: '2027-01-31',
    rows: ['status'],
    columns: [],
    metrics: ['count'],
    filters: [],
};

test.describe('Pivot BI builder', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('admin dapat menyusun, pratinjau, menyimpan, dan mengekspor pivot', async ({
        page,
    }) => {
        await openBuilder(page);

        await expect(
            page.getByRole('heading', { name: 'Penyusun Pivot' }),
        ).toBeVisible();

        await pickDataset(page, 'Sales Orders');

        await page
            .getByRole('combobox', { name: 'Tambah dimensi' })
            .first()
            .click();
        await page.getByRole('option', { name: 'Status', exact: true }).click();

        await page.getByRole('combobox', { name: 'Tambah metrik' }).click();
        await page.getByRole('option', { name: 'Count', exact: true }).click();

        await page.getByRole('button', { name: 'Tambah filter' }).click();
        await page
            .getByRole('textbox', { name: 'Nilai filter' })
            .fill('confirmed');

        const [runResponse] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/pivot-reports/run') &&
                    r.request().method() === 'POST',
                { timeout: 30000 },
            ),
            page
                .getByRole('button', { name: 'Pratinjau', exact: true })
                .click(),
        ]);
        await expectResponseOk(runResponse);
        await expect(page.getByRole('table').first()).toBeVisible();

        await page.getByLabel('Nama definisi').fill(`E2E Pivot ${Date.now()}`);

        const [saveResponse] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/pivot-report-definitions') &&
                    r.request().method() === 'POST',
                { timeout: 30000 },
            ),
            page
                .getByRole('button', { name: 'Simpan definisi', exact: true })
                .click(),
        ]);
        await expectResponseOk(saveResponse);
        const saved = (await saveResponse.json()) as { data: { ulid: string } };
        savedPivotUlids.push(saved.data.ulid);

        const [exportResponse] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.url().includes('/api/pivot-reports/export') &&
                    r.request().method() === 'POST',
                { timeout: 30000 },
            ),
            page
                .getByRole('button', { name: 'Ekspor Excel', exact: true })
                .click(),
        ]);
        await expectResponseOk(exportResponse);
    });

    test('tombol Pratinjau dan Ekspor Excel tampil untuk pengguna dengan pivot_report.run', async ({
        page,
    }) => {
        await openBuilder(page);
        await pickDataset(page, 'Sales Orders');

        await expect(
            page.getByRole('button', { name: 'Pratinjau', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Ekspor Excel', exact: true }),
        ).toBeVisible();
    });
});

test.describe('Pivot BI builder: gerbang izin dan validasi', () => {
    test('pengguna tanpa pivot_report.run ditolak 403 pada pratinjau dan ekspor', async ({
        page,
    }) => {
        ensureUserWithoutRun();
        const token = await loginApiToken(page, NO_RUN_EMAIL, NO_RUN_PASSWORD);
        const headers = {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        };

        for (const path of [
            '/api/pivot-reports/run',
            '/api/pivot-reports/export',
        ]) {
            const response = await page.request.post(path, {
                headers,
                data: PIVOT_PAYLOAD,
            });
            expect(response.status(), `POST ${path} tanpa run`).toBe(403);
        }
    });

    test('pengguna tanpa izin pivot_report tidak bisa membaca daftar dataset', async ({
        page,
    }) => {
        ensureUserWithoutRun();
        const token = await loginApiToken(page, NO_RUN_EMAIL, NO_RUN_PASSWORD);

        const response = await page.request.get('/api/pivot-datasets', {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
        });
        expect(response.status()).toBe(403);
    });

    test('dataset di luar whitelist ditolak 422', async ({ page }) => {
        const adminToken = await loginApiToken(
            page,
            DEFAULT_E2E_EMAIL,
            DEFAULT_E2E_PASSWORD,
        );

        const response = await page.request.post('/api/pivot-reports/run', {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${adminToken}`,
            },
            data: { ...PIVOT_PAYLOAD, dataset: 'users' },
        });
        expect(response.status()).toBe(422);
    });
});
