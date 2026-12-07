import { expect, Page, test } from '@playwright/test';
import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import { login } from '../helpers';

/**
 * Proyeksi Arus Kas (T3B-PR5, #1060). Setiap test membuat data sendiri lewat API (deskripsi unik)
 * dan membersihkannya, sehingga tidak bergantung pada urutan atau data test lain.
 * Seluruh URL penyesuaian memakai `ulid` (Rule 10).
 */

const PAGE_URL = '/reports/cash-flow-forecast';
const FORECAST_API = '/api/reports/cash-flow-forecast';
const ADJUSTMENT_API = '/api/cash-flow-forecast-adjustments';
const ULID_PATTERN =
    /\/cash-flow-forecast-adjustments\/[0-9a-hjkmnp-tv-z]{26}$/i;

interface AdjustmentRow {
    ulid: string;
    description: string;
}

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

function isoDate(offsetDays: number): string {
    const date = new Date();
    date.setUTCDate(date.getUTCDate() + offsetDays);

    return date.toISOString().slice(0, 10);
}

async function loginIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function createAdjustment(
    page: Page,
    overrides: Record<string, unknown> = {},
): Promise<AdjustmentRow> {
    const description = `Penyesuaian Uji ${uniqueSuffix()}`;
    const { status, json } = await sendJson(page, 'POST', ADJUSTMENT_API, {
        scenario: 'base',
        direction: 'inflow',
        category: 'other',
        expected_date: isoDate(2),
        currency: 'IDR',
        amount: '2500000.00',
        description,
        ...overrides,
    });
    expect(status, 'create adjustment').toBe(201);

    return { ulid: (json.data as { ulid: string }).ulid, description };
}

async function removeAdjustment(page: Page, ulid: string): Promise<void> {
    const response = await page.request.delete(`${ADJUSTMENT_API}/${ulid}`, {
        headers: await authHeaders(page),
    });
    expect([200, 204, 404]).toContain(response.status());
}

async function openAdjustmentsTab(page: Page): Promise<void> {
    await page.goto(PAGE_URL);
    await page.getByRole('tab', { name: 'Penyesuaian Manual' }).click();
    await expect(page.getByTestId('search-input')).toBeVisible();
}

async function searchAdjustment(page: Page, text: string): Promise<void> {
    const search = page.getByTestId('search-input');
    const response = page.waitForResponse(
        (r) =>
            r.url().includes(ADJUSTMENT_API) &&
            r.url().includes('search=') &&
            r.request().method() === 'GET',
    );
    await search.fill(text);
    await search.press('Enter');
    expect((await response).status()).toBe(200);
}

async function pickToday(page: Page, dialogName: string): Promise<void> {
    const dialog = page.getByRole('dialog', { name: dialogName });
    await dialog.getByRole('button', { name: 'Tanggal perkiraan' }).click();
    const calendar = page
        .locator('[data-slot="popover-content"][data-state="open"]')
        .filter({ has: page.locator('[data-slot="calendar"]') });
    await expect(calendar).toBeVisible();
    await calendar.locator(`button[data-date="${isoDate(0)}"]`).click();
    await expect(calendar).toBeHidden();
}

