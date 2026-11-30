import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

interface AdminCardPage {
    route: string;
    apiPath: string;
    hasAdd: boolean;
    hasView: boolean;
}

const ADMIN_CARD_PAGES: AdminCardPage[] = [
    {
        route: '/approval-flows',
        apiPath: '/api/approval-flows',
        hasAdd: true,
        hasView: true,
    },
    {
        route: '/approval-delegations',
        apiPath: '/api/approval-delegations',
        hasAdd: true,
        hasView: true,
    },
    {
        route: '/pipelines',
        apiPath: '/api/pipelines',
        hasAdd: true,
        hasView: true,
    },
    {
        route: '/report-configurations',
        apiPath: '/api/report-configurations',
        hasAdd: true,
        hasView: true,
    },
    {
        route: '/audit-logs',
        apiPath: '/api/audit-logs',
        hasAdd: false,
        hasView: false,
    },
    {
        route: '/security-logs',
        apiPath: '/api/security-logs',
        hasAdd: false,
        hasView: false,
    },
    {
        route: '/approval-audit-trail',
        apiPath: '/api/approval-audit-trail',
        hasAdd: false,
        hasView: true,
    },
    {
        route: '/pipeline-audit-trail',
        apiPath: '/api/pipeline-audit-trail',
        hasAdd: false,
        hasView: true,
    },
    {
        route: '/stock-movements',
        apiPath: '/api/stock-movements',
        hasAdd: false,
        hasView: false,
    },
    {
        route: '/stock-monitor',
        apiPath: '/api/stock-monitor',
        hasAdd: false,
        hasView: false,
    },
];

async function openCards(page: Page, route: string, apiPath: string) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === apiPath,
        { timeout: 20000 },
    );
    await page.goto(route);
    await responsePromise;
    await expect(page.getByTestId('mobile-card').first()).toBeVisible({
        timeout: 20000,
    });
}

async function expectNoHorizontalScroll(page: Page) {
    const viewport = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const documentOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth,
    );
    expect(documentOverflow).toBeLessThanOrEqual(viewport + 1);

    const listOverflow = await page
        .getByTestId('mobile-card-list')
        .evaluate((element) => element.scrollWidth - element.clientWidth);
    expect(listOverflow).toBeLessThanOrEqual(1);
}

async function expectToolbarWithinViewport(page: Page, hasAdd: boolean) {
    const viewportWidth = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const toolbar = page.getByTestId('data-table-toolbar');
    await expect(toolbar).toBeVisible();

    const toolbarOverflow = await toolbar.evaluate(
        (element) => element.scrollWidth - element.clientWidth,
    );
    expect(
        toolbarOverflow,
        'toolbar tidak boleh punya geser horizontal',
    ).toBeLessThanOrEqual(1);

    const testIds = ['filter-button', 'export-button', 'columns-button'];
    if (hasAdd) {
        testIds.push('add-button');
    }

    for (const testId of testIds) {
        const button = page.getByTestId(testId);
        await expect(button, `tombol ${testId} harus terlihat`).toBeVisible();
        const box = await button.boundingBox();
        expect(box, `tombol ${testId} harus punya kotak`).not.toBeNull();
        if (!box) continue;
        expect(
            box.x,
            `tombol ${testId} tidak keluar kiri`,
        ).toBeGreaterThanOrEqual(0);
        expect(
            box.x + box.width,
            `tombol ${testId} harus di dalam viewport`,
        ).toBeLessThanOrEqual(viewportWidth + 0.5);
    }
}

async function closeDialog(page: Page) {
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
}

async function mobileDetailValues(page: Page): Promise<string[]> {
    const values = await page
        .getByTestId('mobile-card-list')
        .locator('dd')
        .allInnerTexts();
    return values.map((value) => value.trim());
}

test.describe('Issue #704: daftar kartu admin, log & stok 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const { route, apiPath, hasAdd, hasView } of ADMIN_CARD_PAGES) {
        test(`${route}: kartu tanpa tabel, tanpa geser, judul terisi, toolbar muat`, async ({
            page,
        }) => {
            await openCards(page, route, apiPath);

            await expect(page.getByTestId('mobile-card').first()).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expect(page.getByTestId('select-row')).toHaveCount(0);
            await expect(page.getByTestId('select-all')).toHaveCount(0);
            await expectNoHorizontalScroll(page);
            await expectToolbarWithinViewport(page, hasAdd);

            const sortSelect = page.getByTestId('mobile-sort-select');
            await expect(sortSelect).toBeVisible();
            const sortText = (await sortSelect.innerText()).trim();
            expect(
                sortText.length,
                'teks pemilih urutan tidak boleh kosong',
            ).toBeGreaterThan(0);

            const title = page.getByTestId('mobile-card-title').first();
            await expect(title).toBeVisible();
            const titleText = (await title.innerText()).trim();
            expect(
                titleText.length,
                'judul kartu tidak boleh kosong',
            ).toBeGreaterThan(0);

            if (hasView) {
                await page.getByTestId('mobile-card').first().click();
                await closeDialog(page);
            }
        });
    }

    test('/pipeline-audit-trail: badge state diterjemahkan ke Indonesia', async ({
        page,
    }) => {
        await openCards(
            page,
            '/pipeline-audit-trail',
            '/api/pipeline-audit-trail',
        );

        const badges = page
            .getByTestId('mobile-card')
            .locator('[data-slot="badge"]');
        const texts = (await badges.allInnerTexts()).map((text) => text.trim());

        expect(texts.length).toBeGreaterThan(0);
        expect(texts).not.toContain('Draft');
        expect(texts).not.toContain('In Maintenance');
        expect(
            texts.some((text) => text === 'Draf' || text === 'Dalam Perawatan'),
        ).toBe(true);
    });

    test('/approval-flows: jenis yang disetujui tampil Indonesia, bukan Inggris', async ({
        page,
    }) => {
        await openCards(page, '/approval-flows', '/api/approval-flows');

        const values = await mobileDetailValues(page);
        expect(values.length).toBeGreaterThan(0);

        for (const english of [
            'Asset',
            'Purchase Request',
            'Purchase Order',
            'Vehicle Loan',
        ]) {
            expect(values).not.toContain(english);
        }

        const indonesian = [
            'Aset',
            'Permintaan Pembelian',
            'Pesanan Pembelian',
            'Peminjaman Kendaraan',
        ];
        expect(values.some((value) => indonesian.includes(value))).toBe(true);
    });

    test('/pipeline-audit-trail: jenis entitas tampil Indonesia, bukan Inggris', async ({
        page,
    }) => {
        await openCards(
            page,
            '/pipeline-audit-trail',
            '/api/pipeline-audit-trail',
        );

        const values = await mobileDetailValues(page);
        expect(values.length).toBeGreaterThan(0);

        for (const english of [
            'Asset',
            'Asset Movement',
            'Asset Maintenance',
            'Asset Stocktake',
            'Supplier Bill',
            'Customer Invoice',
            'AP Payment',
            'Purchase Order',
            'Purchase Request',
        ]) {
            expect(values).not.toContain(english);
        }

        const indonesian = [
            'Aset',
            'Mutasi Aset',
            'Pemeliharaan Aset',
            'Stok Opname Aset',
            'Tagihan Pemasok',
            'Faktur Pelanggan',
            'Pembayaran Utang',
            'Pesanan Pembelian',
            'Permintaan Pembelian',
        ];
        expect(values.some((value) => indonesian.includes(value))).toBe(true);
    });
});
