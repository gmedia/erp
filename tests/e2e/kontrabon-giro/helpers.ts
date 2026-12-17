import { expect, type Locator, type Page } from '@playwright/test';
import { expectResponseOk, selectAsyncOption } from '../helpers';
import {
    BANK_ACCOUNT_CODE,
    CHECK_API,
    KONTRABON_API,
    regionalDate,
    uniqueSuffix,
    type CheckRecord,
    type KontrabonRecord,
    type OpenInvoice,
} from './data';

/**
 * Alur UI E2E Kontrabon & Giro Mundur (T7B1-PR6, #1604).
 *
 * Setiap aksi utama (buat, akui, terima, setor, cairkan, tolak) dijalankan lewat
 * dialog UI, menunggu respons API-nya, lalu memastikan dialog tertutup.
 */

export interface ListTarget {
    apiPath: string;
    searchTestId: string;
}

export const KONTRABON_LIST: ListTarget = {
    apiPath: KONTRABON_API,
    searchTestId: 'kontrabon-search',
};

export const CHECK_LIST: ListTarget = {
    apiPath: CHECK_API,
    searchTestId: 'post-dated-checks-search',
};

async function clickAndAwaitPost<T>(
    page: Page,
    button: Locator,
    expected: { path: string; status?: number },
): Promise<T> {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'POST' &&
            new URL(response.url()).pathname === expected.path,
    );
    await button.click();
    const response = await responsePromise;
    expect(response.status(), await response.text()).toBe(
        expected.status ?? 200,
    );

    return (await response.json()) as T;
}

export async function searchList(
    page: Page,
    list: ListTarget,
    term: string,
): Promise<void> {
    const loaded = page.waitForResponse((response) => {
        const url = new URL(response.url());

        return (
            response.request().method() === 'GET' &&
            url.pathname === list.apiPath &&
            url.searchParams.get('search') === term
        );
    });
    await page.getByTestId(list.searchTestId).fill(term);
    await expectResponseOk(await loaded);
}

export function listRow(page: Page, text: string): Locator {
    return page.getByRole('row').filter({ hasText: text });
}

// AsyncSelect pada form Giro tidak memiliki aria-label, sehingga combobox-nya
// tidak punya nama aksesibel dan hanya bisa dicari lewat teks placeholder/nilai.
function comboboxByText(scope: Locator, text: string): Locator {
    return scope.getByRole('combobox').filter({ hasText: text });
}

export async function openRowAction(
    page: Page,
    rowText: string,
    action: string,
): Promise<void> {
    await listRow(page, rowText).getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: action, exact: true }).click();
}

export async function createKontrabonViaUi(
    page: Page,
    invoice: OpenInvoice,
    agreedDueDate: string,
): Promise<KontrabonRecord> {
    await page.getByTestId('kontrabon-create').click();
    const dialog = page.getByRole('dialog', { name: 'Buat Kontrabon' });
    await expect(dialog).toBeVisible();

    await selectAsyncOption(
        page,
        dialog.getByRole('combobox', { name: 'Pelanggan' }),
        invoice.customer.name,
    );

    const eligibleInvoice = dialog
        .locator('label')
        .filter({ hasText: invoice.number });
    await expect(eligibleInvoice).toBeVisible();
    await eligibleInvoice.getByRole('checkbox').click();
    await expect(eligibleInvoice.getByRole('checkbox')).toBeChecked();

    await dialog
        .locator('#kontrabon-agreed-due-date')
        .fill(regionalDate(agreedDueDate));
    await dialog
        .locator('#kontrabon-notes')
        .fill('Tukar faktur pengiriman distribusi Q4 Jabodetabek');

    const created = await clickAndAwaitPost<{ data: KontrabonRecord }>(
        page,
        dialog.getByRole('button', { name: 'Simpan Draf' }),
        { path: KONTRABON_API, status: 201 },
    );
    await expect(dialog).toBeHidden();

    return created.data;
}

export async function acknowledgeKontrabonViaUi(
    page: Page,
    kontrabon: KontrabonRecord,
    agreedDueDate: string,
): Promise<void> {
    await openRowAction(page, kontrabon.kontrabon_number, 'Akui');
    const dialog = page.getByRole('dialog', { name: 'Akui Kontrabon' });
    await expect(dialog).toBeVisible();

    await dialog.locator('#kontrabon-ack-recipient').fill('Budi Santoso');
    await dialog
        .locator('#kontrabon-ack-reference')
        .fill(`BAST-${uniqueSuffix()}`);
    await dialog
        .locator('#kontrabon-ack-agreed-date')
        .fill(regionalDate(agreedDueDate));

    await clickAndAwaitPost(
        page,
        dialog.getByRole('button', { name: 'Akui', exact: true }),
        { path: `${KONTRABON_API}/${kontrabon.ulid}/acknowledge` },
    );
    await expect(dialog).toBeHidden();
}

