import {
    expect,
    type Locator,
    type Page,
    type Response as PlaywrightResponse,
} from '@playwright/test';
import { expectResponseOk, selectAsyncOption } from '../helpers';
import {
    BANK_ACCOUNT_CODE,
    DOWN_PAYMENT_API,
    type CustomerDownPaymentContext,
    type DownPaymentRecord,
} from './data';

/**
 * Langkah UI E2E uang muka pelanggan (#2098): buat, konfirmasi, pakai ke faktur,
 * buka detail, balik pemakaian, dan void. Setiap aksi menunggu respons API-nya.
 */

async function expectJsonResponse<T>(
    response: PlaywrightResponse,
    expectedStatus: number,
): Promise<T> {
    const text = await response.text();
    expect(response.status(), text).toBe(expectedStatus);

    return JSON.parse(text) as T;
}

export function downPaymentRow(page: Page, text: string): Locator {
    return page.getByRole('row').filter({ hasText: text });
}

export async function openRowAction(
    page: Page,
    rowText: string,
    action: string,
): Promise<void> {
    await downPaymentRow(page, rowText)
        .getByRole('button', { name: 'Actions' })
        .click();
    await page.getByRole('menuitem', { name: action, exact: true }).click();
}

export async function searchDownPayments(
    page: Page,
    term: string,
): Promise<void> {
    const loaded = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'GET' &&
            url.pathname === DOWN_PAYMENT_API &&
            url.searchParams.get('search') === term
        );
    });

    await page.getByTestId('search-input').fill(term);
    await page.getByTestId('search-input').press('Enter');
    await expectResponseOk(await loaded);
}

export async function openDownPaymentsPage(page: Page): Promise<void> {
    const loaded = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'GET' &&
            url.pathname === DOWN_PAYMENT_API
        );
    });

    await page.goto('/customer-down-payments');
    await expectResponseOk(await loaded);
}

export async function createDownPaymentViaUi(
    page: Page,
    context: CustomerDownPaymentContext,
    options: { amount: number; reference?: string; notes?: string },
): Promise<DownPaymentRecord> {
    await page.getByTestId('add-button').click();
    const dialog = page.getByRole('dialog', {
        name: 'Create Customer Down Payment',
    });
    await expect(dialog).toBeVisible();

    await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'Customer' }),
        context.customerName,
    );
    await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'Branch' }),
        context.branchName,
    );
    await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'Bank Account' }),
        BANK_ACCOUNT_CODE,
    );

    await dialog.locator('#cdp-amount').fill(String(options.amount));

    if (options.reference) {
        await dialog.locator('#cdp-reference').fill(options.reference);
    }

    if (options.notes) {
        await dialog.locator('#cdp-notes').fill(options.notes);
    }

    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'POST' &&
            url.pathname === DOWN_PAYMENT_API
        );
    });
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    const body = await expectJsonResponse<{ data: DownPaymentRecord }>(
        await responsePromise,
        201,
    );
    await expect(dialog).toBeHidden();

    return body.data;
}

export async function confirmDownPaymentViaUi(
    page: Page,
    downPayment: DownPaymentRecord,
): Promise<DownPaymentRecord> {
    await openRowAction(page, downPayment.dp_number, 'Confirm');
    const dialog = page.getByRole('alertdialog', {
        name: 'Confirm this down payment?',
    });
    await expect(dialog).toBeVisible();

    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'POST' &&
            url.pathname === `${DOWN_PAYMENT_API}/${downPayment.ulid}/confirm`
        );
    });
    await dialog
        .getByRole('button', { name: 'Yes, confirm', exact: true })
        .click();
    const body = await expectJsonResponse<{ data: DownPaymentRecord }>(
        await responsePromise,
        200,
    );
    await expect(dialog).toBeHidden();

    return body.data;
}