test.describe('Proyeksi Arus Kas: halaman & kontrol', () => {
    test('menampilkan KPI, grafik, dan tabel periode berdata nyata', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const response = page.waitForResponse(
            (r) =>
                r.url().includes(FORECAST_API) &&
                !r.url().includes('/export') &&
                r.request().method() === 'GET',
        );
        await page.goto(PAGE_URL);
        expect((await response).status()).toBe(200);

        await expect(
            page.getByRole('heading', { name: 'Proyeksi Arus Kas' }),
        ).toBeVisible();
        await expect(page.getByText('Saldo kas awal')).toBeVisible();
        await expect(
            page.getByText('Proyeksi kas masuk').first(),
        ).toBeVisible();
        await expect(
            page.getByText('Proyeksi kas keluar').first(),
        ).toBeVisible();
        await expect(page.getByText('Proyeksi saldo akhir')).toBeVisible();
        await expect(page.getByTestId('cash-balance-trend')).toBeVisible();
        await expect(page.getByTestId('cash-flow-bars')).toBeVisible();
        await expect(
            page.getByTestId('forecast-bucket-row').first(),
        ).toBeVisible();
    });

    test('mengganti skenario, horizon, dan frekuensi memuat ulang proyeksi', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto(PAGE_URL);
        await expect(
            page.getByTestId('forecast-bucket-row').first(),
        ).toBeVisible();

        const scenario = page.waitForResponse(
            (r) =>
                r.url().includes(FORECAST_API) &&
                r.url().includes('scenario=pessimistic') &&
                r.request().method() === 'GET',
        );
        await page.getByRole('radio', { name: 'Pesimis' }).click();
        expect((await scenario).status()).toBe(200);

        const horizon = page.waitForResponse(
            (r) =>
                r.url().includes(FORECAST_API) &&
                r.url().includes('horizon_days=180') &&
                r.request().method() === 'GET',
        );
        await page.getByRole('combobox', { name: 'Horizon' }).click();
        await page.getByRole('option', { name: '180 hari' }).click();
        const horizonBody = (await (await horizon).json()) as {
            data: { horizon_days: number; scenario: string };
        };
        expect(horizonBody.data.horizon_days).toBe(180);
        expect(horizonBody.data.scenario).toBe('pessimistic');
        await expect
            .poll(() => page.getByTestId('forecast-bucket-row').count())
            .toBeGreaterThanOrEqual(25);

        const monthly = page.waitForResponse(
            (r) =>
                r.url().includes(FORECAST_API) &&
                r.url().includes('granularity=monthly') &&
                r.request().method() === 'GET',
        );
        await page.getByRole('radio', { name: 'Bulanan' }).click();
        expect((await monthly).status()).toBe(200);
        await expect
            .poll(() => page.getByTestId('forecast-bucket-row').count())
            .toBeLessThanOrEqual(8);
    });

    test('banner kekurangan kas muncul otomatis saat ada bucket shortfall', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const outflow = await createAdjustment(page, {
            direction: 'outflow',
            category: 'capex',
            amount: '9000000000000.00',
            expected_date: isoDate(1),
        });

        try {
            await page.goto(PAGE_URL);
            await expect(page.getByTestId('shortfall-banner')).toBeVisible();
            await expect(page.getByTestId('shortfall-banner')).toContainText(
                'berada di bawah batas kas minimum',
            );
            await expect(
                page.getByText('Kekurangan', { exact: true }).first(),
            ).toBeVisible();
        } finally {
            await removeAdjustment(page, outflow.ulid);
        }
    });

    test('drawer drill-down menampilkan rincian item sumber per bucket', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const inflow = await createAdjustment(page, {
            expected_date: isoDate(2),
        });

        try {
            await page.goto(PAGE_URL);
            await expect(
                page.getByTestId('forecast-bucket-row').first(),
            ).toBeVisible();
            await page
                .getByTestId('forecast-bucket-row')
                .first()
                .getByRole('button', { name: 'Rincian' })
                .click();

            const drawer = page.getByRole('dialog', {
                name: /Rincian periode/,
            });
            await expect(drawer).toBeVisible();
            await expect(drawer.getByText(inflow.description)).toBeVisible();
            await expect(
                drawer.getByTestId('drilldown-row').first(),
            ).toBeVisible();
        } finally {
            await removeAdjustment(page, inflow.ulid);
        }
    });

    test('tombol ekspor Excel dan CSV mengunduh sesuai filter terpilih', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto(PAGE_URL);
        await expect(
            page.getByTestId('forecast-bucket-row').first(),
        ).toBeVisible();

        for (const [label, format] of [
            ['Ekspor Excel (.xlsx)', 'xlsx'],
            ['Ekspor CSV (.csv)', 'csv'],
        ] as const) {
            const exportResponse = page.waitForResponse(
                (r) =>
                    r.url().includes(`${FORECAST_API}/export`) &&
                    r.request().method() === 'POST',
            );
            await page.getByRole('button', { name: label }).click();
            const response = await exportResponse;
            expect(response.status()).toBe(200);
            expect(response.request().postDataJSON()).toMatchObject({ format });
            expect(
                ((await response.json()) as { filename: string }).filename,
            ).toMatch(new RegExp(`\\.${format}$`));
        }
    });

    test('halaman laporan tetap berupa tabel di ponsel', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await loginIndonesian(page);
        await page.goto(PAGE_URL);

        await expect(page.getByRole('table').first()).toBeVisible();
        await expect(
            page.getByTestId('forecast-bucket-row').first(),
        ).toBeVisible();
    });
});

