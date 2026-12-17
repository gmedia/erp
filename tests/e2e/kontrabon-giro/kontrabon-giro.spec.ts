import { expect, test } from '@playwright/test';
import { openModule } from '../helpers';
import {
    BANK_ACCOUNT_CODE,
    CHECK_API,
    createCheckViaApi,
    createKontrabonViaApi,
    createOpenInvoice,
    isoDate,
    KONTRABON_API,
    loadContext,
    preparePage,
    readCheck,
    readInvoice,
    readKontrabon,
    regionalDate,
    uniqueSuffix,
} from './data';
import {
    acknowledgeKontrabonViaUi,
    bounceCheckViaUi,
    CHECK_LIST,
    clearCheckViaUi,
    createKontrabonViaUi,
    depositCheckViaUi,
    expectNoHorizontalOverflow,
    KONTRABON_LIST,
    listRow,
    openRowAction,
    receiveCheckViaUi,
    searchList,
} from './helpers';

/**
 * E2E Kontrabon & Giro Mundur (T7B1-PR6, #1604).
 *
 * Setiap test MANDIRI: pelanggan dan faktur dibuat lewat API dengan data unik
 * per test (`data.ts`), sedangkan aksi utama dijalankan lewat UI (`helpers.ts`).
 */

const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };

test.describe('Kontrabon & Giro Mundur — desktop', () => {
    test.use({ viewport: DESKTOP });

    test.beforeEach(async ({ page }) => {
        await preparePage(page);
    });

    test('Kontrabon AR: buat draf lalu akui menggeser jatuh tempo ke tanggal kesepakatan', async ({
        page,
    }) => {
        const context = await loadContext(page);
        const invoice = await createOpenInvoice(page, context, {
            amount: 2500000,
            dueInDays: 14,
        });
        const draftAgreedDate = isoDate(30);
        const acknowledgedDueDate = isoDate(45);

        await openModule(page, '/finance/kontrabon', KONTRABON_API);

        const draft = await createKontrabonViaUi(
            page,
            invoice,
            draftAgreedDate,
        );
        expect(draft.status).toBe('draft');
        expect(draft.agreed_due_date).toBe(draftAgreedDate);

        await searchList(page, KONTRABON_LIST, draft.kontrabon_number);
        const row = listRow(page, draft.kontrabon_number);
        await expect(row.getByText('Draf', { exact: true })).toBeVisible();
        await expect(
            row.getByText(regionalDate(draftAgreedDate)),
        ).toBeVisible();
        expect((await readInvoice(page, invoice)).dueDate).toBe(
            invoice.dueDate,
        );

        await acknowledgeKontrabonViaUi(page, draft, acknowledgedDueDate);

        await expect(row.getByText('Diakui', { exact: true })).toBeVisible();
        await expect(
            row.getByText(regionalDate(acknowledgedDueDate)),
        ).toBeVisible();
        await expect(row.getByText(regionalDate(draftAgreedDate))).toHaveCount(
            0,
        );

        const acknowledged = await readKontrabon(page, draft.ulid);
        expect(acknowledged.status).toBe('acknowledged');
        expect(acknowledged.agreed_due_date).toBe(acknowledgedDueDate);
        expect(acknowledged.items).toHaveLength(1);
        expect(acknowledged.items[0]?.due_date).toBe(acknowledgedDueDate);
        expect(acknowledged.items[0]?.original_due_date).toBe(invoice.dueDate);

        const shifted = await readInvoice(page, invoice);
        expect(shifted.dueDate).toBe(acknowledgedDueDate);
        expect(shifted.status).toBe('sent');

        await openRowAction(page, draft.kontrabon_number, 'Lihat Detail');
        const detail = page.getByRole('dialog', {
            name: draft.kontrabon_number,
        });
        await expect(detail).toBeVisible();
        await expect(
            detail
                .locator('[data-slot="badge"]')
                .filter({ hasText: /^Diakui$/ }),
        ).toBeVisible();
        await expect(
            detail
                .locator('[data-slot="view-field"]')
                .filter({ hasText: 'Jatuh Tempo Kesepakatan' }),
        ).toContainText(regionalDate(acknowledgedDueDate));
        await expect(
            detail.getByText(
                `Jatuh Tempo Awal: ${regionalDate(invoice.dueDate)}`,
            ),
        ).toBeVisible();
    });

    test('Giro Mundur AR: terima, setor, lalu cairkan', async ({ page }) => {
        const context = await loadContext(page);
        const invoice = await createOpenInvoice(page, context, {
            amount: 3000000,
            dueInDays: 14,
        });
        const checkNumber = `BG-${uniqueSuffix()}`;

        await openModule(page, '/finance/post-dated-checks', CHECK_API);

        const received = await receiveCheckViaUi(page, invoice, checkNumber);
        expect(received.status).toBe('received');

        await searchList(page, CHECK_LIST, received.document_number);
        const row = listRow(page, received.document_number);
        await expect(row.getByText('Diterima', { exact: true })).toBeVisible();
        await expect(row.getByText(checkNumber)).toBeVisible();

        const reclassified = await readInvoice(page, invoice);
        expect(reclassified.status).toBe('paid');
        expect(reclassified.amountDue).toBe(0);

        await depositCheckViaUi(page, received);
        await expect(row.getByText('Disetor', { exact: true })).toBeVisible();

        await clearCheckViaUi(page, received);
        await expect(row.getByText('Cair', { exact: true })).toBeVisible();

        const cleared = await readCheck(page, received.ulid);
        expect(cleared.status).toBe('cleared');
        expect(cleared.cleared_date).toBe(isoDate(0));
        expect(cleared.bank_account?.code).toBe(BANK_ACCOUNT_CODE);
        expect(cleared.journals.map((journal) => journal.stage).sort()).toEqual(
            ['cleared', 'received'],
        );
        expect(
            cleared.journals.every(
                (journal) => journal.entry_status === 'posted',
            ),
        ).toBe(true);

        const settled = await readInvoice(page, invoice);
        expect(settled.status).toBe('paid');
        expect(settled.amountDue).toBe(0);
    });

    test('Giro Mundur AR: terima lalu tolak memulihkan sisa tagihan faktur', async ({
        page,
    }) => {
        const context = await loadContext(page);
        const invoice = await createOpenInvoice(page, context, {
            amount: 1800000,
            dueInDays: 14,
        });

        await openModule(page, '/finance/post-dated-checks', CHECK_API);

        const received = await receiveCheckViaUi(
            page,
            invoice,
            `BG-${uniqueSuffix()}`,
        );
        expect((await readInvoice(page, invoice)).amountDue).toBe(0);

        await searchList(page, CHECK_LIST, received.document_number);
        const row = listRow(page, received.document_number);
        await expect(row.getByText('Diterima', { exact: true })).toBeVisible();

        await bounceCheckViaUi(page, received, 'Dana tidak cukup');
        await expect(row.getByText('Ditolak', { exact: true })).toBeVisible();

        const bounced = await readCheck(page, received.ulid);
        expect(bounced.status).toBe('bounced');
        expect(bounced.bounce_reason).toBe('Dana tidak cukup');

        const restored = await readInvoice(page, invoice);
        expect(restored.status).toBe('sent');
        expect(restored.amountDue).toBe(invoice.amount);
    });
});

test.describe('Kontrabon & Giro Mundur — mobile 390x844', () => {
    test.use({ viewport: MOBILE });

    test.beforeEach(async ({ page }) => {
        await preparePage(page);
    });

    test('Kontrabon: kartu tampil tanpa overflow horizontal', async ({
        page,
    }) => {
        const context = await loadContext(page);
        const invoice = await createOpenInvoice(page, context, {
            amount: 2200000,
            dueInDays: 14,
        });
        const kontrabon = await createKontrabonViaApi(page, invoice);

        await openModule(page, '/finance/kontrabon', KONTRABON_API);

        await expect(
            page
                .getByTestId('mobile-card')
                .filter({ hasText: kontrabon.kontrabon_number }),
        ).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('Giro Mundur: kartu tampil tanpa overflow horizontal', async ({
        page,
    }) => {
        const context = await loadContext(page);
        const invoice = await createOpenInvoice(page, context, {
            amount: 2700000,
            dueInDays: 14,
        });
        const check = await createCheckViaApi(page, invoice);

        await openModule(page, '/finance/post-dated-checks', CHECK_API);

        await expect(
            page
                .getByTestId('mobile-card')
                .filter({ hasText: check.document_number }),
        ).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });
});
