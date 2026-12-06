import { expect, test, type Page } from '@playwright/test';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';

/**
 * E2E prefill draf Asisten AI (F2, issue #1026 step 2).
 *
 * Mandiri: setiap test menyuntik payload draf ke sessionStorage setelah login
 * (tanpa membuat data di DB). Draf tidak menulis DB; form hanya terisi dan
 * pengguna tetap menekan simpan sendiri.
 */

const DRAFT_STORAGE_PREFIX = 'assistant-draft-prefill:';
const BANNER_TESTID = 'assistant-draft-prefill-banner';

type DraftType =
    | 'vehicle_loan'
    | 'purchase_request'
    | 'sales_quotation'
    | 'sales_order';

interface DraftSeed {
    type: DraftType;
    target_route: string;
    prefill: Record<string, unknown>;
    warnings: string[];
}

function draftPayload(seed: DraftSeed) {
    return {
        savedAt: Date.now(),
        action: {
            type: seed.type,
            title: 'Draf uji',
            target_route: seed.target_route,
            prefill: seed.prefill,
            summary_lines: [],
            warnings: seed.warnings,
        },
    };
}

async function openWithDraft(
    page: Page,
    route: string,
    seed: DraftSeed,
): Promise<void> {
    await login(page, DEFAULT_E2E_EMAIL);
    await page.evaluate(
        ([storageKey, storageValue]) => {
            window.sessionStorage.setItem(storageKey, storageValue);
        },
        [
            `${DRAFT_STORAGE_PREFIX}${seed.type}`,
            JSON.stringify(draftPayload(seed)),
        ] as const,
    );
    await page.goto(route);
}

test.describe('Prefill draf Asisten AI pada formulir', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() => {
            window.localStorage.setItem('app_locale', 'id');
        });
    });

    test('vehicle loan request terisi dari draf dan menampilkan banner', async ({
        page,
    }) => {
        await openWithDraft(page, '/vehicle-loans/request', {
            type: 'vehicle_loan',
            target_route: '/vehicle-loans/request',
            prefill: {
                vehicle_unit_id: null,
                start_at: '2099-01-15',
                end_at: '2099-01-16',
                purpose: 'Kunjungan klien uji',
                destination: null,
                notes: null,
            },
            warnings: [
                'Kendaraan tidak ditemukan di cabang Anda. Pilih kendaraan di formulir.',
            ],
        });

        const banner = page.getByTestId(BANNER_TESTID);
        await expect(banner).toBeVisible();
        await expect(banner).toContainText(
            'Kendaraan tidak ditemukan di cabang Anda',
        );
        await expect(page.locator('#purpose')).toHaveValue(
            'Kunjungan klien uji',
        );
    });

    test('purchase request membuka dialog Tambah dengan banner draf', async ({
        page,
    }) => {
        await openWithDraft(page, '/purchase-requests', {
            type: 'purchase_request',
            target_route: '/purchase-requests',
            prefill: {
                branch_id: null,
                department_id: null,
                required_date: null,
                priority: 'high',
                notes: 'Catatan uji draf',
                items: [],
            },
            warnings: [],
        });

        const dialog = page.getByRole('dialog', {
            name: /Tambah Permintaan Pembelian Baru/,
        });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId(BANNER_TESTID)).toBeVisible();
    });

    test('sales quotation membuka dialog Tambah dengan banner draf', async ({
        page,
    }) => {
        await openWithDraft(page, '/sales-quotations', {
            type: 'sales_quotation',
            target_route: '/sales-quotations',
            prefill: {
                customer_id: null,
                branch_id: null,
                valid_until: null,
                notes: null,
                items: [],
            },
            warnings: [],
        });

        const dialog = page.getByRole('dialog', {
            name: /Tambah Penawaran Penjualan/,
        });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId(BANNER_TESTID)).toBeVisible();
    });

    test('sales order membuka dialog Tambah dengan banner draf', async ({
        page,
    }) => {
        await openWithDraft(page, '/sales-orders', {
            type: 'sales_order',
            target_route: '/sales-orders',
            prefill: {
                customer_id: null,
                branch_id: null,
                expected_delivery_date: null,
                notes: null,
                items: [],
            },
            warnings: [],
        });

        const dialog = page.getByRole('dialog', {
            name: /Tambah Pesanan Penjualan/,
        });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByTestId(BANNER_TESTID)).toBeVisible();
    });

    test('tanpa draf, dialog tidak terbuka otomatis dan tidak ada banner', async ({
        page,
    }) => {
        await login(page, DEFAULT_E2E_EMAIL);
        await page.goto('/purchase-requests');

        await expect(page.getByRole('heading').first()).toBeVisible();
        await expect(page.getByTestId(BANNER_TESTID)).toHaveCount(0);
        await expect(
            page.getByRole('dialog', {
                name: /Tambah Permintaan Pembelian Baru/,
            }),
        ).toHaveCount(0);
    });
});