export async function receiveCheckViaUi(
    page: Page,
    invoice: OpenInvoice,
    checkNumber: string,
): Promise<CheckRecord> {
    await page.getByTestId('post-dated-checks-create').click();
    const dialog = page.getByRole('dialog', {
        name: 'Terima / Terbitkan Giro',
    });
    await expect(dialog).toBeVisible();

    await selectAsyncOption(
        page,
        comboboxByText(dialog, 'Pilih pelanggan'),
        invoice.customer.name,
    );
    await dialog.locator('#pdc-check-number').fill(checkNumber);
    await dialog.locator('#pdc-issuer-bank').fill('Bank Mandiri');
    await dialog.locator('#pdc-amount').fill(String(invoice.amount));

    await expect(dialog.getByText(invoice.number)).toBeVisible();
    await dialog.getByRole('checkbox').click();
    await expect(dialog.getByRole('checkbox')).toBeChecked();

    const created = await clickAndAwaitPost<{ data: CheckRecord }>(
        page,
        dialog.getByRole('button', { name: 'Simpan Giro' }),
        { path: CHECK_API, status: 201 },
    );
    await expect(dialog).toBeHidden();

    return created.data;
}

export async function depositCheckViaUi(
    page: Page,
    check: CheckRecord,
): Promise<void> {
    await openRowAction(page, check.document_number, 'Setor ke Bank');
    const dialog = page.getByRole('dialog', { name: 'Setor Giro ke Bank' });
    await expect(dialog).toBeVisible();

    await selectAsyncOption(
        page,
        comboboxByText(dialog, 'Pilih akun bank'),
        BANK_ACCOUNT_CODE,
    );
    await clickAndAwaitPost(
        page,
        dialog.getByRole('button', { name: 'Setor', exact: true }),
        { path: `${CHECK_API}/${check.ulid}/deposit` },
    );
    await expect(dialog).toBeHidden();
}

/** Akun bank hasil setor harus terisi otomatis pada dialog cairkan. */
export async function clearCheckViaUi(
    page: Page,
    check: CheckRecord,
): Promise<void> {
    await openRowAction(page, check.document_number, 'Cairkan Giro');
    const dialog = page.getByRole('dialog', { name: 'Cairkan Giro' });
    await expect(dialog).toBeVisible();
    await expect(comboboxByText(dialog, BANK_ACCOUNT_CODE)).toBeVisible();

    await clickAndAwaitPost(
        page,
        dialog.getByRole('button', { name: 'Cairkan Giro', exact: true }),
        { path: `${CHECK_API}/${check.ulid}/clear` },
    );
    await expect(dialog).toBeHidden();
}

export async function bounceCheckViaUi(
    page: Page,
    check: CheckRecord,
    reason: string,
): Promise<void> {
    await openRowAction(page, check.document_number, 'Tolak (Bounce)');
    const dialog = page.getByRole('dialog', { name: 'Tolak Giro (Bounce)' });
    await expect(dialog).toBeVisible();

    await dialog.locator('#pdc-bounce-reason').fill(reason);
    await clickAndAwaitPost(
        page,
        dialog.getByRole('button', { name: 'Tolak Giro', exact: true }),
        { path: `${CHECK_API}/${check.ulid}/bounce` },
    );
    await expect(dialog).toBeHidden();
}

export async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );

    expect(
        overflow,
        'halaman tidak boleh bergeser horizontal pada 390x844',
    ).toBeLessThanOrEqual(1);

    // Layout aplikasi memakai overflow-x: clip, sehingga isi kartu yang
    // melebar tidak menambah scrollWidth dokumen dan harus diukur langsung.
    const listOverflow = await page
        .getByTestId('mobile-card-list')
        .evaluate((element) => element.scrollWidth - element.clientWidth);

    expect(
        listOverflow,
        'daftar kartu tidak boleh lebih lebar dari layar pada 390x844',
    ).toBeLessThanOrEqual(1);
}
