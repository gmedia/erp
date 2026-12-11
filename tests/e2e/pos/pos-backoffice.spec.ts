import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';

import {
    expectResponseOk,
    login,
    searchAndWaitForApi,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

type BackofficeFixture = {
    suffix: string;
    branchName: string;
    warehouseName: string;
    accountLabel: string;
    shiftNumber: string;
    expectedCash: string;
    variance: string;
};

const FIXTURE_PREFIX = 'E2E-POS';

/**
 * Menyiapkan terminal dan shift `closing_review` milik perusahaan/cabang admin.
 * Spec ini mandiri: tidak bergantung pada urutan seed demo maupun data statis,
 * dan memakai suffix unik agar aman dijalankan berulang.
 */
function seedBackofficeFixtures(): BackofficeFixture {
    const php = [
        `$suffix = strtoupper(substr((string) str()->ulid(), -8));`,
        `$admin = \\App\\Models\\User::query()->where('email', config('app.admin'))->firstOrFail();`,
        `$employee = \\App\\Models\\Employee::query()->where('user_id', $admin->id)->first();`,
        `$employment = $employee?->currentEmployment;`,
        `$companyId = (int) ($employment?->company_id ?? \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id'));`,
        `$branch = \\App\\Models\\Branch::query()`,
        `    ->where('company_id', $companyId)`,
        `    ->when($employment?->branch_id !== null, fn ($query) => $query->whereKey((int) $employment->branch_id))`,
        `    ->whereIn('id', \\App\\Models\\Warehouse::query()->select('branch_id'))`,
        `    ->orderBy('id')`,
        `    ->first()`,
        `    ?? \\App\\Models\\Branch::query()`,
        `        ->where('company_id', $companyId)`,
        `        ->whereIn('id', \\App\\Models\\Warehouse::query()->select('branch_id'))`,
        `        ->orderBy('id')`,
        `        ->firstOrFail();`,
        `$warehouse = \\App\\Models\\Warehouse::query()->where('branch_id', $branch->id)->orderBy('id')->firstOrFail();`,
        `$supervisor = \\App\\Models\\User::query()->where('email', 'rina.kartika@example.com')->first();`,
        `$supervisorEmployee = $supervisor?->employee;`,
        `if ($supervisorEmployee !== null) {`,
        `    $supervisorEmployee->permissions()->syncWithoutDetaching(`,
        `        \\App\\Models\\Permission::query()`,
        `            ->whereIn('name', ['pos.operate', 'pos.shift.view', 'pos.shift.approve_variance', 'view_all_branches'])`,
        `            ->pluck('id')`,
        `            ->all(),`,
        `    );`,
        `}`,
        `$coa = \\App\\Models\\CoaVersion::query()->where('status', 'active')->orderByDesc('id')->firstOrFail();`,
        `$drawer = \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('code', '11140')->first()`,
        `    ?? \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('type', 'asset')->whereDoesntHave('children')->firstOrFail();`,
        `$overage = \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('code', '41850')->first();`,
        `$shortage = \\App\\Models\\Account::query()->where('coa_version_id', $coa->id)->where('code', '52220')->first();`,
        `if ($overage !== null) {`,
        `    \\App\\Models\\Setting::query()->updateOrCreate(['key' => 'pos_cash_overage_account_id'], ['group' => 'accounting', 'value' => (string) $overage->id, 'type' => 'string']);`,
        `}`,
        `if ($shortage !== null) {`,
        `    \\App\\Models\\Setting::query()->updateOrCreate(['key' => 'pos_cash_shortage_account_id'], ['group' => 'accounting', 'value' => (string) $shortage->id, 'type' => 'string']);`,
        `}`,
        `\\App\\Models\\Setting::query()->updateOrCreate(['key' => 'pos_shift_variance_approval_threshold'], ['group' => 'accounting', 'value' => '50000.00', 'type' => 'string']);`,
        `$terminal = \\App\\Models\\PosTerminal::query()->create([`,
        `    'company_id' => $companyId,`,
        `    'branch_id' => $branch->id,`,
        `    'warehouse_id' => $warehouse->id,`,
        `    'code' => '${FIXTURE_PREFIX}-SHF-' . $suffix,`,
        `    'name' => 'Kasir ${FIXTURE_PREFIX} ' . $suffix,`,
        `    'cash_drawer_account_id' => $drawer->id,`,
        `    'require_payment_proof' => false,`,
        `    'rounding_step' => 0,`,
        `    'is_active' => true,`,
        `]);`,
        `$shift = \\App\\Models\\PosShift::query()->create([`,
        `    'company_id' => $companyId,`,
        `    'branch_id' => $branch->id,`,
        `    'warehouse_id' => $warehouse->id,`,
        `    'pos_terminal_id' => $terminal->id,`,
        `    'shift_number' => 'SFT-${FIXTURE_PREFIX}-' . $suffix,`,
        `    'cashier_user_id' => $admin->id,`,
        `    'closed_by_user_id' => $admin->id,`,
        `    'opened_at' => now()->subDay(),`,
        `    'opening_cash_amount' => '500000.00',`,
        `    'expected_cash_amount' => '500000.00',`,
        `    'counted_cash_amount' => '425000.00',`,
        `    'cash_variance_amount' => '-75000.00',`,
        `    'status' => \\App\\Models\\PosShift::STATUS_CLOSING_REVIEW,`,
        `    'client_idempotency_key' => 'shift-${FIXTURE_PREFIX}-' . $suffix,`,
        `]);`,
        `echo json_encode([`,
        `    'suffix' => $suffix,`,
        `    'branchName' => $branch->name,`,
        `    'warehouseName' => $warehouse->name,`,
        `    'accountLabel' => $drawer->code,`,
        `    'shiftNumber' => $shift->shift_number,`,
        `    'expectedCash' => (string) $shift->expected_cash_amount,`,
        `    'variance' => (string) $shift->cash_variance_amount,`,
        `]);`,
    ].join('\n');

    const runner = resolveArtisanRunner();

    const output = execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', '--no-interaction', `--execute=${php}`],
        { encoding: 'utf8' },
    );
    const line = output
        .split('\n')
        .map((entry) => entry.trim())
        .filter((entry) => entry.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error(`Could not create POS back-office fixtures: ${output}`);
    }

    return JSON.parse(line) as BackofficeFixture;
}

