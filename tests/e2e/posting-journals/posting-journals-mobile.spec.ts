import { expect, test, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { expectResponseOk, login } from '../helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/posting-journals';

const ENTRIES = [
    {
        id: 900001,
        entry_number: 'JE-2026-0001',
        entry_date: '2026-01-15',
        reference: 'E2E-750-A',
        description: 'Penjualan tunai cabang utama',
        fiscal_year_id: 1,
        fiscal_year: { id: 1, name: '2026' },
        status: 'draft',
        lines: [
            {
                id: 1,
                account_id: 1,
                account_name: 'Kas di Bank',
                debit: 1500,
                credit: 0,
            },
            {
                id: 2,
                account_id: 2,
                account_name: 'Pendapatan Penjualan',
                debit: 0,
                credit: 1500,
            },
        ],
        total_debit: 1500,
        total_credit: 1500,
        created_by: { id: 1, name: 'Admin' },
        created_at: '2026-01-15T00:00:00Z',
        updated_at: '2026-01-15T00:00:00Z',
    },
    {
        id: 900002,
        entry_number: 'JE-2026-0002',
        entry_date: '2026-01-16',
        reference: 'E2E-750-B',
        description:
            'Pembelian perlengkapan kantor dengan deskripsi panjang untuk menguji pemotongan teks pada kartu ponsel',
        fiscal_year_id: 1,
        fiscal_year: { id: 1, name: '2026' },
        status: 'draft',
        lines: [
            {
                id: 3,
                account_id: 3,
                account_name: 'Perlengkapan Kantor',
                debit: 2750000,
                credit: 0,
            },
            {
                id: 4,
                account_id: 4,
                account_name: 'Kas Kecil',
                debit: 0,
                credit: 2750000,
            },
        ],
        total_debit: 2750000,
        total_credit: 2750000,
        created_by: { id: 1, name: 'Admin' },
        created_at: '2026-01-16T00:00:00Z',
        updated_at: '2026-01-16T00:00:00Z',
    },
];

async function mockPostingJournals(page: Page, entries: unknown[]) {
    await page.route('**/api/posting-journals**', async (route) => {
        const request = route.request();
        const url = new URL(request.url());

        if (
            request.method() === 'POST' &&
            url.pathname.endsWith('/api/posting-journals/post')
        ) {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({ message: 'Jurnal berhasil diposting.' }),
            });
            return;
        }

        if (
            request.method() === 'GET' &&
            url.pathname.replace(/\/+$/, '') === '/api/posting-journals'
        ) {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    data: entries,
                    meta: {
                        current_page: 1,
                        per_page: 15,
                        total: entries.length,
                        last_page: 1,
                        from: entries.length > 0 ? 1 : 0,
                        to: entries.length,
                    },
                }),
            });
            return;
        }

        await route.continue();
    });
}

async function openPostingJournals(page: Page) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname === '/api/posting-journals',
        { timeout: 20000 },
    );
    await page.goto('/posting-journals');
    await expectResponseOk(await responsePromise);
}

async function captureScreenshot(page: Page, name: string) {
    mkdirSync(EVIDENCE_DIR, { recursive: true });
    await page.screenshot({
        path: `${EVIDENCE_DIR}/${name}.png`,
        fullPage: true,
    });
}

async function expectNoHorizontalScroll(page: Page) {
    const overflow = await page.evaluate(() => {
        const list = document.querySelector(
            '[data-testid="mobile-card-list"]',
        ) as HTMLElement | null;
        return {
            document:
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
            list: list ? list.scrollWidth - list.clientWidth : 0,
        };
    });

    expect(overflow.document).toBeLessThanOrEqual(1);
    expect(overflow.list).toBeLessThanOrEqual(1);
}

