import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    DEFAULT_E2E_PASSWORD,
    expectResponseOk,
    login,
    openModule,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';
import {
    applyDownPaymentViaApi,
    confirmDownPaymentViaApi,
    createContext,
    createDownPaymentViaApi,
    DOWN_PAYMENT_API,
    preparePage,
    readDownPayment,
    readInvoice,
    uniqueSuffix,
} from './data';
import {
    applyDownPaymentViaUi,
    confirmDownPaymentViaUi,
    createDownPaymentViaUi,
    downPaymentRow,
    openDownPaymentsPage,
    reverseAllocationViaUi,
    searchDownPayments,
    voidDownPaymentViaUi,
} from './helpers';

/**
 * E2E uang muka pelanggan (#2098).
 *
 * Setiap test membuat cabang, kategori, pelanggan, dan faktur sendiri lewat API
 * dengan nama unik; tidak bergantung pada data demo atau urutan spec.
 */

const VIEWER_EMAIL = 'customer-down-payment-viewer@example.com';

function runTinker(php: string): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { stdio: 'inherit' },
    );
}

function ensureViewerFixture(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make(${JSON.stringify(DEFAULT_E2E_PASSWORD)});`,
        `$user = \\App\\Models\\User::updateOrCreate(['email' => '${VIEWER_EMAIL}'], [`,
        `    'name' => 'Customer Down Payment Viewer', 'password' => $hash, 'email_verified_at' => now(),`,
        `]);`,
        `$employee = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `    'employee_id' => 'EMP-CDP-VIEWER', 'name' => 'Customer Down Payment Viewer', 'email' => '${VIEWER_EMAIL}',`,
        `]);`,
        `$permission = \\App\\Models\\Permission::where('name', 'customer_down_payment')->firstOrFail();`,
        `$employee->permissions()->sync([$permission->id]);`,
    ].join('\n');

    runTinker(php);
}

function removeViewerFixture(): void {
    const php = [
        `$user = \\App\\Models\\User::where('email', '${VIEWER_EMAIL}')->first();`,
        `if ($user) {`,
        `    $employee = \\App\\Models\\Employee::where('user_id', $user->id)->first();`,
        `    if ($employee) {`,
        `        \\Illuminate\\Support\\Facades\\DB::table('employee_permission')->where('employee_id', $employee->id)->delete();`,
        `        $employee->delete();`,
        `    }`,
        `    $user->tokens()->delete();`,
        `    $user->delete();`,
        `}`,
    ].join('\n');

    runTinker(php);
}

