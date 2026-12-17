import { expect, test, type APIResponse, type Page } from '@playwright/test';

import { selectAsyncOption } from '../helpers';

/**
 * E2E Advanced Manufacturing (Track 6B, T6B-PR9, #1347).
 *
 * Setiap test memakai kode unik dan data API yang sudah di-seed. Respons API
 * non-2xx selalu menggagalkan test; `test.skip` hanya dipakai bila respons 2xx
 * tidak memuat data demo yang benar-benar dibutuhkan. URL API memakai ULID
 * (Rule 10); payload FK tetap id numerik.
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

async function requireOk(
    response: APIResponse,
    context: string,
): Promise<void> {
    if (response.ok()) {
        return;
    }

    const body = await response.text().catch(() => '');

    throw new Error(`${context} gagal (${response.status()}): ${body}`);
}

async function firstRow<T>(
    page: Page,
    token: string,
    path: string,
): Promise<T | null> {
    const separator = path.includes('?') ? '&' : '?';
    const response = await page.request.get(`${path}${separator}per_page=1`, {
        headers: bearer(token),
    });
    await requireOk(response, `GET ${path}`);

    const json = (await response.json()) as { data?: T[] };

    return json.data?.[0] ?? null;
}

async function firstRowByCode<T extends { code: string }>(
    page: Page,
    token: string,
    path: string,
    code: string,
): Promise<T | null> {
    const separator = path.includes('?') ? '&' : '?';
    const response = await page.request.get(
        `${path}${separator}search=${encodeURIComponent(code)}&per_page=100`,
        { headers: bearer(token) },
    );
    await requireOk(response, `GET ${path}?search=${code}`);

    const json = (await response.json()) as { data?: T[] };

    return json.data?.find((item) => item.code === code) ?? null;
}

async function postJson(
    page: Page,
    token: string,
    path: string,
    data: Record<string, unknown>,
): Promise<Record<string, unknown>> {
    const response = await page.request.post(path, {
        headers: bearer(token),
        data,
    });
    await requireOk(response, `POST ${path}`);

    return (await response.json().catch(() => ({}))) as Record<string, unknown>;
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
            const suffix = uniqueSuffix();
            const created = await postJson(page, token, '/api/work-centers', {
                code: `WC-CRP-${suffix}`,
                name: `Pusat Kerja CRP ${suffix}`,
                capacity_hours_per_day: '8',
                working_days_per_week: 5,
                efficiency_pct: '100',
            });

            workCenter = {
                code: (created.data as { code: string }).code,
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

    test('CRP filters capacity load by work center', async ({ page }) => {
        const route = '/manufacturing/crp';
        const token = await adminToken(page, route);

        let workCenter = await firstRow<{ code: string; name: string }>(
            page,
            token,
            '/api/work-centers?is_active=1',
        );

        if (workCenter === null) {
            const suffix = uniqueSuffix();
            const code = `WC-CRPF-${suffix}`;
            const name = `Pusat Kerja Filter CRP ${suffix}`;

            await postJson(page, token, '/api/work-centers', {
                code,
                name,
                capacity_hours_per_day: '8',
                working_days_per_week: 5,
                efficiency_pct: '100',
            });

            workCenter = { code, name };
        }

        await page.goto(route);
        await expect(
            page.getByRole('columnheader', { name: 'Jam beban terencana' }),
        ).toBeVisible();

        const workCenterFilter = page.getByRole('combobox').nth(1);
        await selectAsyncOption(page, workCenterFilter, workCenter.code);

        const row = page.getByRole('row').filter({ hasText: workCenter.code });
        await expect(row.first()).toBeVisible();
        await expect(
            row
                .first()
                .getByText('Dalam kapasitas')
                .or(row.first().getByText('Kelebihan beban')),
        ).toBeVisible();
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

        const planId = Number(
            (plan.data as { id: number } | undefined)?.id ?? 0,
        );
        expect(planId, 'id rencana QC').toBeGreaterThan(0);

        const inspectionNumber = `QCI-E2E-${suffix}`;
        await postJson(page, token, '/api/qc-inspections', {
            inspection_number: inspectionNumber,
            qc_inspection_plan_id: planId,
            source_type: 'production_order',
            source_id: order.id,
            product_id: order.product_id,
            inspected_qty: '10',
            passed_qty: '0',
            failed_qty: '0',
        });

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

    test('QC inspection failed record flow', async ({ page }) => {
        const route = '/manufacturing/qc-inspections';
        const token = await adminToken(page, route);

        const order = await firstRow<{
            id: number;
            product_id: number;
        }>(page, token, '/api/production-orders');

        if (order === null) {
            test.skip(true, 'Tidak ada production order demo untuk QC gagal.');
        }

        const suffix = uniqueSuffix();
        const plan = await postJson(page, token, '/api/qc-inspection-plans', {
            code: `QCP-E2E-F-${suffix}`,
            name: `Rencana QC Gagal ${suffix}`,
            stage: 'final',
            product_id: order.product_id,
            criteria: [{ label: 'Pemeriksaan jahitan', required: true }],
            is_active: true,
        });

        const planId = Number(
            (plan.data as { id: number } | undefined)?.id ?? 0,
        );
        expect(planId, 'id rencana QC gagal').toBeGreaterThan(0);

        const inspectionNumber = `QCI-E2E-F-${suffix}`;
        await postJson(page, token, '/api/qc-inspections', {
            inspection_number: inspectionNumber,
            qc_inspection_plan_id: planId,
            source_type: 'production_order',
            source_id: order.id,
            product_id: order.product_id,
            inspected_qty: '10',
            passed_qty: '0',
            failed_qty: '0',
        });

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

        await dialog.getByLabel('Status', { exact: true }).click();
        await page.getByRole('option', { name: 'Gagal' }).click();
        await dialog.getByLabel('Jumlah gagal').fill('10');
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(dialog).toBeHidden();

        await expect(
            page.getByRole('row').filter({ hasText: inspectionNumber }),
        ).toContainText('Gagal');
    });

    test('subcontract order issue flow', async ({ page }) => {
        const route = '/manufacturing/subcontract-orders';
        const token = await adminToken(page, route);

        const product = await firstRowByCode<{
            id: number;
            code: string;
        }>(page, token, '/api/products', 'FG-FURN-101');
        const component = await firstRowByCode<{
            id: number;
            code: string;
            name: string;
            unit: { id: number };
        }>(page, token, '/api/products', 'RM-WOOD-101');
        const warehouse = await firstRowByCode<{
            id: number;
            name: string;
            code: string;
            branch_id: number | null;
        }>(page, token, '/api/warehouses', 'PRD');

        if (
            product === null ||
            component === null ||
            warehouse === null ||
            warehouse.branch_id === null
        ) {
            test.skip(
                true,
                'Data demo produk jadi/komponen/gudang produksi tidak lengkap untuk subkontrak.',
            );
        }

        const branchId = warehouse.branch_id;
        const supplier = await firstRow<{ id: number; name: string }>(
            page,
            token,
            `/api/suppliers?branch_id=${branchId}`,
        );

        if (supplier === null) {
            test.skip(true, 'Tidak ada pemasok pada cabang gudang produksi.');
        }

        const suffix = uniqueSuffix();
        const orderNumber = `SCO-E2E-${suffix}`;

        // Stok demo komponen sudah habis dipakai pesanan bawaan; top up lewat API
        // agar pengeluaran komponen di bawah tidak bergantung pada sisa seed.
        await postJson(page, token, '/api/stock-adjustments', {
            warehouse_id: warehouse.id,
            adjustment_date: new Date().toISOString().slice(0, 10),
            adjustment_type: 'initial_stock',
            status: 'approved',
            notes: 'Stok komponen untuk uji alur subkontrak.',
            items: [
                {
                    product_id: component.id,
                    unit_id: component.unit.id,
                    quantity_before: '0',
                    quantity_adjusted: '5',
                    unit_cost: '285000',
                    reason: 'Persiapan uji pengeluaran komponen subkontrak.',
                },
            ],
        });

        const created = await postJson(page, token, '/api/subcontract-orders', {
            order_number: orderNumber,
            supplier_id: supplier.id,
            branch_id: branchId,
            items: [
                {
                    product_id: product.id,
                    quantity_sent: '10',
                    unit_cost: '415000',
                },
            ],
        });

        const order = created.data as { ulid: string };
        expect(order.ulid, 'ULID pesanan subkontrak').toHaveLength(26);
        const released = await page.request.post(
            `/api/subcontract-orders/${order.ulid}/release`,
            { headers: bearer(token) },
        );
        await requireOk(released, 'Rilis pesanan subkontrak');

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

        const productCombobox = dialog.getByRole('combobox').nth(0);
        await selectAsyncOption(page, productCombobox, component.code);

        const warehouseCombobox = dialog.getByRole('combobox').nth(1);
        await selectAsyncOption(page, warehouseCombobox, warehouse.name);
        await dialog.getByLabel('Jumlah', { exact: true }).fill('1');
        await dialog.getByRole('button', { name: 'Simpan' }).click();
        await expect(dialog).toBeHidden();

        await expect(
            page.getByRole('row').filter({ hasText: orderNumber }),
        ).toContainText('Sedang Berjalan');

        await page
            .getByRole('row')
            .filter({ hasText: orderNumber })
            .getByRole('button', { name: 'Aksi' })
            .click();
        await page
            .getByRole('menuitem', { name: 'Terima barang jadi' })
            .click();

        const receiveDialog = page.getByRole('dialog', {
            name: 'Terima Barang Jadi',
        });
        await expect(receiveDialog).toBeVisible();

        const receiveWarehouse = receiveDialog.getByRole('combobox').first();
        await selectAsyncOption(page, receiveWarehouse, warehouse.name);
        await expect(receiveWarehouse).toContainText(warehouse.name);
        await receiveDialog.getByLabel('Biaya konversi').fill('250000');
        await receiveDialog.getByLabel('Diterima', { exact: true }).fill('10');
        const receiveResponsePromise = page.waitForResponse(
            (response) =>
                response.url().includes('/receive') &&
                response.request().method() === 'POST',
        );
        await receiveDialog.getByRole('button', { name: 'Simpan' }).click();
        const receiveResponse = await receiveResponsePromise;
        expect(receiveResponse.status()).toBe(201);
        await expect(receiveDialog).toBeHidden();

        await expect(
            page.getByRole('row').filter({ hasText: orderNumber }),
        ).toContainText('Selesai');
    });

    test('production cost variance report renders seeded demo data', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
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

        await expect(
            page.getByText('PRD-2026-0007', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('PRD-2026-0008', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('Menguntungkan', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            page.getByText('Tidak menguntungkan', { exact: true }).first(),
        ).toBeVisible();

        const clipping = await page.evaluate(() => {
            const scroller = document.querySelector<HTMLElement>(
                '[data-slot="table-container"] > div',
            );
            if (!scroller) return -1;
            const box = scroller.getBoundingClientRect();
            const cellsOutside = Array.from(
                scroller.querySelectorAll<HTMLElement>('th, td'),
            ).filter((cell) => {
                const rect = cell.getBoundingClientRect();
                return (
                    rect.width > 0 &&
                    (rect.left < box.left - 0.5 || rect.right > box.right + 0.5)
                );
            }).length;

            return scroller.scrollWidth - scroller.clientWidth + cellsOutside;
        });
        expect(clipping).toBe(0);
    });
});
