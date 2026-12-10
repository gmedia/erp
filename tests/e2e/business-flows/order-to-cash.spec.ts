import { expect, Page, test } from '@playwright/test';

import { login } from '../helpers';
import {
    accountId,
    apiGet,
    firstId,
    getFiscalYearId,
    JournalEntryRecord,
    netForAccount,
    readJournalByReference,
    readReportTotals,
    sendJson,
    toNumber,
} from './helpers';

/**
 * Order-to-cash (issue #355).
 *
 * Customer invoice -> partial receipt -> credit note -> settlement.
 * Invoice is created as draft and moved to sent (the status that posts the
 * AR journal). Receipt, credit note, and apply are API prerequisites; all
 * amounts are read back from the API and the journals are checked.
 */

const REVENUE_ACCOUNT_CODE = '41000';
const CASH_ACCOUNT_CODE = '11110';
const CASH_ACCOUNT_NAME = 'Cash in Banks';
const AR_ACCOUNT_CODE = '11200';

const INVOICE_TOTAL = 1000000;
const RECEIPT_PART = 400000;
const CREDIT_NOTE_AMOUNT = 100000;

interface InvoiceAmounts {
    grand_total: number;
    amount_received: number;
    credit_note_amount: number;
    amount_due: number;
}

interface ArRow {
    customer_invoice: { id: number; invoice_number: string };
    amounts: Record<string, string>;
}

async function readOutstanding(
    page: Page,
    invoiceId: number,
): Promise<InvoiceAmounts> {
    const body = await apiGet<{ data: ArRow[] }>(
        page,
        '/api/reports/ar-outstanding?per_page=100',
    );
    const row = body.data.find(
        (item) => item.customer_invoice.id === invoiceId,
    );
    expect(
        row,
        `invoice ${invoiceId} must appear in AR outstanding`,
    ).toBeTruthy();
    const amounts = row?.amounts ?? {};

    return {
        grand_total: toNumber(amounts.grand_total),
        amount_received: toNumber(amounts.amount_received),
        credit_note_amount: toNumber(amounts.credit_note_amount),
        amount_due: toNumber(amounts.amount_due),
    };
}

async function readInvoice(
    page: Page,
    invoiceUlid: string,
): Promise<InvoiceAmounts & { status: string; invoice_number: string }> {
    const body = await apiGet<{ data: Record<string, unknown> }>(
        page,
        `/api/customer-invoices/${invoiceUlid}`,
    );
    const record = body.data;

    return {
        status: String(record.status ?? ''),
        invoice_number: String(record.invoice_number ?? ''),
        grand_total: toNumber(record.grand_total),
        amount_received: toNumber(record.amount_received),
        credit_note_amount: toNumber(record.credit_note_amount),
        amount_due: toNumber(record.amount_due),
    };
}

interface SentInvoiceContext {
    invoiceId: number;
    invoiceUlid: string;
    customerId: number;
    branchId: number;
    fiscalYearId: number;
    cashAccountId: number;
    today: string;
}

async function createSentInvoice(page: Page): Promise<SentInvoiceContext> {
    await login(page, undefined, undefined, { requireDashboard: false });

    const fiscalYearId = await getFiscalYearId(page);
    const customerId = await firstId(page, '/api/customers?per_page=1');
    const branchId = await firstId(page, '/api/branches?per_page=1');
    const revenueAccountId = await accountId(page, REVENUE_ACCOUNT_CODE);
    const cashAccountId = await accountId(page, CASH_ACCOUNT_CODE);
    const today = new Date().toISOString().slice(0, 10);
    const due = new Date(Date.now() + 30 * 24 * 3600 * 1000)
        .toISOString()
        .slice(0, 10);
    const lineItem = {
        account_id: revenueAccountId,
        description: `E2E O2C ${Date.now()}`,
        quantity: 1,
        unit_price: INVOICE_TOTAL,
        tax_percent: 0,
    };
    const header = {
        customer_id: customerId,
        branch_id: branchId,
        fiscal_year_id: fiscalYearId,
        invoice_date: today,
        due_date: due,
        currency: 'IDR',
    };

    const created = await sendJson(page, 'POST', '/api/customer-invoices', {
        ...header,
        status: 'draft',
        items: [lineItem],
    });
    expect(created.status).toBeLessThan(400);
    const invoiceId = Number((created.json.data as { id: number }).id);
    const invoiceUlid = String((created.json.data as { ulid: string }).ulid);

    const sent = await sendJson(
        page,
        'PUT',
        `/api/customer-invoices/${invoiceUlid}`,
        { ...header, status: 'sent', items: [lineItem] },
    );
    expect(sent.status).toBeLessThan(400);

    return {
        invoiceId,
        invoiceUlid,
        customerId,
        branchId,
        fiscalYearId,
        cashAccountId,
        today,
    };
}

