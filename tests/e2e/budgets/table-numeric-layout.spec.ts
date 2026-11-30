import { expect, test, type Locator, type Page } from '@playwright/test';
import { openModule } from '../helpers';

async function boxOf(locator: Locator) {
    const box = await locator.boundingBox();
    expect(box).not.toBeNull();
    return box!;
}

function columnIndexOf(head: Locator) {
    return head.evaluate(
        (el) =>
            Array.prototype.indexOf.call(el.parentElement!.children, el) + 1,
    );
}

// Tepi kanan tombol header dibandingkan dengan teks nilai, bukan tepi sel.
async function expectNumericHeaderRightAligned(
    page: Page,
    label: string,
): Promise<void> {
    const head = page.locator('th', { hasText: label }).first();
    await expect(head).toBeVisible();
    const index = await columnIndexOf(head);
    const valueText = page
        .locator(`tbody tr:first-child td:nth-child(${index}) > div`)
        .first();
    await expect(valueText).toBeVisible();

    const headRight = await head
        .locator('button')
        .first()
        .evaluate((el) => el.getBoundingClientRect().right);
    const valueRight = await valueText.evaluate(
        (el) => el.getBoundingClientRect().right,
    );
    expect(Math.abs(headRight - valueRight)).toBeLessThanOrEqual(4);
}

// Issue #703: halaman ini memakai kartu di ponsel, jadi yang diperiksa adalah
// kartu yang muat tanpa geser horizontal dan tombol aksinya tetap terlihat.
async function expectMobileCardsWithoutHorizontalScroll(
    page: Page,
): Promise<void> {
    await expect(page.getByTestId('mobile-card').first()).toBeVisible();
    await expect(page.locator('table')).toHaveCount(0);

    const viewport = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const documentOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth,
    );
    expect(documentOverflow).toBeLessThanOrEqual(viewport + 1);

    const action = page
        .getByTestId('mobile-card-actions')
        .first()
        .locator('button');
    await expect(action).toBeVisible();
    const actionBox = await action.boundingBox();
    expect(actionBox).not.toBeNull();
    if (actionBox) {
        expect(actionBox.x + actionBox.width).toBeLessThanOrEqual(viewport + 1);
    }
}

test.describe('Budgets - kolom angka & layout', () => {
    test('header Total Amount rata kanan dan jarak ke tanggal >= 16px di 1440', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openModule(page, '/budgets', '/api/budgets');

        await expectNumericHeaderRightAligned(page, 'Total Amount');

        const head = page.locator('th', { hasText: 'Total Amount' }).first();
        const index = await columnIndexOf(head);
        const amountCell = page
            .locator(`tbody tr:first-child td:nth-child(${index})`)
            .first();
        const dateCell = page
            .locator(`tbody tr:first-child td:nth-child(${index + 1})`)
            .first();
        const valueBox = await boxOf(amountCell.locator('div').first());
        const dateBox = await boxOf(dateCell);
        const gap = dateBox.x - (valueBox.x + valueBox.width);
        expect(gap).toBeGreaterThanOrEqual(16);
    });

    test('halaman anggaran memakai kartu tanpa geser horizontal di 390', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openModule(page, '/budgets', '/api/budgets');
        await expectMobileCardsWithoutHorizontalScroll(page);
    });
});

test.describe('Purchase Orders & Assets - kolom uang rata kanan', () => {
    test('header Grand Total PO rata kanan dengan nilai di 1440', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openModule(page, '/purchase-orders', '/api/purchase-orders');
        await expectNumericHeaderRightAligned(page, 'Grand Total');
    });

    test('header Cost Assets rata kanan dengan nilai di 1440', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openModule(page, '/assets', '/api/assets');
        await expectNumericHeaderRightAligned(page, 'Cost');
    });
});

test.describe('Meta baris kedua tidak menduplikasi kolom', () => {
    test('Purchase Orders: meta memakai gudang, bukan supplier yang sudah punya kolom', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openModule(page, '/purchase-orders', '/api/purchase-orders');

        const row = page.locator('tbody tr').first();
        const poNumberHead = page
            .locator('th', { hasText: 'PO Number' })
            .first();
        const poIndex = await columnIndexOf(poNumberHead);
        const poCell = row.locator(`td:nth-child(${poIndex})`);
        const meta = poCell.locator('div.text-xs').first();
        await expect(meta).toBeVisible();

        const apiToken = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        expect(apiToken).toBeTruthy();
        const apiRes = await page.request.get(
            '/api/purchase-orders?per_page=1',
            {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${apiToken}`,
                },
            },
        );
        expect(apiRes.ok()).toBeTruthy();
        const apiJson = (await apiRes.json()) as Record<string, unknown>;
        const list = (
            Array.isArray(apiJson.data) ? apiJson.data : []
        ) as Array<{ warehouse?: { name?: string } }>;
        const warehouseName = list[0]?.warehouse?.name;
        expect(warehouseName).toBeTruthy();

        expect((await meta.innerText()).trim()).toBe(warehouseName);
    });
});

test.describe('Bank reconciliations - kolom angka & layout', () => {
    test('header angka Statement, Book, Difference rata kanan di 1440', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openModule(
            page,
            '/bank-reconciliations',
            '/api/bank-reconciliations',
        );

        await expectNumericHeaderRightAligned(page, 'Statement Balance');
        await expectNumericHeaderRightAligned(page, 'Book Balance');
        await expectNumericHeaderRightAligned(page, 'Difference');
    });

    test('halaman rekonsiliasi bank memakai kartu tanpa geser horizontal di 390', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openModule(
            page,
            '/bank-reconciliations',
            '/api/bank-reconciliations',
        );
        await expectMobileCardsWithoutHorizontalScroll(page);
    });
});
