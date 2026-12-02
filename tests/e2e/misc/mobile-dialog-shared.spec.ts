import { expect, test, type Locator, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';

import { expectResponseOk, login } from '../helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/mobile-dialog-shared';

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

async function openFirstViewDialog(page: Page): Promise<Locator> {
    const card = page.getByTestId('mobile-card').first();
    if (await card.count()) {
        await expect(card).toBeVisible();
        await card
            .getByTestId('mobile-card-actions')
            .locator('button')
            .first()
            .click();
    } else {
        const row = page.locator('tbody tr').first();
        await expect(row).toBeVisible();
        await row.getByRole('button').last().click();
    }

    await page
        .getByRole('menuitem', { name: /View|Lihat/i })
        .first()
        .click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    return dialog;
}

async function expectMinTouchHeight(locator: Locator, label: string) {
    const box = await locator.boundingBox();
    expect(box, `${label} harus punya kotak`).not.toBeNull();
    expect(box!.height, `${label} minimal 44px`).toBeGreaterThanOrEqual(44);
}

async function waitForDialogSettled(dialog: Locator): Promise<void> {
    await dialog.evaluate(async (element) => {
        await Promise.all(
            element.getAnimations().map((animation) => animation.finished),
        );
    });
}

async function expectNoTruncation(locator: Locator, label: string) {
    const overflow = await locator.evaluate(
        (element) => element.scrollWidth - element.clientWidth,
    );
    expect(overflow, `${label} tidak boleh terpotong`).toBeLessThanOrEqual(1);
}

interface ItemTablePage {
    path: string;
    api: string;
    name: string;
    stackedOnMobile: boolean;
    stackedQtyLabel?: string;
}

const ITEM_TABLE_PAGES: ItemTablePage[] = [
    {
        path: '/goods-receipts',
        api: '/api/goods-receipts',
        name: 'GR',
        stackedOnMobile: true,
    },
    {
        path: '/journal-entries',
        api: '/api/journal-entries',
        name: 'jurnal',
        stackedOnMobile: false,
    },
    {
        path: '/stock-transfers',
        api: '/api/stock-transfers',
        name: 'transfer',
        stackedOnMobile: true,
        stackedQtyLabel: 'Jumlah Diterima',
    },
    {
        path: '/stock-adjustments',
        api: '/api/stock-adjustments',
        name: 'penyesuaian',
        stackedOnMobile: true,
        stackedQtyLabel: 'Qty Setelah',
    },
];

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
]) {
    test.describe(`Dialog bersama ponsel #777 ${viewport.width}px`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        test('tabel item dialog memberi isyarat geser horizontal', async ({
            page,
        }) => {
            for (const itemPage of ITEM_TABLE_PAGES) {
                await gotoList(page, itemPage.path, itemPage.api);
                const dialog = await openFirstViewDialog(page);

                if (itemPage.stackedOnMobile) {
                    // Goods Receipt dan dialog Persediaan memakai
                    // ViewModalItemsTable: di ponsel tabel diganti kartu
                    // bertumpuk, jadi tidak ada tabel melebar yang perlu
                    // diisyaratkan geser.
                    const stacked = dialog.locator(
                        '[data-slot="view-modal-items-stacked"]',
                    );
                    await expect(
                        stacked,
                        `${itemPage.name} tampil sebagai kartu bertumpuk`,
                    ).toBeVisible();
                    await expect(
                        stacked.locator('li').first(),
                        `${itemPage.name} punya baris item bertumpuk`,
                    ).toBeVisible();
                    await expect(
                        dialog.locator('[data-slot="view-modal-items-table"]'),
                        `${itemPage.name} tidak memakai tabel melebar di ponsel`,
                    ).toBeHidden();
                    if (itemPage.stackedQtyLabel) {
                        await expect(
                            stacked
                                .getByText(itemPage.stackedQtyLabel, {
                                    exact: true,
                                })
                                .first(),
                            `${itemPage.name} menampilkan label qty ${itemPage.stackedQtyLabel}`,
                        ).toBeVisible();
                    }
                } else {
                    const container = dialog
                        .locator('[data-slot="table-container"]')
                        .first();
                    await expect(
                        container,
                        `${itemPage.name} harus memakai pembungkus tabel bersama`,
                    ).toBeVisible();
                    await expect(
                        container,
                        `${itemPage.name} harus menandai overflow kanan`,
                    ).toHaveAttribute('data-overflow-right', 'true');

                    const cue = await container.evaluate((element) => {
                        const scroller = element.querySelector('div');
                        const after = getComputedStyle(element, '::after');
                        return {
                            afterWidth: Number.parseFloat(after.width),
                            afterImage: after.backgroundImage,
                            afterShadow: after.boxShadow,
                            overflow:
                                (scroller?.scrollWidth ?? 0) -
                                (scroller?.clientWidth ?? 0),
                        };
                    });

                    expect(
                        cue.afterWidth,
                        `${itemPage.name} bayangan tepi minimal 16px`,
                    ).toBeGreaterThanOrEqual(16);
                    expect(
                        cue.afterImage,
                        `${itemPage.name} gradien tepi`,
                    ).not.toBe('none');
                    expect(
                        cue.afterShadow,
                        `${itemPage.name} bayangan tepi harus terlihat`,
                    ).not.toBe('none');
                    expect(
                        cue.overflow,
                        `${itemPage.name} tabel harus lebih lebar dari dialog`,
                    ).toBeGreaterThan(1);
                }

                const scroll = dialog.locator(
                    '[data-slot="view-modal-scroll"]',
                );
                await scroll.evaluate((element) => {
                    element.scrollTop = element.scrollHeight;
                });

                if (itemPage.stackedOnMobile && itemPage.stackedQtyLabel) {
                    await expect(
                        dialog
                            .locator('[data-slot="view-modal-items-stacked"]')
                            .getByText(itemPage.stackedQtyLabel, {
                                exact: true,
                            })
                            .first(),
                        `${itemPage.name} qty ${itemPage.stackedQtyLabel} dapat dijangkau`,
                    ).toBeInViewport();
                }

                mkdirSync(EVIDENCE_DIR, { recursive: true });
                await page.screenshot({
                    path: `${EVIDENCE_DIR}/${itemPage.name}-${viewport.width}.png`,
                });

                await page.keyboard.press('Escape');
                await expect(dialog).toBeHidden();
            }
        });

        test('target sentuh tab, tombol tutup, dan footer dialog Lihat', async ({
            page,
        }) => {
            await gotoList(page, '/purchase-orders', '/api/purchase-orders');
            const dialog = await openFirstViewDialog(page);
            await waitForDialogSettled(dialog);

            const tabs = dialog.locator('[data-slot="tabs-trigger"]');
            await expect(tabs).toHaveCount(3);
            for (let index = 0; index < 3; index += 1) {
                await expectMinTouchHeight(
                    tabs.nth(index),
                    `tab Lihat #${index + 1}`,
                );
            }

            const footerButtons = dialog.locator(
                '[data-slot="dialog-footer"] button',
            );
            const footerCount = await footerButtons.count();
            expect(footerCount).toBeGreaterThan(0);
            for (let index = 0; index < footerCount; index += 1) {
                await expectMinTouchHeight(
                    footerButtons.nth(index),
                    `tombol footer #${index + 1}`,
                );
            }

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/po-view-targets-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');

            await gotoList(
                page,
                '/approval-audit-trail',
                '/api/approval-audit-trail',
            );
            const auditDialog = await openFirstViewDialog(page);
            await waitForDialogSettled(auditDialog);
            const close = auditDialog.locator('[data-slot="dialog-close"]');
            await expect(close).toBeVisible();
            await expectMinTouchHeight(close, 'tombol tutup X');
            const closeBox = await close.boundingBox();
            expect(
                closeBox!.width,
                'tombol tutup X minimal 44px',
            ).toBeGreaterThanOrEqual(44);

            await page.screenshot({
                path: `${EVIDENCE_DIR}/audit-view-close-${viewport.width}.png`,
            });
        });

        test('placeholder form transaksi terbaca penuh di layar sempit', async ({
            page,
        }) => {
            await gotoList(
                page,
                '/customer-invoices',
                '/api/customer-invoices',
            );
            await page
                .getByRole('button', { name: /^(Tambah|Add)$/ })
                .first()
                .click();
            let dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(dialog);

            const invoiceInput = dialog.locator('input[type="text"]').first();
            await expectMinTouchHeight(invoiceInput, 'input faktur pelanggan');
            const invoiceFooter = dialog.locator(
                '[data-slot="entity-form-footer"] button',
            );
            for (
                let index = 0;
                index < (await invoiceFooter.count());
                index += 1
            ) {
                await expectMinTouchHeight(
                    invoiceFooter.nth(index),
                    `tombol footer faktur #${index + 1}`,
                );
            }

            const department = dialog.getByRole('combobox', {
                name: 'Departemen',
            });
            await expect(department).toBeVisible();
            await expectNoTruncation(
                department.locator('span').first(),
                'placeholder Departemen',
            );

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/customer-invoice-form-${viewport.width}.png`,
            });
            await page.keyboard.press('Escape');

            await gotoList(page, '/ar-receipts', '/api/ar-receipts');
            await page
                .getByRole('button', { name: /^(Tambah|Add)$/ })
                .first()
                .click();
            dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();
            await waitForDialogSettled(dialog);

            const bankAccount = dialog.getByRole('combobox', {
                name: 'Rekening Bank',
            });
            await bankAccount.scrollIntoViewIfNeeded();
            await expect(bankAccount).toBeVisible();
            await expectNoTruncation(
                bankAccount.locator('span').first(),
                'placeholder Rekening Bank',
            );

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/ar-receipt-form-${viewport.width}.png`,
            });
        });

        test('dialog filter bisa digulir dan field terakhir terbaca', async ({
            page,
        }) => {
            await gotoList(page, '/purchase-orders', '/api/purchase-orders');
            await page
                .getByRole('button', { name: 'Filter', exact: true })
                .click();

            const dialog = page.getByRole('dialog');
            await expect(dialog).toBeVisible();

            const scrollbar = dialog.locator(
                '[data-slot="filter-modal-scroll"] [data-slot="scroll-area-scrollbar"]',
            );
            await expect(scrollbar).toBeVisible();

            const scrollViewport = dialog.locator(
                '[data-slot="scroll-area-viewport"]',
            );
            const metrics = await scrollViewport.evaluate((element) => ({
                scrollHeight: element.scrollHeight,
                clientHeight: element.clientHeight,
            }));
            expect(
                metrics.scrollHeight,
                'area filter harus bisa digulir',
            ).toBeGreaterThan(metrics.clientHeight);

            await scrollViewport.evaluate((element) => {
                element.scrollTop = element.scrollHeight;
            });

            const lastField = dialog.getByText('Tanggal Pesan Sampai');
            await expect(lastField).toBeVisible();
            const footer = dialog.locator('[data-slot="dialog-footer"]');
            const lastBox = await lastField.boundingBox();
            const footerBox = await footer.boundingBox();
            expect(lastBox).not.toBeNull();
            expect(footerBox).not.toBeNull();
            expect(
                lastBox!.y + lastBox!.height,
                'field terakhir harus di atas footer',
            ).toBeLessThanOrEqual(footerBox!.y + 1);

            mkdirSync(EVIDENCE_DIR, { recursive: true });
            await page.screenshot({
                path: `${EVIDENCE_DIR}/po-filter-${viewport.width}.png`,
            });
        });
    });
}