async function createInvoiceViaUi(
    page: Page,
    ctx: {
        customerId: number;
        branchId: number;
        fiscalYearId: number;
        accountId: number;
        description: string;
    },
): Promise<{ id: number; ulid: string }> {
    await page.goto('/customer-invoices');
    await page.getByRole('button', { name: /add/i }).first().click();

    const dialog = page.getByRole('dialog', { name: /Add Customer Invoice/i });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('combobox', { name: 'Customer' }).click();
    await page
        .getByRole('dialog')
        .last()
        .getByRole('listitem')
        .first()
        .getByRole('button')
        .click();

    await dialog.getByRole('combobox', { name: 'Branch' }).click();
    await page
        .getByRole('dialog')
        .last()
        .getByRole('listitem')
        .first()
        .getByRole('button')
        .click();

    await dialog.getByRole('button', { name: 'Add Item' }).click();
    const itemDialog = page.getByRole('dialog', { name: /Add Item/i });
    await expect(itemDialog).toBeVisible();
    await itemDialog.getByRole('combobox', { name: 'Account' }).click();
    const accountPicker = page.getByRole('dialog').last();
    await accountPicker
        .getByPlaceholder('Search...')
        .fill(REVENUE_ACCOUNT_CODE);
    await accountPicker
        .getByRole('listitem')
        .filter({ hasText: REVENUE_ACCOUNT_CODE })
        .first()
        .getByRole('button')
        .click();
    await itemDialog.getByLabel('Description').fill(ctx.description);
    await itemDialog.getByLabel(/Quantity/i).fill('1');
    await itemDialog.getByLabel(/Unit Price/i).fill(String(INVOICE_TOTAL));
    await itemDialog.getByRole('button', { name: 'Save Item' }).click();
    await expect(itemDialog).toBeHidden();

    const createResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/customer-invoices') &&
            response.request().method() === 'POST',
    );
    await dialog.getByRole('button', { name: 'Add', exact: true }).click();
    const created = await (await createResponse).json();
    await expect(dialog).toBeHidden();

    const createdData = created.data as {
        id: number;
        ulid: string;
        invoice_number: string;
    };
    const invoiceId = Number(createdData.id);
    expect(
        invoiceId,
        'invoice created via UI must return an id',
    ).toBeGreaterThan(0);
    const invoiceNumber = String(createdData.invoice_number);

    const row = page
        .getByRole('row')
        .filter({ hasText: invoiceNumber })
        .first();
    await row.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'Edit' }).click();
    const editDialog = page.getByRole('dialog', {
        name: /Edit Customer Invoice/i,
    });
    await expect(editDialog).toBeVisible();
    await editDialog.getByRole('combobox', { name: 'Status' }).click();
    await page.getByRole('option', { name: 'Sent', exact: true }).click();
    const updateResponse = page.waitForResponse(
        (response) =>
            response.url().includes(`/api/customer-invoices/${createdData.ulid}`) &&
            response.request().method() === 'PUT',
    );
    await editDialog
        .getByRole('button', { name: 'Update', exact: true })
        .click();
    await updateResponse;
    await expect(editDialog).toBeHidden();

    return { id: invoiceId, ulid: String(createdData.ulid) };
}

async function confirmRowViaUi(
    page: Page,
    listPath: string,
    recordUlid: string,
    recordNumber: string,
    editTitle: RegExp,
    apiPath: string,
): Promise<void> {
    await page.goto(listPath);
    const row = page.getByRole('row').filter({ hasText: recordNumber }).first();
    await row.getByRole('button', { name: 'Actions' }).click();
    await page.getByRole('menuitem', { name: 'Edit' }).click();
    const editDialog = page.getByRole('dialog', { name: editTitle });
    await expect(editDialog).toBeVisible();
    await editDialog.getByRole('combobox', { name: 'Status' }).click();
    await page.getByRole('option', { name: 'Confirmed', exact: true }).click();
    const updateResponse = page.waitForResponse(
        (response) =>
            response.url().includes(`${apiPath}/${recordUlid}`) &&
            response.request().method() === 'PUT',
    );
    await editDialog
        .getByRole('button', { name: 'Update', exact: true })
        .click();
    await updateResponse;
    await expect(editDialog).toBeHidden();
}

