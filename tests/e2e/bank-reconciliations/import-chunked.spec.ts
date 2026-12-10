import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    apiGet,
    getFiscalYearId,
    sendJson,
    toNumber,
} from '../business-flows/helpers';
import { expectResponseOk, login } from '../helpers';
import { searchBankReconciliation } from './helpers';

// Akun default tidak punya bank_reconciliation.create, jadi tombol Add tidak tampil.
const IMPORT_EMAIL = 'bank-rec-import-chunked@example.com';
const IMPORT_PASSWORD = 'password';
const IMPORT_PERMS = [
    'bank_reconciliation',
    'bank_reconciliation.create',
    'bank_reconciliation.edit',
    'bank_reconciliation.delete',
    'coa_version',
    'account',
    'account.create',
    'fiscal_year',
];

const IMPORT_FIXTURE_PHP = [
    `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${IMPORT_PASSWORD}');`,
    `$perms = \\App\\Models\\Permission::whereIn('name', ${JSON.stringify(IMPORT_PERMS)})`,
    `    ->get()->keyBy('name');`,
    `$user = \\App\\Models\\User::updateOrCreate(['email' => '${IMPORT_EMAIL}'], [`,
    `    'name' => 'Bank Rec Import Chunked', 'password' => $hash, 'email_verified_at' => now(),`,
    `]);`,
    `$code = 'EMP-' . strtoupper(substr(md5('${IMPORT_EMAIL}'), 0, 8));`,
    `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
    `    'employee_id' => $code, 'name' => 'Bank Rec Import Chunked', 'email' => '${IMPORT_EMAIL}',`,
    `]);`,
    `$emp->permissions()->sync(collect(${JSON.stringify(IMPORT_PERMS)})->map(fn ($n) => $perms[$n]->id)->all());`,
].join('\n');

async function createOwnReconciliation(
    page: Page,
): Promise<{ identifier: string; ulid: string }> {
    const suffix = `${Date.now()}${Math.floor(Math.random() * 1000)}`.slice(
        -10,
    );
    const code = `EBANK-${suffix}`;
    const coaVersions = await apiGet<{
        data?: { id: number; is_active?: boolean }[];
    }>(page, '/api/coa-versions?per_page=50');
    const coaVersion =
        (coaVersions.data ?? []).find((row) => row.is_active !== false) ??
        coaVersions.data?.[0];
    expect(coaVersion, 'minimal satu COA version harus ada').toBeDefined();

    const account = await sendJson(page, 'POST', '/api/accounts', {
        coa_version_id: coaVersion?.id,
        code,
        name: `Bank E2E ${suffix}`,
        type: 'asset',
        normal_balance: 'debit',
        level: 1,
        is_active: true,
        is_cash_flow: false,
    });
    expect(account.status, 'buat akun bank e2e').toBe(201);
    const accountId = toNumber(
        (account.json.data as { id?: unknown } | undefined)?.id,
    );

    const fiscalYearId = await getFiscalYearId(page);

    const created = await sendJson(page, 'POST', '/api/bank-reconciliations', {
        account_id: accountId,
        fiscal_year_id: fiscalYearId,
        reconciliation_date: '2026-01-31',
        period_start: '2026-01-01',
        period_end: '2026-01-31',
        statement_balance: 0,
        book_balance: 0,
        reconciled_balance: 0,
        difference: 0,
        status: 'in_progress',
        notes: `E2E-IMPOR-${suffix}`,
        items: [],
    });
    expect(created.status, 'buat rekonsiliasi').toBe(201);

    const data = created.json.data as { ulid?: unknown } | undefined;

    expect(typeof data?.ulid, 'ulid rekonsiliasi').toBe('string');

    return { identifier: `E2E-IMPOR-${suffix}`, ulid: String(data?.ulid) };
}

function buildStatementCsv(reference: string): string {
    return `date,description,amount,reference\n2026-01-15,Setoran ${reference},5000000,${reference}\n`;
}

async function openImportDialog(page: Page, identifier: string) {
    await page.goto('/bank-reconciliations');
    await searchBankReconciliation(page, identifier);

    const row = page.locator('tbody tr').first();
    await expect(row).toBeVisible({ timeout: 15000 });
    await row.getByRole('button').last().click();
    await page.getByRole('menuitem', { name: /View/i }).click();

    const viewDialog = page.getByRole('dialog').first();
    await expect(viewDialog).toBeVisible({ timeout: 10000 });
    await viewDialog.getByRole('button', { name: /Import Statement/i }).click();

    const dialog = page.getByRole('dialog').last();
    await expect(dialog).toBeVisible();

    return dialog;
}

test.describe('Impor mutasi bank dengan chunk upload (#847)', () => {
    test.beforeAll(() => {
        execFileSync(
            './vendor/bin/sail',
            ['artisan', 'tinker', `--execute=${IMPORT_FIXTURE_PHP}`],
            {
                stdio: 'inherit',
            },
        );
    });

    test.beforeEach(async ({ page }) => {
        await login(page, IMPORT_EMAIL, IMPORT_PASSWORD, {
            requireDashboard: false,
        });
    });

    test('unggah chunk, pratinjau, lalu impor memakai upload_id dan mapping', async ({
        page,
    }) => {
        test.setTimeout(120000);

        const listed = page.waitForResponse(
            (r) =>
                r.url().includes('/api/bank-reconciliations') &&
                r.request().method() === 'GET',
            { timeout: 15000 },
        );
        await page.goto('/bank-reconciliations');
        await expectResponseOk(await listed);
        await expect(page.getByRole('button', { name: /Add/i })).toBeVisible({
            timeout: 15000,
        });
        const { identifier, ulid: reconciliationUlid } =
            await createOwnReconciliation(page);
        const reference = `REF-${Date.now()}`.slice(0, 20);
        const dialog = await openImportDialog(page, identifier);

        const uploaded = page.waitForResponse(
            (response) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
                response.request().method() === 'POST',
        );
        await dialog.locator('input[type="file"]').setInputFiles({
            name: `mutasi-${reference}.csv`,
            mimeType: 'text/csv',
            buffer: Buffer.from(buildStatementCsv(reference)),
        });
        expect((await uploaded).status()).toBe(200);

        const previewed = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes('/api/bank-reconciliations/import-preview') &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: /Next/i }).click();
        expect((await previewed).status()).toBe(200);

        await dialog.getByRole('combobox', { name: /Date Column/i }).click();
        await page.getByRole('option', { name: 'date', exact: true }).click();
        await dialog
            .getByRole('combobox', { name: /Description Column/i })
            .click();
        await page
            .getByRole('option', { name: 'description', exact: true })
            .click();
        await dialog.getByRole('combobox', { name: /Amount Column/i }).click();
        await page.getByRole('option', { name: 'amount', exact: true }).click();

        const imported = page.waitForResponse(
            (response) =>
                response.url().includes('/import-statement') &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: /^Import$/i }).click();
        const importResponse = await imported;
        expect(importResponse.status()).toBe(200);

        const summary = (await importResponse.json()) as { imported: number };
        expect(summary.imported).toBeGreaterThanOrEqual(1);

        const detail = await apiGet<{
            data?: { items?: { description?: string }[] };
        }>(page, `/api/bank-reconciliations/${reconciliationUlid}`);
        const descriptions = (detail.data?.items ?? []).map(
            (item) => item.description,
        );
        expect(descriptions).toContain(`Setoran ${reference}`);
    });
});