async function openRowActions(page: Page, rowText: string) {
    const row = page.getByRole('row').filter({ hasText: rowText });
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Actions' }).click();

    return row;
}

test.describe.serial('POS Back-Office', () => {
    let fixtures!: BackofficeFixture;

    test.beforeAll(() => {
        fixtures = seedBackofficeFixtures();
    });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('creates and updates a cashier terminal from the back-office dialog', async ({
        page,
    }) => {
        const code = `${FIXTURE_PREFIX}-TRM-${fixtures.suffix}`;
        const initialName = `Kasir Gerai ${fixtures.suffix}`;
        const updatedName = `Kasir Gerai ${fixtures.suffix} Renovasi`;

        await page.goto('/pos/terminals');
        await expect(page).toHaveTitle(/POS Terminals/);

        await page.getByTestId('add-button').click();

        const createDialog = page.getByRole('dialog', {
            name: 'Add POS Terminal',
        });
        await expect(createDialog).toBeVisible();

        await createDialog.getByLabel('Code').fill(code);
        await createDialog.getByLabel('Name').fill(initialName);

        const comboboxes = createDialog.getByRole('combobox');
        await selectAsyncOption(page, comboboxes.nth(0), fixtures.branchName);
        await selectAsyncOption(
            page,
            comboboxes.nth(1),
            fixtures.warehouseName,
        );
        await selectAsyncOption(page, comboboxes.nth(2), fixtures.accountLabel);

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/pos/terminals') &&
                response.request().method() === 'POST',
        );
        await createDialog
            .getByRole('button', { name: 'Save Terminal' })
            .click();
        await expectResponseOk(await createResponse);
        await expect(createDialog).toBeHidden();

        // Pagination (per_page=15) can hide the freshly created terminal; search
        // for its unique code and wait for the filtered GET before locating the row.
        await searchAndWaitForApi(
            page,
            page.getByPlaceholder('Search terminal code or name...'),
            code,
            (url) =>
                url.includes('/api/pos/terminals') &&
                new URL(url).searchParams.get('search') === code,
        );

        const row = page.getByRole('row').filter({ hasText: code });
        await expect(row).toBeVisible();
        await expect(row).toContainText(initialName);

        await openRowActions(page, code);
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const editDialog = page.getByRole('dialog', {
            name: 'Edit POS Terminal',
        });
        await expect(editDialog).toBeVisible();
        await editDialog.getByLabel('Name').fill(updatedName);

        const updateResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/pos/terminals/') &&
                response.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Update Terminal' })
            .click();
        await expectResponseOk(await updateResponse);
        await expect(editDialog).toBeHidden();

        await expect(row).toContainText(updatedName);
    });

    test('shows the Z-Report and lets a different supervisor approve a cash variance', async ({
        page,
    }) => {
        await login(page, 'rina.kartika@example.com', 'password', {
            requireDashboard: false,
        });

        await page.goto('/pos/shifts');
        await expect(page).toHaveTitle(/POS Shifts/);

        const search = page.getByPlaceholder('Search shift number...');
        await searchAndWaitForApi(
            page,
            search,
            fixtures.shiftNumber,
            (url) =>
                url.includes('/api/pos/shifts') &&
                new URL(url).searchParams.get('search') === fixtures.shiftNumber,
        );

        const row = page
            .getByRole('row')
            .filter({ hasText: fixtures.shiftNumber });
        await expect(row).toBeVisible();
        await expect(row).toContainText('Closing Review');

        await openRowActions(page, fixtures.shiftNumber);
        await page.getByRole('menuitem', { name: 'View' }).click();

        const dialog = page.getByRole('dialog', {
            name: `Z-Report ${fixtures.shiftNumber}`,
        });
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('X-Report (in progress)');
        await expect(dialog).toContainText('Expected cash');
        await expect(dialog).toContainText('Counted cash');
        await expect(dialog).toContainText('Variance');

        await dialog
            .getByRole('button', { name: 'Approve Variance & Close Shift' })
            .click();

        const confirm = page.getByRole('alertdialog', {
            name: 'Approve cash variance?',
        });
        await expect(confirm).toBeVisible();

        const [approveResponse] = await Promise.all([
            page.waitForResponse(
                (response) =>
                    response.url().includes('/api/pos/shifts/') &&
                    response.url().includes('/approve-variance') &&
                    response.request().method() === 'POST',
            ),
            confirm.getByRole('button', { name: 'Approve & Close' }).click(),
        ]);
        expect(approveResponse.ok()).toBe(true);

        await expect(confirm).toBeHidden();

        // Clicking AlertDialogAction inside a sibling portal can dismiss the parent Dialog via onPointerDownOutside.
        if (await dialog.isVisible()) {
            await page.keyboard.press('Escape');
        }
        await expect(dialog).toBeHidden();
        await expect(row).toContainText('Closed');

        await openRowActions(page, fixtures.shiftNumber);
        await page.getByRole('menuitem', { name: 'View' }).click();
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText('Z-Report (closed)');
        await expect(
            dialog.getByRole('button', {
                name: 'Approve Variance & Close Shift',
            }),
        ).toBeHidden();

        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
    });
});
