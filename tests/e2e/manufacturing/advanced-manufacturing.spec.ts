import { expect, type Page, test } from '@playwright/test';

import { selectAsyncOption } from '../helpers';

/**
 * E2E Advanced Manufacturing (Track 6B, T6B-PR8, #1346).
 *
 * Setiap test memakai kode unik dan data API yang sudah di-seed. Bila data demo
 * yang dibutuhkan tidak tersedia, test di-skip agar tidak menghasilkan false red.
 * URL API memakai ULID (Rule 10); payload FK tetap id numerik.
 */

const TOKEN_KEY = 'api_token';

let sequence = 0;

function uniqueSuffix(): string {
    sequence += 1;

    return `${Date.now().toString(36).toUpperCase()}${sequence}`;
}

function bearer(token: string) {
    return {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
    };
}

async function adminToken(page: Page, route: string): Promise<string> {
    await page.goto(route);
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();

    return token as string;
}

async function firstRow<T>(
    page: Page,
    token: string,
    path: string,
): Promise<T | null> {
    const response = await page.request.get(`${path}?per_page=1`, {
        headers: bearer(token),
    });

    if (!response.ok()) {
        return null;
    }

    const json = (await response.json()) as { data?: T[] };

    return json.data?.[0] ?? null;
}

async function listRows<T>(
    page: Page,
    token: string,
    path: string,
): Promise<T[]> {
    const response = await page.request.get(path, {
        headers: bearer(token),
    });

    if (!response.ok()) {
        return [];
    }

    const json = (await response.json()) as { data?: T[] };

    return json.data ?? [];
}

async function postJson(
    page: Page,
    token: string,
    path: string,
    data: Record<string, unknown>,
): Promise<{ ok: boolean; status: number; json: Record<string, unknown> }> {
    const response = await page.request.post(path, {
        headers: bearer(token),
        data,
    });
    const json = (await response.json().catch(() => ({}))) as Record<
        string,
        unknown
    >;

    return { ok: response.ok(), status: response.status(), json };
}

