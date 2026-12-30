import { expect, test, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

import { createCustomerInvoice } from '../customer-invoices/helpers';
import { expectResponseOk, login, reloadAndWaitForApi } from '../helpers';
import { createPurchaseOrder } from '../purchase-orders/helpers';

const EVIDENCE_DIR =
    process.env.E2E_EVIDENCE_DIR ?? 'e2e/e2e-full/mobile-transaction-dialogs';

test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

async function gotoList(
    page: Page,
    path: string,
    apiPath: string,
): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            response.url().includes(apiPath) &&
            response.request().method() === 'GET',
    );
    await page.goto(path);
    await expectResponseOk(await listResponse);
}

async function openViewDialog(
    page: Page,
    identifier: string,
): Promise<Locator> {
    const row = page
        .locator('tbody tr')
        .filter({ hasText: identifier })
        .first();
    const card = page
        .getByTestId('mobile-card')
        .filter({ hasText: identifier })
        .first();

    if (await row.count()) {
        await expect(row).toBeVisible();
        await row.getByRole('button').last().click();
    } else {
        await expect(card).toBeVisible();
        await card
            .getByTestId('mobile-card-actions')
            .locator('button')
            .first()
            .click();
    }

    await page.getByRole('menuitem', { name: 'View' }).click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

function setPurchaseOrderStatus(poNumber: string, status: string): void {
    const php =
        `\\App\\Models\\PurchaseOrder::where('po_number', '${poNumber}')` +
        `->update(['status' => '${status}']);`;
    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

async function expectNoHorizontalScroll(locator: Locator): Promise<void> {
    const overflow = await locator.evaluate(
        (element) => element.scrollWidth - element.clientWidth,
    );
    expect(overflow).toBeLessThanOrEqual(1);
}

async function getFirstAsyncOption(
    page: Page,
    url: string,
): Promise<{ id: string; name: string }> {
    return page.evaluate(async (endpoint) => {
        const apiToken = localStorage.getItem('api_token') || '';
        const separator = endpoint.includes('?') ? '&' : '?';
        const response = await fetch(`${endpoint}${separator}per_page=1`, {
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${apiToken}`,
            },
        });
        const payload = await response.json();
        const rows = payload.data || payload;
        const [firstRow] = rows;

        return {
            id: String(firstRow.id),
            name: String(firstRow.name),
        };
    }, url);
}

async function selectAsyncOption(
    page: Page,
    container: Page | Locator,
    label: string,
    optionName: string,
): Promise<void> {
    await container.getByRole('combobox', { name: label }).click();
    const escapedOptionName = optionName.replaceAll(
        /[.*+?^${}()|[\]\\]/g,
        String.raw`\$&`,
    );
    const optionPattern = new RegExp(escapedOptionName, 'i');

    // The list only holds the 50 newest rows, so a seeded option must be searched for.
    const picker = page.getByRole('dialog').last();
    await picker.getByPlaceholder('Search...').fill(optionName);
    const option = picker
        .locator('ul[aria-busy] button')
        .filter({ hasText: optionPattern })
        .first();

    await expect(option).toBeVisible();
    await option.click();
}

async function addPurchaseOrderItem(
    page: Page,
    dialog: Locator,
    productName: string,
    unitName: string,
    quantity: string,
    unitPrice: string,
): Promise<void> {
    await dialog.getByRole('button', { name: /Tambah Item|Add Item/i }).click();
    const itemDialog = page.getByRole('dialog', {
        name: /Tambah Item|Add Item/i,
    });

    await selectAsyncOption(page, itemDialog, 'Product', productName);
    await selectAsyncOption(page, itemDialog, 'Unit', unitName);
    await itemDialog.getByLabel('Quantity').fill(quantity);
    await itemDialog.getByLabel('Unit Price').fill(unitPrice);
    await itemDialog
        .getByRole('button', { name: /Simpan Item|Save Item/i })
        .click();
    await expect(itemDialog).toBeHidden();
}

async function expectFooterBelowContent(dialog: Locator): Promise<void> {
    await waitForStableBox(dialog);

    const layout = await dialog.evaluate((dialogElement) => {
        const scrollElement = dialogElement.querySelector(
            '[data-slot="view-modal-scroll"]',
        );
        const footerElement = dialogElement.querySelector(
            '[data-slot="dialog-footer"]',
        );

        if (!scrollElement || !footerElement) {
            return null;
        }

        const scrollRect = scrollElement.getBoundingClientRect();
        const footerRect = footerElement.getBoundingClientRect();

        return {
            scrollBottom: scrollRect.bottom,
            footerTop: footerRect.top,
            footerBottom: footerRect.bottom,
            footerHeight: footerRect.height,
            viewportHeight: window.innerHeight,
        };
    });

    expect(layout).not.toBeNull();
    if (!layout) {
        return;
    }

    expect(layout.footerTop).toBeGreaterThanOrEqual(layout.scrollBottom - 1);
    expect(layout.footerHeight).toBeGreaterThan(0);
    expect(layout.footerTop).toBeGreaterThanOrEqual(0);
    expect(layout.footerBottom).toBeLessThanOrEqual(layout.viewportHeight + 1);
}

interface Box {
    x: number;
    y: number;
    width: number;
    height: number;
}

/**
 * Dialog content animates with `zoom-in-95`; measuring during that animation
 * yields sub-pixel heights (e.g. 43.43 px for a 44 px button). Poll until the
 * box stops changing so assertions read the settled layout.
 */
async function waitForStableBox(locator: Locator): Promise<Box> {
    let previous: Box | null = null;

    for (let attempt = 0; attempt < 40; attempt += 1) {
        const current = await locator.boundingBox();

        if (
            current &&
            previous &&
            Math.abs(current.height - previous.height) < 0.01 &&
            Math.abs(current.width - previous.width) < 0.01
        ) {
            return current;
        }

        previous = current;
        await locator.page().waitForTimeout(50);
    }

    throw new Error('Element bounding box did not stabilise');
}

function expectBoxesNotIntersect(first: Box, second: Box): void {
    const overlapWidth =
        Math.min(first.x + first.width, second.x + second.width) -
        Math.max(first.x, second.x);
    const overlapHeight =
        Math.min(first.y + first.height, second.y + second.height) -
        Math.max(first.y, second.y);

    expect(Math.max(0, overlapWidth) * Math.max(0, overlapHeight)).toBe(0);
}

test.describe('Dialog Lihat transaksi di ponsel (#688)', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('dialog Lihat pesanan pembelian: item ditumpuk, satu Tutup, status berlabel', async ({
        page,
    }) => {
        await gotoList(page, '/purchase-orders', '/api/purchase-orders');
        const poNumber = await createPurchaseOrder(page);
        setPurchaseOrderStatus(poNumber, 'fully_received');
        await reloadAndWaitForApi(page, '/api/purchase-orders');

        const dialog = await openViewDialog(page, poNumber);
        const stacked = dialog.locator(
            '[data-slot="view-modal-items-stacked"]',
        );

        await expect(stacked).toBeVisible();
        await expect(
            stacked.getByText('Jumlah', { exact: true }),
        ).toBeVisible();
        await expect(
            stacked.getByText('Harga Satuan', { exact: true }),
        ).toBeVisible();
        await expect(
            stacked.getByText('Total Baris', { exact: true }),
        ).toBeVisible();

        await expectNoHorizontalScroll(stacked);
        await expectNoHorizontalScroll(dialog);

        await expect(dialog.getByRole('button', { name: 'Tutup' })).toHaveCount(
            1,
        );
        await expect(dialog.getByText('Diterima Penuh').first()).toBeVisible();
        await expect(dialog.getByText('fully_received')).toHaveCount(0);

        await expectFooterBelowContent(dialog);

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({ path: `${EVIDENCE_DIR}/po-view-top.png` });

        const scrollArea = dialog.locator('[data-slot="view-modal-scroll"]');
        const grandTotal = scrollArea
            .locator('[data-slot="view-field"]')
            .filter({ hasText: 'Total Akhir' });
        await grandTotal.scrollIntoViewIfNeeded();
        await expect(grandTotal).toBeVisible();
        await page.screenshot({ path: `${EVIDENCE_DIR}/po-view-total.png` });

        await stacked.scrollIntoViewIfNeeded();
        await expect(stacked).toBeInViewport();
        await expect(
            stacked.getByText('Total Baris', { exact: true }),
        ).toBeInViewport();
        await page.screenshot({ path: `${EVIDENCE_DIR}/po-view-bottom.png` });
    });

    test('dialog Lihat PO draft: satu footer, aksi pipeline dan Tutup tidak bertumpuk, teks id', async ({
        page,
    }) => {
        await gotoList(page, '/purchase-orders', '/api/purchase-orders');
        const poNumber = await createPurchaseOrder(page);

        const dialog = await openViewDialog(page, poNumber);
        const footer = dialog.locator('[data-slot="dialog-footer"]');

        await waitForStableBox(dialog);

        await expect(footer).toHaveCount(1);
        await expect(footer).toBeVisible();
        await expect(footer.getByText('Draf', { exact: true })).toBeVisible();
        await expect(footer.getByText('Draft', { exact: true })).toHaveCount(0);

        const submitButton = footer.getByRole('button', {
            name: 'Kirim',
            exact: true,
        });
        const confirmButton = footer.getByRole('button', {
            name: 'Konfirmasi',
            exact: true,
        });
        const closeButton = footer.getByRole('button', {
            name: 'Tutup',
            exact: true,
        });

        await expect(submitButton).toBeVisible();
        await expect(confirmButton).toBeVisible();
        await expect(closeButton).toHaveCount(1);
        await expect(footer.getByText('Submit', { exact: true })).toHaveCount(
            0,
        );
        await expect(footer.getByText('Confirm', { exact: true })).toHaveCount(
            0,
        );

        const closeBox = await waitForStableBox(closeButton);
        expect(closeBox.height).toBeGreaterThanOrEqual(44);

        for (const actionButton of [submitButton, confirmButton]) {
            const actionBox = await waitForStableBox(actionButton);
            expect(actionBox.height).toBeGreaterThanOrEqual(44);
            expectBoxesNotIntersect(closeBox, actionBox);
        }

        await expectFooterBelowContent(dialog);

        await dialog
            .locator('[data-slot="view-modal-scroll"]')
            .evaluate((element) => {
                element.scrollTop = element.scrollHeight;
            });
        await expect(footer).toBeInViewport();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/po-view-bottom-draft.png`,
        });
    });

    test('dialog Lihat faktur pelanggan: item ditumpuk dan satu Tutup', async ({
        page,
    }) => {
        await gotoList(page, '/customer-invoices', '/api/customer-invoices');
        const invoiceNumber = await createCustomerInvoice(page);

        const dialog = await openViewDialog(page, invoiceNumber);
        const stacked = dialog.locator(
            '[data-slot="view-modal-items-stacked"]',
        );

        await expect(stacked).toBeVisible();
        await expect(
            stacked.getByText('Jumlah', { exact: true }),
        ).toBeVisible();
        await expect(
            stacked.getByText('Total Baris', { exact: true }),
        ).toBeVisible();

        await expectNoHorizontalScroll(stacked);
        await expect(dialog.getByRole('button', { name: 'Tutup' })).toHaveCount(
            1,
        );
        await expect(dialog.getByText('Draf').first()).toBeVisible();
        await expectFooterBelowContent(dialog);

        await stacked.scrollIntoViewIfNeeded();
        await expect(stacked).toBeInViewport();
        await expect(
            stacked.getByText('Total Baris', { exact: true }),
        ).toBeInViewport();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({ path: `${EVIDENCE_DIR}/invoice-view.png` });
    });

    test('form Tambah pesanan pembelian: baris item bertumpuk dan tombol submit terlihat', async ({
        page,
    }) => {
        const [product, unit] = await Promise.all([
            getFirstAsyncOption(
                page,
                '/api/products?search=Meja%20Kerja%20Eksekutif',
            ),
            getFirstAsyncOption(page, '/api/units?search=Buah'),
        ]);

        await gotoList(page, '/purchase-orders', '/api/purchase-orders');
        await page
            .getByRole('button', { name: /^(Tambah|Add)$/ })
            .first()
            .click();

        const dialog = page.getByRole('dialog', {
            name: /Tambah Pesanan Pembelian Baru|Add New Purchase Order/i,
        });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByPlaceholder('Pilih tanggal').first(),
        ).toBeVisible();

        await addPurchaseOrderItem(
            page,
            dialog,
            product.name,
            unit.name,
            '2',
            '1000',
        );
        await addPurchaseOrderItem(
            page,
            dialog,
            product.name,
            unit.name,
            '1',
            '500',
        );

        const cards = dialog.locator('[data-slot="purchase-order-item-card"]');
        await expect(cards).toHaveCount(2);

        const firstCard = cards.first();
        for (const label of [
            'Produk',
            'Satuan',
            'Jumlah',
            'Harga Satuan',
            'Diskon %',
            'Pajak %',
            'Catatan',
        ]) {
            await expect(
                firstCard.getByText(label, { exact: true }),
            ).toBeVisible();
        }

        await expectNoHorizontalScroll(firstCard);
        await expectNoHorizontalScroll(dialog);

        const total = dialog.locator(
            '[data-slot="purchase-order-items-total"]',
        );
        await expect(total).toBeVisible();
        await expect(total.getByText('Subtotal')).toBeVisible();
        await expect(total.getByText('Total Akhir')).toBeVisible();

        const footer = dialog.locator('[data-slot="entity-form-footer"]');
        await expect(footer).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: /^(Tambah|Simpan)$/ }),
        ).toBeVisible();
        await expect(
            dialog.getByRole('button', { name: 'Batal' }),
        ).toBeVisible();

        await total.scrollIntoViewIfNeeded();
        await expect(cards.nth(0)).toBeInViewport();
        await expect(cards.nth(1)).toBeInViewport();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/po-form-2-items.png`,
        });
    });
});

test.describe('Desktop transaksi tetap memakai tabel (#688)', () => {
    test.use({ viewport: { width: 1440, height: 900 }, hasTouch: false });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'en');
        });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('dialog Lihat PO memakai tabel di desktop', async ({ page }) => {
        await gotoList(page, '/purchase-orders', '/api/purchase-orders');
        const poNumber = await createPurchaseOrder(page);

        const dialog = await openViewDialog(page, poNumber);
        await expect(
            dialog.locator('[data-slot="view-modal-items-table"]'),
        ).toBeVisible();
        await expect(
            dialog.locator('[data-slot="view-modal-items-stacked"]'),
        ).toBeHidden();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({ path: `${EVIDENCE_DIR}/desktop-po-view.png` });
    });

    test('form Tambah PO memakai tabel di desktop', async ({ page }) => {
        const [product, unit] = await Promise.all([
            getFirstAsyncOption(
                page,
                '/api/products?search=Meja%20Kerja%20Eksekutif',
            ),
            getFirstAsyncOption(page, '/api/units?search=Buah'),
        ]);

        await gotoList(page, '/purchase-orders', '/api/purchase-orders');
        await page
            .getByRole('button', { name: /^(Add|Tambah)$/ })
            .first()
            .click();

        const dialog = page.getByRole('dialog', {
            name: /Add New Purchase Order|Tambah Pesanan Pembelian Baru/i,
        });
        await addPurchaseOrderItem(
            page,
            dialog,
            product.name,
            unit.name,
            '2',
            '1000',
        );

        await expect(
            dialog.locator('[data-slot="purchase-order-items-stacked"]'),
        ).toBeHidden();
        await expect(dialog.locator('tbody')).toBeVisible();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({ path: `${EVIDENCE_DIR}/desktop-po-form.png` });
    });
});