async function createReceiptViaUi(
    page: Page,
    ctx: {
        customerId: number;
        branchId: number;
        fiscalYearId: number;
        cashAccountId: number;
        invoiceId: number;
        invoiceNumber: string;
        amount: number;
    },
): Promise<{ id: number; ulid: string; receipt_number: string }> {
    await page.goto('/ar-receipts');
    await page.getByRole('button', { name: /add/i }).first().click();

    const dialog = page.getByRole('dialog', { name: /Add AR Receipt/i });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('combobox', { name: 'Customer' }).click();
    await page
        .getByRole('dialog')
        .last()
        .getByRole('listitem')
        .first()
        .getByRole('button')
        .click();
    await dialog.getByRole('combobox', { name: 'Branch' }).click();
    await page
        .getByRole('dialog')
        .last()
        .getByRole('listitem')
        .first()
        .getByRole('button')
        .click();
    await dialog.getByRole('combobox', { name: 'Fiscal Year' }).click();
    await page
        .getByRole('dialog')
        .last()
        .getByRole('listitem')
        .first()
        .getByRole('button')
        .click();
    await dialog.getByRole('combobox', { name: 'Bank Account' }).click();
    const bankPicker = page.getByRole('dialog').last();
    await bankPicker.getByPlaceholder('Search...').fill(CASH_ACCOUNT_NAME);
    await bankPicker
        .getByRole('listitem')
        .filter({ hasText: CASH_ACCOUNT_NAME })
        .first()
        .getByRole('button')
        .click();

    await dialog.getByLabel('Total Amount').fill(String(ctx.amount));

    await dialog.getByRole('button', { name: 'Add Item' }).click();
    const allocDialog = page.getByRole('dialog').last();
    await expect(allocDialog).toBeVisible();
    await allocDialog
        .getByRole('combobox', { name: 'Customer Invoice' })
        .click();
    const invoicePicker = page.getByRole('dialog').last();
    await invoicePicker.getByPlaceholder('Search...').fill(ctx.invoiceNumber);
    await invoicePicker
        .getByRole('listitem')
        .filter({ hasText: ctx.invoiceNumber })
        .first()
        .getByRole('button')
        .click();
    await allocDialog
        .getByLabel('Allocated Amount', { exact: true })
        .fill(String(ctx.amount));
    await allocDialog.getByRole('button', { name: 'Save Allocation' }).click();
    await expect(page.getByRole('dialog')).toHaveCount(1);

    const createResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/ar-receipts') &&
            response.request().method() === 'POST',
    );
    await dialog.getByRole('button', { name: 'Add', exact: true }).click();
    const created = await (await createResponse).json();
    await expect(dialog).toBeHidden();

    const receiptId = Number((created.data as { id: number }).id);
    const receiptUlid = String((created.data as { ulid: string }).ulid);
    const receiptNumber = String(
        (created.data as { receipt_number: string }).receipt_number,
    );
    await confirmRowViaUi(
        page,
        '/ar-receipts',
        receiptUlid,
        receiptNumber,
        /Edit AR Receipt/i,
        '/api/ar-receipts',
    );

    return {
        id: receiptId,
        ulid: receiptUlid,
        receipt_number: receiptNumber,
    };
}

async function createCreditNoteViaApi(
    page: Page,
    ctx: {
        customerId: number;
        branchId: number;
        fiscalYearId: number;
        invoiceId: number;
        accountId: number;
        description: string;
    },
): Promise<{ id: number; ulid: string; credit_note_number: string }> {
    const today = new Date().toISOString().slice(0, 10);
    const header = {
        customer_id: ctx.customerId,
        customer_invoice_id: ctx.invoiceId,
        branch_id: ctx.branchId,
        fiscal_year_id: ctx.fiscalYearId,
        credit_note_date: today,
        reason: 'return',
        currency: 'IDR',
    };
    const items = [
        {
            account_id: ctx.accountId,
            description: ctx.description,
            quantity: 1,
            unit_price: CREDIT_NOTE_AMOUNT,
            tax_percent: 0,
        },
    ];

    const draft = await sendJson(page, 'POST', '/api/credit-notes', {
        ...header,
        status: 'draft',
        items,
    });
    expect(draft.status).toBeLessThan(400);
    const creditNoteId = Number((draft.json.data as { id: number }).id);
    const creditNoteUlid = String((draft.json.data as { ulid: string }).ulid);
    const creditNoteNumber = String(
        (draft.json.data as { credit_note_number: string }).credit_note_number,
    );

    const confirmed = await sendJson(
        page,
        'PUT',
        `/api/credit-notes/${creditNoteUlid}`,
        { ...header, status: 'confirmed', items },
    );
    expect(confirmed.status).toBeLessThan(400);

    return {
        id: creditNoteId,
        ulid: creditNoteUlid,
        credit_note_number: creditNoteNumber,
    };
}