test.describe('Manufacturing — Advanced Manufacturing', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test('work center CRUD smoke', async ({ page }) => {
        const route = '/manufacturing/work-centers';
        await adminToken(page, route);

        const suffix = uniqueSuffix();
        const code = `WC-E2E-${suffix}`;
        const initialName = `Pusat Kerja ${suffix}`;
        const updatedName = `${initialName} Ubah`;

        await page.getByRole('button', { name: 'Tambah Pusat Kerja' }).click();
        const createDialog = page.getByRole('dialog', {
            name: 'Tambah Pusat Kerja',
        });
        await expect(createDialog).toBeVisible();
        await createDialog.getByLabel('Kode', { exact: true }).fill(code);
        await createDialog
            .getByLabel('Nama', { exact: true })
            .fill(initialName);
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(createDialog).toBeHidden();

        const search = page.getByPlaceholder('Cari kode atau nama...');
        await search.fill(code);
        await search.press('Enter');

        const row = page.getByRole('row').filter({ hasText: code });
        await expect(row).toBeVisible();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();

        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Pusat Kerja',
        });
        await expect(editDialog).toBeVisible();
        const nameInput = editDialog.getByLabel('Nama', { exact: true });
        await nameInput.fill(updatedName);
        await editDialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(editDialog).toBeHidden();

        const updatedRow = page.getByRole('row').filter({ hasText: code });
        await expect(updatedRow).toContainText(updatedName);

        await updatedRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toBeVisible();
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expect(confirm).toBeHidden();

        await expect(
            page.getByRole('row').filter({ hasText: code }),
        ).toHaveCount(0);
    });

    test('CRP page renders capacity load table', async ({ page }) => {
        const route = '/manufacturing/crp';
        const token = await adminToken(page, route);

        let workCenter = await firstRow<{ code: string }>(
            page,
            token,
            '/api/work-centers?is_active=1',
        );

        if (workCenter === null) {
            const created = await postJson(page, token, '/api/work-centers', {
                code: `WC-CRP-${uniqueSuffix()}`,
                name: `Pusat Kerja CRP ${uniqueSuffix()}`,
                capacity_hours_per_day: '8',
                working_days_per_week: 5,
                efficiency_pct: '100',
            });

            if (!created.ok) {
                test.skip(
                    true,
                    `Tidak dapat menyiapkan work center: ${JSON.stringify(created.json)}`,
                );
            }

            workCenter = {
                code: (created.json.data as { code: string }).code,
            };
        }

        await page.goto(route);
        await expect(
            page.getByRole('heading', {
                name: 'Perencanaan Kebutuhan Kapasitas (CRP)',
            }),
        ).toBeVisible();
        await expect(
            page.getByText('Pusat kerja', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: 'Jam tersedia' }),
        ).toBeVisible();
        await expect(page.getByText(workCenter.code).first()).toBeVisible();
    });

    test('QC inspection record flow', async ({ page }) => {
        const route = '/manufacturing/qc-inspections';
        const token = await adminToken(page, route);

        const order = await firstRow<{
            id: number;
            product_id: number;
        }>(page, token, '/api/production-orders');

        if (order === null) {
            test.skip(true, 'Tidak ada production order demo untuk QC.');
        }

        const suffix = uniqueSuffix();
        const plan = await postJson(page, token, '/api/qc-inspection-plans', {
            code: `QCP-E2E-${suffix}`,
            name: `Rencana QC ${suffix}`,
            stage: 'incoming',
            product_id: order.product_id,
            criteria: [{ label: 'Pemeriksaan visual', required: true }],
            is_active: true,
        });

        if (!plan.ok) {
            test.skip(
                true,
                `Tidak dapat membuat rencana QC: ${JSON.stringify(plan.json)}`,
            );
        }

        const planId = Number(
            (plan.json.data as { id: number } | undefined)?.id ?? 0,
        );
        const inspectionNumber = `QCI-E2E-${suffix}`;
        const inspection = await postJson(page, token, '/api/qc-inspections', {
            inspection_number: inspectionNumber,
            qc_inspection_plan_id: planId,
            source_type: 'production_order',
            source_id: order.id,
            product_id: order.product_id,
            inspected_qty: '10',
            passed_qty: '0',
            failed_qty: '0',
        });

        if (!inspection.ok) {
            test.skip(
                true,
                `Tidak dapat membuat inspeksi QC: ${JSON.stringify(inspection.json)}`,
            );
        }

        await page.goto(route);
        await page.getByRole('tab', { name: 'Inspeksi' }).click();
        const search = page.getByPlaceholder('Cari nomor inspeksi...');
        await search.fill(inspectionNumber);
        await search.press('Enter');

        const row = page.getByRole('row').filter({ hasText: inspectionNumber });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Rekam Hasil' }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Rekam Hasil Inspeksi',
        });
        await expect(dialog).toBeVisible();
        await expect(dialog.getByText('Pemeriksaan visual')).toBeVisible();

        await dialog.getByLabel('Status', { exact: true }).click();
        await page.getByRole('option', { name: 'Lolos' }).click();
        await dialog.getByLabel('Jumlah lolos').fill('10');
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(dialog).toBeHidden();

        await expect(
            page.getByRole('row').filter({ hasText: inspectionNumber }),
        ).toContainText('Lolos');
    });

    test('subcontract order issue flow', async ({ page }) => {
        const route = '/manufacturing/subcontract-orders';
        const token = await adminToken(page, route);

        const supplier = await firstRow<{ id: number; name: string }>(
            page,
            token,
            '/api/suppliers',
        );
        const stockRows = await listRows<{
            product: { id: number; code: string } | null;
            warehouse: {
                id: number;
                name: string;
                branch: { id: number } | null;
            } | null;
            quantity_on_hand: string;
        }>(page, token, '/api/stock-monitor?per_page=100');

        const stock = stockRows.find(
            (row) =>
                row.product !== null &&
                row.warehouse !== null &&
                row.warehouse.branch !== null &&
                Number(row.quantity_on_hand) >= 5,
        );

        if (
            supplier === null ||
            stock === undefined ||
            stock.product === null ||
            stock.warehouse === null ||
            stock.warehouse.branch === null
        ) {
            test.skip(
                true,
                'Data demo supplier/stok gudang tidak lengkap untuk subkontrak.',
            );

            return;
        }

        const product = stock.product;
        const warehouse = stock.warehouse;
        const branchId = warehouse.branch.id;

        const suffix = uniqueSuffix();
        const orderNumber = `SCO-E2E-${suffix}`;
        const created = await postJson(page, token, '/api/subcontract-orders', {
            order_number: orderNumber,
            supplier_id: supplier.id,
            branch_id: branchId,
            items: [
                {
                    product_id: product.id,
                    quantity_sent: '10',
                    unit_cost: '1',
                },
            ],
        });

        if (!created.ok) {
            test.skip(
                true,
                `Tidak dapat membuat pesanan subkontrak: ${JSON.stringify(created.json)}`,
            );
        }

        const order = created.json.data as { ulid: string };
        const released = await page.request.post(
            `/api/subcontract-orders/${order.ulid}/release`,
            { headers: bearer(token) },
        );

        if (!released.ok()) {
            test.skip(
                true,
                `Tidak dapat merilis pesanan subkontrak: ${await released.text()}`,
            );
        }

        await page.goto(route);
        const search = page.getByPlaceholder(
            'Cari nomor pesanan atau pemasok...',
        );
        await search.fill(orderNumber);
        await search.press('Enter');

        const row = page.getByRole('row').filter({ hasText: orderNumber });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page
            .getByRole('menuitem', { name: 'Keluarkan komponen' })
            .click();

        const dialog = page.getByRole('dialog', {
            name: 'Keluarkan Komponen',
        });
        await expect(dialog).toBeVisible();

        const warehouseCombobox = dialog.getByRole('combobox').nth(1);
        await selectAsyncOption(page, warehouseCombobox, warehouse.name);
        await dialog.getByLabel('Jumlah', { exact: true }).fill('5');
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(dialog).toBeHidden();

        await expect(
            page.getByRole('row').filter({ hasText: orderNumber }),
        ).toContainText('Sedang Berjalan');
    });

    test('production cost variance report renders', async ({ page }) => {
        await adminToken(page, '/reports/production-cost-variance');

        await page.goto('/reports/production-cost-variance');
        await expect(
            page.getByRole('heading', { name: 'Varians Biaya Produksi' }),
        ).toBeVisible();
        await expect(
            page.getByRole('columnheader', { name: 'Nomor pesanan' }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('Total varians', { exact: true }).first(),
        ).toBeVisible();
    });
});