test.describe('Customer down payments', () => {
    test.beforeAll(() => {
        ensureViewerFixture();
    });

    test.afterAll(() => {
        removeViewerFixture();
    });

    test('creates, confirms, applies, reverses, and voids a down payment', async ({
        page,
    }) => {
        await preparePage(page);
        const context = await createContext(page, { invoiceAmount: 5000000 });
        await openModule(page, '/customer-down-payments', DOWN_PAYMENT_API);

        const reference = `TRF-${uniqueSuffix()}`;
        const created = await createDownPaymentViaUi(page, context, {
            amount: 2000000,
            reference,
            notes: 'Uang muka pengiriman barang',
        });

        expect(created.ulid).toMatch(/^[0-9A-HJKMNP-TV-Z]{26}$/i);
        expect(created.status).toBe('draft');
        expect(created.dp_number).toMatch(/^DP-\d{4}-\d{6}$/);

        await searchDownPayments(page, created.dp_number);
        const row = downPaymentRow(page, created.dp_number);
        await expect(row).toBeVisible();
        await expect(row.getByText('Draft', { exact: true })).toBeVisible();

        const confirmed = await confirmDownPaymentViaUi(page, created);
        expect(confirmed.status).toBe('confirmed');
        await expect(
            downPaymentRow(page, created.dp_number).getByText('Confirmed', {
                exact: true,
            }),
        ).toBeVisible();

        const applied = await applyDownPaymentViaUi(
            page,
            created,
            context.invoice.number,
            '2000000.00',
        );
        expect(applied.status).toBe('fully_applied');
        await expect(
            downPaymentRow(page, created.dp_number).getByText('Fully Applied', {
                exact: true,
            }),
        ).toBeVisible();

        const invoiceAfterApply = await readInvoice(page, context.invoice.ulid);
        expect(invoiceAfterApply.status).toBe('partially_paid');
        expect(invoiceAfterApply.amountDue).toBe(3000000);
        expect(invoiceAfterApply.downPaymentApplied).toBe(2000000);
        expect(invoiceAfterApply.amountReceived).toBe(0);

        const appliedDetail = await readDownPayment(page, created.ulid);
        const activeAllocation = appliedDetail.allocations?.find(
            (allocation) => allocation.status === 'active',
        );
        expect(activeAllocation).toBeTruthy();
        expect(activeAllocation?.customer_invoice?.invoice_number).toBe(
            context.invoice.number,
        );
        expect(activeAllocation?.journal_entry?.entry_number).toBeTruthy();

        const reversed = await reverseAllocationViaUi(
            page,
            created,
            activeAllocation?.ulid ?? '',
            'Salah memilih faktur tujuan',
        );
        expect(reversed.status).toBe('confirmed');
        await expect(
            downPaymentRow(page, created.dp_number).getByText('Confirmed', {
                exact: true,
            }),
        ).toBeVisible();

        const invoiceAfterReverse = await readInvoice(
            page,
            context.invoice.ulid,
        );
        expect(invoiceAfterReverse.status).toBe('sent');
        expect(invoiceAfterReverse.amountDue).toBe(5000000);
        expect(invoiceAfterReverse.downPaymentApplied).toBe(0);

        const reversedDetail = await readDownPayment(page, created.ulid);
        expect(reversedDetail.allocations?.[0]?.status).toBe('reversed');
        expect(
            reversedDetail.allocations?.[0]?.reversal_journal_entry
                ?.entry_number,
        ).toBeTruthy();

        const voided = await voidDownPaymentViaUi(
            page,
            created,
            'Pesanan dibatalkan pelanggan',
        );
        expect(voided.status).toBe('void');
        expect(voided.void_reason).toBe('Pesanan dibatalkan pelanggan');
        await expect(
            downPaymentRow(page, created.dp_number).getByText('Void', {
                exact: true,
            }),
        ).toBeVisible();

        const invoiceAfterVoid = await readInvoice(page, context.invoice.ulid);
        expect(invoiceAfterVoid.status).toBe('sent');
        expect(invoiceAfterVoid.amountDue).toBe(5000000);
        expect(invoiceAfterVoid.downPaymentApplied).toBe(0);
    });

    test('a user without edit permission sees no write actions', async ({
        page,
    }) => {
        await preparePage(page);
        const context = await createContext(page, { invoiceAmount: 1000000 });
        const created = await createDownPaymentViaApi(page, context, {
            amount: '1000000.00',
            reference: `TRF-${uniqueSuffix()}`,
        });
        const confirmed = await confirmDownPaymentViaApi(page, created);
        expect(confirmed.status).toBe('confirmed');
        const applied = await applyDownPaymentViaApi(
            page,
            created,
            context.invoice.id,
            '400000.00',
        );
        expect(applied.status).toBe('partially_applied');

        await login(page, VIEWER_EMAIL, DEFAULT_E2E_PASSWORD, {
            requireDashboard: false,
        });
        await openDownPaymentsPage(page);
        await searchDownPayments(page, created.dp_number);

        const row = downPaymentRow(page, created.dp_number);
        await expect(row).toBeVisible();
        await expect(
            row.getByText('Partially Applied', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByTestId('customer-down-payments-create'),
        ).toHaveCount(0);

        await row.getByRole('button', { name: 'Actions' }).click();
        await expect(
            page.getByRole('menuitem', { name: 'View', exact: true }),
        ).toBeVisible();

        for (const action of [
            'Edit',
            'Confirm',
            'Delete',
            'Apply to Invoice',
            'Void',
        ]) {
            await expect(
                page.getByRole('menuitem', { name: action, exact: true }),
            ).toHaveCount(0);
        }

        const detailPromise = page.waitForResponse((response) => {
            const url = new URL(response.url());

            return (
                response.request().method() === 'GET' &&
                url.pathname === `${DOWN_PAYMENT_API}/${created.ulid}`
            );
        });
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        await expectResponseOk(await detailPromise);

        const detailDialog = page.getByRole('dialog', {
            name: created.dp_number,
        });
        await expect(detailDialog).toBeVisible();

        for (const action of [
            'Edit',
            'Confirm',
            'Delete',
            'Apply to Invoice',
            'Void',
            'Reverse',
        ]) {
            await expect(
                detailDialog.getByRole('button', {
                    name: action,
                    exact: true,
                }),
            ).toHaveCount(0);
        }

        await expect(
            detailDialog
                .locator('[data-slot="dialog-footer"]')
                .getByRole('button', { name: 'Close', exact: true }),
        ).toBeVisible();
    });
});