async function openCreditNoteInvoicePicker(
    page: Page,
    invoiceNumber: string,
): Promise<void> {
    await page.goto('/credit-notes');
    await page.getByRole('button', { name: /add/i }).first().click();
    const dialog = page.getByRole('dialog', { name: /Add Credit Note/i });
    await expect(dialog).toBeVisible();
    await dialog
        .getByRole('combobox', { name: 'Customer', exact: true })
        .click();
    await page
        .getByRole('dialog')
        .last()
        .getByRole('listitem')
        .first()
        .getByRole('button')
        .click();
    await dialog
        .getByRole('combobox', { name: 'Customer Invoice (Optional)' })
        .click();
    const invoicePicker = page.getByRole('dialog').last();
    await invoicePicker.getByPlaceholder('Search...').fill(invoiceNumber);
    await expect(
        invoicePicker
            .getByRole('listitem')
            .filter({ hasText: invoiceNumber })
            .first(),
    ).toBeVisible();
}

interface O2cRun {
    invoiceId: number;
    invoiceUlid: string;
    invoiceNumber: string;
    receiptNumber: string;
    receiptJournal: JournalEntryRecord;
    creditNoteNumber: string;
    revenueAccountId: number;
    arAccountId: number;
    cashAccountId: number;
    invoiceJournal: JournalEntryRecord;
    revenueBefore: number;
    revenueAfterInvoice: number;
    afterInvoice: InvoiceAmounts;
    afterReceipt: InvoiceAmounts;
    afterCredit: InvoiceAmounts;
    settled: InvoiceAmounts & { status: string };
}

