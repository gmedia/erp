import { randomUUID } from 'node:crypto';

import {
    expect,
    type Locator,
    type Page,
    type TestInfo,
} from '@playwright/test';

export type Row = Record<string, unknown>;
type Named = { id: number; code: string; name: string };
type Bin = { id: number; code: string; barcode: string };
export type Fixture = {
    warehouse: Named;
    product: Named;
    binA: Bin;
    binB: Bin;
};

const suffix = () =>
    `${Date.now().toString().slice(-7)}${Math.floor(Math.random() * 90 + 10)}`;

/** GTIN-13 Indonesia (prefiks 899) dengan digit pemeriksa valid. */
function gtin13(): string {
    const body = `899${suffix()}`;
    const sum = [...body].reduce(
        (total, digit, i) => total + Number(digit) * (i % 2 === 0 ? 1 : 3),
        0,
    );

    return `${body}${(10 - (sum % 10)) % 10}`;
}

export async function api<T = Row>(
    page: Page,
    path: string,
    data?: object,
): Promise<T> {
    const [token, company] = await page.evaluate(() => [
        localStorage.getItem('api_token') ?? '',
        localStorage.getItem('active_company_id'),
    ]);
    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
        ...(company ? { 'X-Company-Id': company } : {}),
    };
    const response = data
        ? await page.request.post(path, { headers, data })
        : await page.request.get(path, { headers });
    expect(response.ok(), `${path}: ${await response.text()}`).toBeTruthy();

    return (await response.json()) as T;
}

export const scanBody = (fx: Fixture, bin: Bin, op: string, qty: string) => ({
    client_operation_id: randomUUID(),
    operation_type: op,
    warehouse_id: fx.warehouse.id,
    warehouse_bin_id: bin.id,
    product_id: fx.product.id,
    quantity: qty,
});

/** Gudang, dua bin, dan produk ber-GTIN baru; stok awal lewat putaway RF sungguhan. */
export async function createFixture(
    page: Page,
    stock: { a?: string; b?: string } = {},
): Promise<Fixture> {
    const code = suffix();
    const first = async (path: string) =>
        (await api<{ data: { id: number }[] }>(page, `${path}?per_page=1`))
            .data[0].id;
    const create = async <T>(path: string, data: object) =>
        (await api<{ data: T }>(page, path, data)).data;

    const warehouse = await create<Named>('/api/warehouses', {
        branch_id: await first('/api/branches'),
        code: `GD-${code}`,
        name: `Gudang Distribusi Bekasi ${code}`,
    });
    const zone = await create<Row>('/api/warehouse-zones', {
        warehouse_id: warehouse.id,
        code: `ZN-${code}`,
        name: 'Zona Penyimpanan',
    });
    const bin = async (binCode: string): Promise<Bin> => {
        const barcode = `BIN-${binCode}`;
        const created = await create<Row>('/api/warehouse-bins', {
            warehouse_id: warehouse.id,
            warehouse_zone_id: zone.id,
            code: binCode,
            barcode,
        });

        return { id: created.id as number, code: binCode, barcode };
    };
    const fx: Fixture = {
        warehouse,
        binA: await bin(`A01-${code}`),
        binB: await bin(`B02-${code}`),
        product: await create<Named>('/api/products', {
            code: gtin13(),
            name: 'Mie Instan Goreng 85 g',
            type: 'finished_good',
            product_category_id: await first('/api/product-categories'),
            unit_id: await first('/api/units'),
            cost: '2500',
            selling_price: '3500',
            billing_model: 'one_time',
            status: 'active',
        }),
    };

    for (const [target, qty] of [
        [fx.binA, stock.a],
        [fx.binB, stock.b],
    ] as const) {
        if (qty) {
            const body = scanBody(fx, target, 'putaway', qty);
            await api(page, '/api/wms/offline-scans', body);
        }
    }

    return fx;
}

export async function pickOption(page: Page, testId: string, name: string) {
    await page.getByTestId(testId).click();
    await page.getByRole('option', { name }).click();
}