export async function applyDownPaymentViaUi(
    page: Page,
    downPayment: DownPaymentRecord,
    invoiceNumber: string,
    expectedProposedAmount?: string,
): Promise<DownPaymentRecord> {
    const eligiblePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'GET' &&
            url.pathname ===
                `${DOWN_PAYMENT_API}/${downPayment.ulid}/eligible-invoices`
        );
    });

    await openRowAction(page, downPayment.dp_number, 'Apply to Invoice');
    const dialog = page.getByRole('dialog', {
        name: 'Apply Down Payment to Invoice',
    });
    await expect(dialog).toBeVisible();
    await expectResponseOk(await eligiblePromise);

    await expect(
        dialog.getByText(invoiceNumber, { exact: true }),
    ).toBeVisible();
    await expect(
        dialog.getByText('Remaining Down Payment', { exact: true }),
    ).toBeVisible();
    await expect(
        dialog.getByText('Invoice Balance', { exact: true }),
    ).toBeVisible();

    if (expectedProposedAmount !== undefined) {
        await expect(dialog.locator('#cdp-apply-amount')).toHaveValue(
            expectedProposedAmount,
        );
    }

    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'POST' &&
            url.pathname ===
                `${DOWN_PAYMENT_API}/${downPayment.ulid}/allocations`
        );
    });
    await dialog.getByRole('button', { name: 'Apply', exact: true }).click();
    const body = await expectJsonResponse<{ data: DownPaymentRecord }>(
        await responsePromise,
        201,
    );
    await expect(dialog).toBeHidden();

    return body.data;
}

export async function openDetailViaUi(
    page: Page,
    downPayment: DownPaymentRecord,
): Promise<Locator> {
    const detailPromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'GET' &&
            url.pathname === `${DOWN_PAYMENT_API}/${downPayment.ulid}`
        );
    });

    await openRowAction(page, downPayment.dp_number, 'View');
    await expectResponseOk(await detailPromise);
    const dialog = page.getByRole('dialog', {
        name: downPayment.dp_number,
    });
    await expect(dialog).toBeVisible();

    return dialog;
}

export async function reverseAllocationViaUi(
    page: Page,
    downPayment: DownPaymentRecord,
    allocationUlid: string,
    reason: string,
): Promise<DownPaymentRecord> {
    const detailDialog = await openDetailViaUi(page, downPayment);
    const reverseButton = detailDialog.getByRole('button', {
        name: 'Reverse',
        exact: true,
    });
    await expect(reverseButton).toBeVisible();
    await reverseButton.click();
    await expect(detailDialog).toBeHidden();

    const dialog = page.getByRole('dialog', {
        name: 'Reverse application',
    });
    await expect(dialog).toBeVisible();
    await dialog.locator('#cdp-reverse-reason').fill(reason);

    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'POST' &&
            url.pathname ===
                `${DOWN_PAYMENT_API}/${downPayment.ulid}/allocations/${allocationUlid}/reverse`
        );
    });
    await dialog
        .getByRole('button', { name: 'Reverse application', exact: true })
        .click();
    const body = await expectJsonResponse<{ data: DownPaymentRecord }>(
        await responsePromise,
        200,
    );
    await expect(dialog).toBeHidden();

    return body.data;
}

export async function voidDownPaymentViaUi(
    page: Page,
    downPayment: DownPaymentRecord,
    reason: string,
): Promise<DownPaymentRecord> {
    await openRowAction(page, downPayment.dp_number, 'Void');
    const dialog = page.getByRole('dialog', { name: 'Void down payment' });
    await expect(dialog).toBeVisible();
    await dialog.locator('#cdp-void-reason').fill(reason);

    const responsePromise = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'POST' &&
            url.pathname === `${DOWN_PAYMENT_API}/${downPayment.ulid}/void`
        );
    });
    await dialog
        .getByRole('button', { name: 'Void down payment', exact: true })
        .click();
    const body = await expectJsonResponse<{ data: DownPaymentRecord }>(
        await responsePromise,
        200,
    );
    await expect(dialog).toBeHidden();

    return body.data;
}