async function runOrderToCash(page: Page): Promise<O2cRun> {
    await login(page, undefined, undefined, { requireDashboard: false });

    const fiscalYearId = await getFiscalYearId(page);
    const customerId = await firstId(page, '/api/customers?per_page=1');
    const branchId = await firstId(page, '/api/branches?per_page=1');
    const revenueAccountId = await accountId(page, REVENUE_ACCOUNT_CODE);
    const cashAccountId = await accountId(page, CASH_ACCOUNT_CODE);
    const arAccountId = await accountId(page, AR_ACCOUNT_CODE);
    const today = new Date().toISOString().slice(0, 10);
    const description = `E2E O2C ${Date.now()}`;

    const revenueBefore = (await readReportTotals(page, fiscalYearId)).revenue;

    const createdInvoice = await createInvoiceViaUi(page, {
        customerId,
        branchId,
        fiscalYearId,
        accountId: revenueAccountId,
        description,
    });

    const invoiceId = createdInvoice.id;
    const invoiceUlid = createdInvoice.ulid;

    const invoice = await readInvoice(page, invoiceUlid);
    const invoiceJournal = await readJournalByReference(
        page,
        invoice.invoice_number,
    );
    const revenueAfterInvoice = (await readReportTotals(page, fiscalYearId))
        .revenue;

    const afterInvoice = await readOutstanding(page, invoiceId);
    expect(afterInvoice.grand_total).toBeCloseTo(INVOICE_TOTAL, 2);
    expect(afterInvoice.amount_due).toBeCloseTo(INVOICE_TOTAL, 2);

    const receipt = await createReceiptViaUi(page, {
        customerId,
        branchId,
        fiscalYearId,
        cashAccountId,
        invoiceId,
        invoiceNumber: invoice.invoice_number,
        amount: RECEIPT_PART,
    });
    const receiptNumber = receipt.receipt_number;
    const receiptJournal = await readJournalByReference(page, receiptNumber);
    expect(receiptJournal.status).toBe('posted');
    expect(netForAccount(receiptJournal, cashAccountId)).toBeCloseTo(
        RECEIPT_PART,
        2,
    );
    expect(netForAccount(receiptJournal, arAccountId)).toBeCloseTo(
        -RECEIPT_PART,
        2,
    );

    const afterReceipt = await readOutstanding(page, invoiceId);
    expect(
        afterReceipt.amount_received - afterInvoice.amount_received,
    ).toBeCloseTo(RECEIPT_PART, 2);
    expect(afterReceipt.amount_due - afterInvoice.amount_due).toBeCloseTo(
        -RECEIPT_PART,
        2,
    );

    const creditNote = await createCreditNoteViaApi(page, {
        customerId,
        branchId,
        fiscalYearId,
        invoiceId,
        accountId: revenueAccountId,
        description: `CN ${description}`,
    });
    const creditNoteUlid = creditNote.ulid;
    const creditNoteNumber = creditNote.credit_note_number;

    // Apply belum punya aksi di UI (hanya route API), jadi tetap lewat API.
    const applied = await sendJson(
        page,
        'POST',
        `/api/credit-notes/${creditNoteUlid}/apply`,
        {},
    );
    expect(applied.status).toBeLessThan(400);

    const afterCredit = await readOutstanding(page, invoiceId);
    expect(
        afterCredit.credit_note_amount - afterReceipt.credit_note_amount,
    ).toBeCloseTo(CREDIT_NOTE_AMOUNT, 2);
    expect(afterCredit.amount_due - afterReceipt.amount_due).toBeCloseTo(
        -CREDIT_NOTE_AMOUNT,
        2,
    );

    const settleHeader = {
        customer_id: customerId,
        branch_id: branchId,
        fiscal_year_id: fiscalYearId,
        receipt_date: today,
        payment_method: 'bank_transfer',
        bank_account_id: cashAccountId,
        currency: 'IDR',
        total_amount: afterCredit.amount_due,
    };
    const settleAllocations = [
        {
            customer_invoice_id: invoiceId,
            allocated_amount: afterCredit.amount_due,
        },
    ];
    const settleDraft = await sendJson(page, 'POST', '/api/ar-receipts', {
        ...settleHeader,
        status: 'draft',
        allocations: settleAllocations,
    });
    expect(settleDraft.status).toBeLessThan(400);
    const settleUlid = String((settleDraft.json.data as { ulid: string }).ulid);
    let settle = await sendJson(page, 'PUT', `/api/ar-receipts/${settleUlid}`, {
        ...settleHeader,
        status: 'confirmed',
    });
    if (settle.status === 422) {
        settle = await sendJson(page, 'POST', '/api/ar-receipts', {
            ...settleHeader,
            status: 'confirmed',
            allocations: settleAllocations,
        });
    }
    expect(settle.status).toBeLessThan(400);

    const settled = await readInvoice(page, invoiceUlid);

    return {
        invoiceId,
        invoiceUlid,
        invoiceNumber: invoice.invoice_number,
        receiptNumber,
        receiptJournal,
        creditNoteNumber,
        revenueAccountId,
        arAccountId,
        cashAccountId,
        invoiceJournal,
        revenueBefore,
        revenueAfterInvoice,
        afterInvoice,
        afterReceipt,
        afterCredit,
        settled,
    };
}