export async function openScanner(page: Page, fx: Fixture) {
    await page.goto('/wms/rf-scanner');
    await pickOption(page, 'rf-warehouse-select', fx.warehouse.code);
}

/** Pindai barcode bin A (bin terpilih otomatis), pilih produk, isi kuantitas. */
export async function fillScan(
    page: Page,
    fx: Fixture,
    quantity: string,
    operation?: string,
) {
    if (operation) await pickOption(page, 'rf-operation-select', operation);
    await page.getByTestId('rf-barcode-input').fill(fx.binA.barcode);
    await expect(page.getByTestId('rf-bin-select')).toContainText(fx.binA.code);
    await pickOption(page, 'rf-product-select', fx.product.code);
    await page.getByTestId('rf-quantity-input').fill(quantity);
}

/**
 * UI menyinkronkan tiap entri outbox lewat POST /api/wms/offline-scans (berurutan),
 * bukan /batch. Klik aksi lalu tunggu POST yang dipicunya.
 */
export async function clickAndSync(page: Page, action: Locator) {
    const [response] = await Promise.all([
        page.waitForResponse(
            (r) =>
                r.request().method() === 'POST' &&
                r.url().endsWith('/api/wms/offline-scans'),
        ),
        action.click(),
    ]);

    return response;
}

export const syncOutbox = (page: Page) =>
    clickAndSync(page, page.getByTestId('rf-sync-outbox'));

/** Aksi resolusi konflik memicu sinkronisasi otomatis: 201 + payload operasi baru. */
export async function resolveWith(page: Page, action: Locator): Promise<Row> {
    const response = await clickAndSync(page, action);
    expect(response.status()).toBe(201);

    return ((await response.json()) as { data: Row }).data;
}

/** Pick 8 dari bin A (stok 5), sinkronkan, dan kembalikan dialog konflik 409 nyata. */
export async function provokeConflict(page: Page, fx: Fixture) {
    await openScanner(page, fx);
    await fillScan(page, fx, '8');
    await page.getByTestId('rf-add-outbox').click();
    const response = await syncOutbox(page);
    expect(response.status()).toBe(409);
    expect(await response.json()).toMatchObject({
        error_code: 'wms.offline_stock_conflict',
    });
    const dialog = page.getByTestId('rf-conflict-dialog');
    for (const [metric, qty] of [
        ['requested', '8.0000'],
        ['available', '5.0000'],
        ['shortfall', '3.0000'],
    ]) {
        await expect(dialog.getByTestId(`rf-conflict-${metric}`)).toHaveText(
            qty,
        );
    }

    return dialog;
}

/**
 * AppLayout memakai `overflow-x-clip`, sehingga metrik dokumen selalu 0 walau konten
 * terpotong; `spill` mengukur root halaman dan pembungkus pemotongnya.
 */
export async function checkpoint(
    page: Page,
    info: TestInfo,
    scheme: string,
    name: string,
) {
    const m = await page.evaluate(() => {
        const doc = document.documentElement;
        const root = document.querySelector(
            '[data-testid="wms-rf-scanner-page"]',
        );
        if (!root) throw new Error('RF scanner page root not found');
        let shell = root.parentElement;
        while (shell && getComputedStyle(shell).overflowX === 'visible') {
            shell = shell.parentElement;
        }
        const spill = (el: Element | null) =>
            el ? el.scrollWidth - el.clientWidth : 0;

        return {
            overflow: doc.scrollWidth - doc.clientWidth,
            spill: Math.max(spill(root), spill(shell)),
            dark: doc.classList.contains('dark'),
            width: window.innerWidth,
        };
    });
    await page.screenshot({ path: info.outputPath(`${scheme}-${name}.png`) });
    expect(m, `${scheme} ${name}`).toMatchObject({
        dark: scheme === 'dark',
        width: 390,
    });
    expect(m.overflow, `${scheme} ${name} overflow`).toBeLessThanOrEqual(1);
    expect(m.spill, `${scheme} ${name} clipped`).toBeLessThanOrEqual(1);
}