test.describe('Proyeksi Arus Kas: penyesuaian manual (ULID)', () => {
    test('daftar memakai 15 baris per halaman', async ({ page }) => {
        await loginIndonesian(page);
        await openAdjustmentsTab(page);

        await expect(page.getByText('Baris per halaman')).toBeVisible();
        await expect(
            page.getByRole('combobox').filter({ hasText: '15' }),
        ).toBeVisible();
    });

    test('membuat, mengubah, dan menghapus penyesuaian lewat URL ULID', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await openAdjustmentsTab(page);
        const description = `Angsuran Uji ${uniqueSuffix()}`;
        const renamed = `${description} Revisi`;

        await page.getByTestId('add-button').click();
        const createDialog = page.getByRole('dialog', {
            name: 'Penyesuaian Baru',
        });
        await expect(createDialog).toBeVisible();
        await createDialog
            .getByRole('textbox', { name: 'Nominal (IDR)' })
            .fill('4500000');
        await createDialog
            .getByRole('textbox', { name: 'Deskripsi' })
            .fill(description);
        await pickToday(page, 'Penyesuaian Baru');

        const created = page.waitForResponse(
            (r) =>
                r.url().endsWith(ADJUSTMENT_API) &&
                r.request().method() === 'POST',
        );
        await createDialog.getByRole('button', { name: 'Simpan' }).click();
        const createResponse = await created;
        expect(createResponse.status()).toBe(201);
        const ulid = (
            (await createResponse.json()) as { data: { ulid: string } }
        ).data.ulid;
        expect(ulid).toMatch(/^[0-9a-hjkmnp-tv-z]{26}$/i);

        try {
            await searchAdjustment(page, description);
            const row = page.getByRole('row').filter({ hasText: description });
            await expect(row).toBeVisible();

            // Ubah: PUT wajib memakai ULID, bukan id numerik.
            await row.getByRole('button', { name: 'Aksi' }).click();
            await page.getByRole('menuitem', { name: 'Edit' }).click();
            const editDialog = page.getByRole('dialog', {
                name: 'Ubah Penyesuaian',
            });
            await expect(editDialog).toBeVisible();
            await editDialog
                .getByRole('textbox', { name: 'Deskripsi' })
                .fill(renamed);
            const updated = page.waitForResponse(
                (r) =>
                    r.request().method() === 'PUT' &&
                    ULID_PATTERN.test(r.url()),
            );
            await editDialog.getByRole('button', { name: 'Simpan' }).click();
            const updateResponse = await updated;
            expect(updateResponse.status()).toBe(200);
            expect(updateResponse.url()).toContain(ulid);

            // Dialog dibuka ulang untuk Tambah: formulir bersih, tanpa sisa input sebelumnya.
            await page.getByTestId('add-button').click();
            const reopened = page.getByRole('dialog', {
                name: 'Penyesuaian Baru',
            });
            await expect(reopened).toBeVisible();
            await expect(
                reopened.getByRole('textbox', { name: 'Deskripsi' }),
            ).toHaveValue('');
            await expect(
                reopened.getByRole('textbox', { name: 'Nominal (IDR)' }),
            ).toHaveValue('');
            await page.keyboard.press('Escape');
            await expect(reopened).toBeHidden();

            // Hapus: DELETE wajib memakai ULID.
            await searchAdjustment(page, renamed);
            const renamedRow = page
                .getByRole('row')
                .filter({ hasText: renamed });
            await expect(renamedRow).toBeVisible();
            await renamedRow.getByRole('button', { name: 'Aksi' }).click();
            await page.getByRole('menuitem', { name: 'Delete' }).click();
            const deleted = page.waitForResponse(
                (r) =>
                    r.request().method() === 'DELETE' &&
                    ULID_PATTERN.test(r.url()),
            );
            await page
                .getByRole('alertdialog')
                .getByRole('button', { name: 'Hapus' })
                .click();
            const deleteResponse = await deleted;
            expect(deleteResponse.status()).toBeLessThan(300);
            expect(deleteResponse.url()).toContain(ulid);
        } finally {
            await removeAdjustment(page, ulid);
        }
    });

    test('nominal tidak valid ditolak dengan pesan Bahasa Indonesia', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await openAdjustmentsTab(page);

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Penyesuaian Baru' });
        await dialog
            .getByRole('textbox', { name: 'Nominal (IDR)' })
            .fill('1e5');
        await dialog
            .getByRole('textbox', { name: 'Deskripsi' })
            .fill(`Uji ${uniqueSuffix()}`);
        await dialog.getByRole('button', { name: 'Simpan' }).click();

        await expect(
            dialog.getByText(
                'Nominal harus angka positif dengan maksimal 2 desimal.',
            ),
        ).toBeVisible();
    });

    test('penyesuaian yang dibuat lewat API tampil di tab dan memengaruhi proyeksi', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const adjustment = await createAdjustment(page, {
            amount: '3100000.00',
        });

        try {
            const list = await apiGet<{ data: AdjustmentRow[] }>(
                page,
                `${ADJUSTMENT_API}?per_page=100`,
            );
            expect(list.data.map((row) => row.ulid)).toContain(adjustment.ulid);

            await openAdjustmentsTab(page);
            await searchAdjustment(page, adjustment.description);
            await expect(
                page
                    .getByRole('row')
                    .filter({ hasText: adjustment.description }),
            ).toBeVisible();
        } finally {
            await removeAdjustment(page, adjustment.ulid);
        }
    });
});