test.describe('Order-to-cash: invoice sampai pelunasan', () => {
    test.setTimeout(300000);

    let sharedRun: O2cRun | undefined;

    test.beforeAll(async ({ browser }) => {
        const context = await browser.newContext();
        try {
            sharedRun = await runOrderToCash(await context.newPage());
        } finally {
            await context.close();
        }
    });

    const readSharedRun = (): O2cRun => {
        if (!sharedRun) {
            throw new Error('order-to-cash run was not prepared in beforeAll');
        }

        return sharedRun;
    };

    test('invoice -> receipt sebagian -> credit note -> pelunasan mengosongkan piutang', async () => {
        const run = readSharedRun();

        expect(run.settled.amount_received).toBeCloseTo(
            INVOICE_TOTAL - CREDIT_NOTE_AMOUNT,
            2,
        );
        expect(run.settled.credit_note_amount).toBeCloseTo(
            CREDIT_NOTE_AMOUNT,
            2,
        );
        expect(run.settled.amount_due).toBeCloseTo(0, 2);
        expect(run.settled.status).toBe('paid');
    });

    test('jurnal invoice posted: Dr AR 11200 / Cr Pendapatan 41000 sebesar total', async () => {
        const run = readSharedRun();

        expect(run.invoiceJournal.status).toBe('posted');
        expect(netForAccount(run.invoiceJournal, run.arAccountId)).toBeCloseTo(
            INVOICE_TOTAL,
            2,
        );
        expect(
            netForAccount(run.invoiceJournal, run.revenueAccountId),
        ).toBeCloseTo(-INVOICE_TOTAL, 2);
    });

    test('invoice dikirim menaikkan pendapatan 41000 sebesar total invoice', async () => {
        const run = readSharedRun();

        expect(run.revenueAfterInvoice - run.revenueBefore).toBeCloseTo(
            INVOICE_TOTAL,
            2,
        );
    });

    test('jurnal receipt posted: Dr kas / Cr AR 11200 sebesar pembayaran sebagian', async () => {
        const run = readSharedRun();

        expect(run.receiptJournal.status).toBe('posted');
        expect(
            netForAccount(run.receiptJournal, run.cashAccountId),
        ).toBeCloseTo(RECEIPT_PART, 2);
        expect(netForAccount(run.receiptJournal, run.arAccountId)).toBeCloseTo(
            -RECEIPT_PART,
            2,
        );
    });

    test('picker Customer Invoice di form credit note menampilkan nomor invoice (#373)', async ({
        page,
    }) => {
        const ctx = await createSentInvoice(page);
        const invoice = await readInvoice(page, ctx.invoiceUlid);

        await openCreditNoteInvoicePicker(page, invoice.invoice_number);
    });

    test('PUT confirmed dengan alokasi yang sama mengembalikan 200', async ({
        page,
    }) => {
        const ctx = await createSentInvoice(page);
        const header = {
            customer_id: ctx.customerId,
            branch_id: ctx.branchId,
            fiscal_year_id: ctx.fiscalYearId,
            receipt_date: ctx.today,
            payment_method: 'bank_transfer',
            bank_account_id: ctx.cashAccountId,
            currency: 'IDR',
            total_amount: RECEIPT_PART,
        };
        const allocations = [
            {
                customer_invoice_id: ctx.invoiceId,
                allocated_amount: RECEIPT_PART,
            },
        ];
        const draft = await sendJson(page, 'POST', '/api/ar-receipts', {
            ...header,
            status: 'draft',
            allocations,
        });
        expect(draft.status).toBeLessThan(400);
        const draftUlid = String((draft.json.data as { ulid: string }).ulid);

        const confirmed = await sendJson(
            page,
            'PUT',
            `/api/ar-receipts/${draftUlid}`,
            { ...header, status: 'confirmed', allocations },
        );
        expect(confirmed.status).toBe(200);
    });

    test('receipt draft tidak mengubah amount_due invoice (#369)', async ({
        page,
    }) => {
        const ctx = await createSentInvoice(page);
        const before = await readOutstanding(page, ctx.invoiceId);

        const draft = await sendJson(page, 'POST', '/api/ar-receipts', {
            customer_id: ctx.customerId,
            branch_id: ctx.branchId,
            fiscal_year_id: ctx.fiscalYearId,
            receipt_date: ctx.today,
            payment_method: 'bank_transfer',
            bank_account_id: ctx.cashAccountId,
            currency: 'IDR',
            total_amount: RECEIPT_PART,
            status: 'draft',
            allocations: [
                {
                    customer_invoice_id: ctx.invoiceId,
                    allocated_amount: RECEIPT_PART,
                },
            ],
        });
        expect(draft.status).toBeLessThan(400);

        const after = await readOutstanding(page, ctx.invoiceId);
        expect(after.amount_due).toBeCloseTo(before.amount_due, 2);
    });

    test('jurnal credit note posted: Dr pendapatan 41000 / Cr AR 11200 sebesar CN', async ({
        page,
    }) => {
        const run = readSharedRun();
        await login(page, undefined, undefined, { requireDashboard: false });
        const creditNoteJournal = await readJournalByReference(
            page,
            run.creditNoteNumber,
        );

        expect(creditNoteJournal.status).toBe('posted');
        expect(
            netForAccount(creditNoteJournal, run.revenueAccountId),
        ).toBeCloseTo(CREDIT_NOTE_AMOUNT, 2);
        expect(netForAccount(creditNoteJournal, run.arAccountId)).toBeCloseTo(
            -CREDIT_NOTE_AMOUNT,
            2,
        );
    });
});
