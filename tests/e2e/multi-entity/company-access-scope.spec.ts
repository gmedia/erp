import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import {
    DEFAULT_E2E_PASSWORD,
    expectResponseOk,
    login,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * E2E aturan akses master perusahaan (#1944): pengguna berizin `company.*` tanpa `view_all_companies`
 * hanya mengelola perusahaannya sendiri, tetapi tetap bisa memilih perusahaan lawan pada transaksi antar
 * perusahaan. Data uji dibuat sendiri dan dihapus di `afterAll` agar spec lain kembali ke satu perusahaan.
 */

// Unik per worker agar aman dijalankan paralel dan diulang.
const SUFFIX =
    `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 5)}`.toUpperCase();
const USER_EMAIL = `company-scoped-${SUFFIX.toLowerCase()}@example.com`;
const OWN = {
    code: `NDS-${SUFFIX}`,
    name: `PT Nusantara Distribusi ${SUFFIX}`,
};
const COUNTERPARTY = {
    code: `NLU-${SUFFIX}`,
    name: `PT Nusantara Logistik ${SUFFIX}`,
};
const PERMISSIONS = [
    'company',
    'company.create',
    'company.edit',
    'company.delete',
    'intercompany_transaction',
    'intercompany_transaction.create',
    'currency',
    'account',
];

function tinker(lines: string[]): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${lines.join('\n')}`],
        { stdio: 'inherit' },
    );
}

function createFixtures(): void {
    tinker([
        `$own = \\App\\Models\\Company::create(['code' => '${OWN.code}', 'name' => '${OWN.name}']);`,
        `\\App\\Models\\Company::create(['code' => '${COUNTERPARTY.code}', 'name' => '${COUNTERPARTY.name}']);`,
        `$user = \\App\\Models\\User::factory()->create(['name' => 'Ratna Kusuma', 'email' => '${USER_EMAIL}']);`,
        `$employee = \\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => 'Ratna Kusuma', 'email' => '${USER_EMAIL}']);`,
        `\\App\\Models\\Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $own->id]);`,
        `$employee->permissions()->sync(\\App\\Models\\Permission::whereIn('name', ${JSON.stringify(PERMISSIONS)})->pluck('id'));`,
    ]);
}

function removeFixtures(): void {
    tinker([
        `$companyIds = \\App\\Models\\Company::whereIn('code', ['${OWN.code}', '${COUNTERPARTY.code}'])->pluck('id');`,
        `\\App\\Models\\IntercompanyTransaction::whereIn('source_company_id', $companyIds)->delete();`,
        `\\App\\Models\\Employee::where('email', '${USER_EMAIL}')->delete();`,
        `\\App\\Models\\User::where('email', '${USER_EMAIL}')->delete();`,
        `\\App\\Models\\Company::whereIn('id', $companyIds)->delete();`,
    ]);
}

test.describe('Akses perusahaan tanpa view_all_companies', () => {
    test.beforeAll(() => createFixtures());

    test.afterAll(() => removeFixtures());

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, USER_EMAIL, DEFAULT_E2E_PASSWORD, {
            requireDashboard: false,
        });
    });

    test('halaman perusahaan hanya memuat perusahaan sendiri, tanpa tambah dan hapus, dengan induk terkunci', async ({
        page,
    }) => {
        await page.goto('/companies');
        const rows = page.locator('tbody tr');
        await expect(rows.first()).toContainText(OWN.code);
        await expect(rows).toHaveCount(1);
        await expect(page.getByTestId('add-button')).toHaveCount(0);

        await rows.first().getByRole('button').last().click();
        const edit = page.getByRole('menuitem', { name: 'Edit' });
        await expect(edit).toBeVisible();
        await expect(
            page.getByRole('menuitem', { name: 'Delete' }),
        ).toHaveCount(0);
        await edit.click();

        const dialog = page.getByRole('dialog', { name: 'Ubah Perusahaan' });
        await expect(
            dialog.getByRole('combobox', { name: 'Perusahaan induk' }),
        ).toBeDisabled();
        await dialog
            .locator('input[name="legal_name"]')
            .fill(`${OWN.name} Tbk`);
        const saved = page.waitForResponse(
            (response) =>
                response.url().includes('/api/companies/') &&
                response.request().method() === 'PUT',
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expectResponseOk(await saved);
        await expect(dialog).toBeHidden();
        await expect(rows.first()).toContainText(`${OWN.name} Tbk`);
    });

    test('formulir transaksi antar perusahaan tetap bisa memilih perusahaan lawan', async ({
        page,
    }) => {
        await page.goto('/accounting/intercompany');
        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: 'Transaksi Antar Perusahaan Baru',
        });
        const pick = (label: string, value: string) =>
            selectAsyncOption(
                page,
                dialog.getByRole('combobox', { name: label, exact: true }),
                value,
            );

        await pick('Perusahaan sumber', OWN.name);
        await pick('Perusahaan target', COUNTERPARTY.name);
        await pick('Mata uang', 'IDR');
        const date = dialog.getByRole('textbox', {
            name: 'Tanggal',
            exact: true,
        });
        await date.fill('15/06/2026');
        await date.press('Tab');
        await dialog.getByLabel('Nominal', { exact: true }).fill('2500000');

        const created = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/intercompany-transactions') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expectResponseOk(await created);
        await expect(dialog).toBeHidden();

        const row = page.locator('tbody tr').first();
        await expect(row).toContainText(OWN.name);
        await expect(row).toContainText(COUNTERPARTY.name);
    });
});
