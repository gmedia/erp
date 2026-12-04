import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * Impor karyawan lewat ImportDialog memakai chunk upload (#847, U5 PR 2) tanpa
 * mock: init -> chunk -> complete -> cek struktur -> impor, semuanya ke backend
 * nyata. Setiap test membuat data acuannya sendiri (departemen, jabatan,
 * cabang) dan email unik, sehingga tidak bergantung pada urutan atau data lain.
 */

const HEADER = [
    'employee_id',
    'name',
    'email',
    'phone',
    'department',
    'position',
    'branch',
    'salary',
    'hire_date',
    'employment_status',
    'termination_date',
].join(',');

async function readBearerToken(page: Page): Promise<string> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    expect(token, 'token Bearer harus ada setelah login').toBeTruthy();

    return token as string;
}

async function createNamed(
    page: Page,
    route: 'departments' | 'positions' | 'branches',
    name: string,
): Promise<void> {
    const token = await readBearerToken(page);
    const response = await page.request.post(`/api/${route}`, {
        headers: {
            Authorization: `Bearer ${token}`,
            Accept: 'application/json',
        },
        data: { name },
    });
    expect(response.status(), `buat ${route} "${name}"`).toBeLessThan(300);
}

async function seedDependencies(page: Page, suffix: string) {
    const department = `Departemen Impor ${suffix}`;
    const position = `Jabatan Impor ${suffix}`;
    const branch = `Cabang Impor ${suffix}`;

    await createNamed(page, 'departments', department);
    await createNamed(page, 'positions', position);
    await createNamed(page, 'branches', branch);

    return { department, position, branch };
}

function buildCsv(
    suffix: string,
    email: string,
    deps: { department: string; position: string; branch: string },
): string {
    const row = [
        `EMP-${suffix}`,
        `Karyawan Impor ${suffix}`,
        email,
        '081234567890',
        deps.department,
        deps.position,
        deps.branch,
        '8000000',
        '2024-01-01',
        'regular',
        '',
    ].join(',');

    return `${HEADER}\n${row}\n`;
}

async function openImportDialog(page: Page) {
    await page.goto('/employees');
    const trigger = page
        .getByRole('button', { name: /^(import|impor)$/i })
        .first();
    await expect(trigger).toBeVisible({ timeout: 15000 });
    await trigger.click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    return dialog;
}

test.describe('Impor karyawan dengan chunk upload (#847)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('unggah chunk, cek struktur, lalu impor memakai token yang sama', async ({
        page,
    }) => {
        const suffix = `${Date.now()}`.slice(-8);
        const email = `impor.chunk.${suffix}@example.com`;
        const deps = await seedDependencies(page, suffix);

        const dialog = await openImportDialog(page);

        const uploaded = page.waitForResponse(
            (response) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
                response.request().method() === 'POST',
        );
        await dialog.locator('input[type="file"]').setInputFiles({
            name: `karyawan-${suffix}.csv`,
            mimeType: 'text/csv',
            buffer: Buffer.from(buildCsv(suffix, email, deps)),
        });
        expect((await uploaded).status()).toBe(200);
        await expect(
            dialog.getByText(/^(Siap|Ready): karyawan-/),
        ).toBeVisible();

        const checked = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes('/api/employees/import/structure-check') &&
                response.request().method() === 'POST',
        );
        await dialog.getByTestId('import-structure-check-button').click();
        expect((await checked).status()).toBe(200);
        await expect(
            dialog.getByTestId('import-structure-check-result'),
        ).toBeVisible();

        const imported = page.waitForResponse(
            (response) =>
                response.url().includes('/api/employees/import') &&
                !response.url().includes('structure-check') &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: /^(import|impor)$/i }).click();
        expect((await imported).status()).toBe(200);

        const searchInput = page.getByPlaceholder(
            /Search employees|Cari karyawan/i,
        );
        await expect(searchInput).toBeVisible({ timeout: 15000 });
        const listed = page.waitForResponse(
            (response) =>
                response.url().includes('/api/employees') &&
                response.request().method() === 'GET',
        );
        await searchInput.fill(email);
        await searchInput.press('Enter');
        await listed;

        await expect(page.getByText(email)).toBeVisible({ timeout: 10000 });
    });

    test('cek struktur tidak mengonsumsi token: impor tetap berhasil sesudahnya', async ({
        page,
    }) => {
        const suffix = `${Date.now()}`.slice(-8);
        const email = `impor.ulang.${suffix}@example.com`;
        const deps = await seedDependencies(page, suffix);

        const dialog = await openImportDialog(page);

        const uploaded = page.waitForResponse(
            (response) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
                response.request().method() === 'POST',
        );
        await dialog.locator('input[type="file"]').setInputFiles({
            name: `karyawan-${suffix}.csv`,
            mimeType: 'text/csv',
            buffer: Buffer.from(buildCsv(suffix, email, deps)),
        });
        await uploaded;

        for (let attempt = 0; attempt < 2; attempt++) {
            const checked = page.waitForResponse(
                (response) =>
                    response
                        .url()
                        .includes('/api/employees/import/structure-check') &&
                    response.request().method() === 'POST',
            );
            await dialog.getByTestId('import-structure-check-button').click();
            expect((await checked).status()).toBe(200);
        }

        const imported = page.waitForResponse(
            (response) =>
                response.url().includes('/api/employees/import') &&
                !response.url().includes('structure-check') &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: /^(import|impor)$/i }).click();
        expect((await imported).status()).toBe(200);
    });
});