test.describe('Issue #750: Jurnal Posting sebagai kartu di ponsel', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const width of [360, 390]) {
        test(`${width}px: state kosong tanpa header tabel`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 844 });
            await mockPostingJournals(page, []);
            await openPostingJournals(page);

            await expect(page.getByTestId('mobile-card-list')).toBeVisible();
            await expect(page.getByText('Tidak ada draf jurnal')).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expect(page.getByRole('columnheader')).toHaveCount(0);
            await expect(
                page.getByRole('button', { name: 'Bersihkan' }),
            ).toBeVisible();
            await expect(
                page.getByText('Draf jurnal', { exact: true }),
            ).toBeVisible();
            await expect(
                page.getByText('Menampilkan', { exact: true }),
            ).toBeVisible();
            await expect(
                page.getByText('Total halaman', { exact: true }),
            ).toBeVisible();
            await expect(
                page.getByText('Dipilih', { exact: true }),
            ).toBeVisible();
            await expect(
                page.getByText('Total dipilih', { exact: true }),
            ).toBeVisible();
            await expectNoHorizontalScroll(page);
            await captureScreenshot(page, `empty-${width}`);
        });
    }

    for (const width of [360, 390]) {
        test(`${width}px: kartu berisi menampilkan jurnal, baris, debit, kredit, status, dan aksi`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 844 });
            await mockPostingJournals(page, ENTRIES);
            await openPostingJournals(page);

            const cards = page.getByTestId('mobile-card');
            await expect(cards).toHaveCount(ENTRIES.length);
            await expect(page.locator('table')).toHaveCount(0);

            const first = cards.first();
            await expect(first.getByTestId('mobile-card-title')).toContainText(
                'JE-2026-0001',
            );
            await expect(
                first.getByTestId('mobile-card-subtitle'),
            ).toContainText('Penjualan tunai cabang utama');
            await expect(
                first.getByText('Draf', { exact: true }),
            ).toBeVisible();
            const amount = first.getByTestId('mobile-card-amount');
            await expect(amount).toBeVisible();
            await expect(amount).toContainText('Debit');
            await expect(
                first.getByText('Kredit', { exact: true }),
            ).toBeVisible();
            await expect(
                first.getByText('Baris', { exact: true }),
            ).toBeVisible();
            await expect(
                first.getByText('Tanggal', { exact: true }),
            ).toBeVisible();
            await expectNoHorizontalScroll(page);
            await captureScreenshot(page, `populated-${width}`);

            const checkbox = first.getByRole('checkbox');
            await expect(checkbox).toBeVisible();
            await checkbox.click();

            const selectionAlert = page.getByText('Pilihan aktif', {
                exact: true,
            });
            await expect(selectionAlert).toBeVisible();

            const postButton = page.getByRole('button', {
                name: /Posting Terpilih/i,
            });
            await expect(postButton).toBeEnabled();
            await expect(postButton).toContainText('(1)');
            await captureScreenshot(page, `selected-${width}`);

            // Efek async (mis. debounce pencarian) tidak boleh mereset pilihan
            // di antara pengecekan dan klik tombol posting.
            await expect(selectionAlert).toBeVisible();
            await expect(postButton).toBeEnabled();

            const postRequest = page.waitForRequest(
                (request) =>
                    request.method() === 'POST' &&
                    new URL(request.url()).pathname ===
                        '/api/posting-journals/post',
            );
            await postButton.click();

            expect((await postRequest).postDataJSON()).toEqual({
                ids: [900001],
            });
            await expect(
                page.getByText('Jurnal berhasil diposting.'),
            ).toBeVisible();
        });
    }

    test('1280px: desktop tetap memakai tabel', async ({ page }) => {
        await page.setViewportSize({ width: 1280, height: 800 });
        await mockPostingJournals(page, ENTRIES);
        await openPostingJournals(page);

        await expect(page.locator('table')).toBeVisible();
        const headers = await page.getByRole('columnheader').allInnerTexts();
        expect(headers).toEqual(
            expect.arrayContaining([
                'Journal',
                'Lines',
                'Debit',
                'Credit',
                'Status',
            ]),
        );
        await expect(page.getByText('JE-2026-0001')).toBeVisible();
        await expect(page.getByTestId('mobile-card')).toHaveCount(0);
        await captureScreenshot(page, 'desktop-1280');
    });
});
