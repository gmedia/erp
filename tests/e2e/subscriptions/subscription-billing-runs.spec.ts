import { expect, test, type Page } from '@playwright/test';
import {
    bearer,
    createPlan,
    createSubscription,
    loadFixtures,
    type Fixtures,
    type SubscriptionItem,
} from './subscription-fixtures';

/**
 * E2E Subscription Billing Runs UI & analitik MRR (T4A-PR4, #1112).
 *
 * Setiap test MANDIRI: paket + langganan dibuat lewat API dengan kode unik per test, tanpa bergantung pada urutan
 * atau data test lain. URL API memakai `ulid` (Rule 10). Dialog di-scope dengan `{ name, exact }`; nama cabang,
 * produk, dan pelanggan dibaca dari API. Angka KPI dibandingkan dengan endpoint ringkasan (BCMath di backend).
 */

const PAGE_PATH = '/subscriptions/billing-runs';
const NO_FISCAL_YEAR_DATE = '2015-01-05';

interface Summary {
    recurring: { currency: string; mrr: string; arr: string }[];
    revenue_subscribers: number;
}

interface RecordRow {
    id: number;
    ulid: string;
    status: string;
    is_failed: boolean;
    error_message: string | null;
    customer_invoice_id: number | null;
    invoice: { invoice_number: string } | null;
}

const digitsOf = (value: string) => value.replace(/\D/g, '');

async function fetchSummary(page: Page, fx: Fixtures): Promise<Summary> {
    const response = await page.request.get(
        '/api/subscription-billing-runs/summary',
        { headers: bearer(fx.token) },
    );
    expect(response.ok(), await response.text()).toBeTruthy();
    return ((await response.json()) as { data: Summary }).data;
}

async function activate(
    page: Page,
    fx: Fixtures,
    subscription: SubscriptionItem,
): Promise<void> {
    const response = await page.request.post(
        `/api/subscriptions/${subscription.ulid}/activate`,
        { headers: bearer(fx.token) },
    );
    expect(response.ok(), await response.text()).toBeTruthy();
}

async function listRecords(
    page: Page,
    fx: Fixtures,
    subscriptionId: number,
): Promise<RecordRow[]> {
    const response = await page.request.get(
        `/api/subscription-billing-records?customer_subscription_id=${subscriptionId}`,
        { headers: bearer(fx.token) },
    );
    expect(response.ok(), await response.text()).toBeTruthy();
    return ((await response.json()) as { data: RecordRow[] }).data;
}

/** Langganan aktif jatuh tempo hari ini (atau pada `startDate`) dengan harga unik. */
async function activeSubscription(
    page: Page,
    fx: Fixtures,
    price: string,
    startDate?: string,
): Promise<SubscriptionItem> {
    const plan = await createPlan(page, fx, { price });
    const subscription = await createSubscription(page, fx, plan, startDate);
    await activate(page, fx, subscription);
    return subscription;
}

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

test.describe('Penagihan Langganan', () => {
    test('kartu KPI MRR, ARR, churn, dan pelanggan aktif sesuai ringkasan backend', async ({
        page,
    }) => {
        const fx = await loadFixtures(page, PAGE_PATH);
        const before = await fetchSummary(page, fx);
        await activeSubscription(page, fx, '1234567.00');

        const after = await fetchSummary(page, fx);
        const idrBefore = before.recurring.find((r) => r.currency === 'IDR');
        const idrAfter = after.recurring.find((r) => r.currency === 'IDR');
        expect(idrAfter, 'MRR IDR harus ada').toBeTruthy();

        // MRR naik tepat sebesar harga paket bulanan (aritmetika string desimal, tanpa float).
        const delta =
            BigInt(digitsOf(idrAfter!.mrr)) -
            BigInt(digitsOf(idrBefore?.mrr ?? '0.00'));
        expect(delta).toBe(BigInt(digitsOf('1234567.00')));
        expect(after.revenue_subscribers).toBe(before.revenue_subscribers + 1);

        await page.goto(PAGE_PATH);
        await expect(
            page.getByRole('heading', {
                name: 'Penagihan Langganan',
                exact: true,
            }),
        ).toBeVisible();

        const kpis = page.getByTestId('subscription-mrr-kpis');
        await expect(kpis).toBeVisible();

        const mrrText = await page.getByTestId('kpi-mrr').innerText();
        const arrText = await page.getByTestId('kpi-arr').innerText();
        expect(digitsOf(mrrText)).toContain(
            digitsOf(idrAfter!.mrr.split('.')[0]),
        );
        expect(digitsOf(arrText)).toContain(
            digitsOf(idrAfter!.arr.split('.')[0]),
        );
        await expect(page.getByTestId('kpi-churn')).toContainText('%');
        await expect(page.getByTestId('kpi-subscribers')).toContainText(
            String(after.revenue_subscribers),
        );
    });

    test('dry-run menampilkan estimasi tanpa efek samping, lalu eksekusi membuat catatan dan faktur', async ({
        page,
    }) => {
        const fx = await loadFixtures(page, PAGE_PATH);
        const subscription = await activeSubscription(page, fx, '850000.00');

        await page.goto(PAGE_PATH);
        await page
            .getByRole('button', { name: 'Jalankan Penagihan', exact: true })
            .click();

        const dialog = page.getByRole('dialog', {
            name: 'Jalankan Penagihan Langganan',
            exact: true,
        });
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('button', {
                name: 'Jalankan Batch Penagihan',
                exact: true,
            }),
        ).toBeDisabled();

        await dialog
            .getByRole('button', { name: 'Pratinjau (Dry-Run)', exact: true })
            .click();
        const preview = dialog.getByTestId('billing-run-preview');
        await expect(preview).toBeVisible();
        await expect(
            preview
                .getByTestId('preview-item')
                .filter({ hasText: subscription.subscription_number }),
        ).toBeVisible();
        expect(
            Number(await preview.getByTestId('preview-count').innerText()),
        ).toBeGreaterThanOrEqual(1);
        expect(
            digitsOf(await preview.getByTestId('preview-net').innerText()),
        ).not.toBe('');

        // Dry-run tidak menulis apa pun.
        expect(await listRecords(page, fx, subscription.id)).toHaveLength(0);

        await dialog
            .getByRole('button', {
                name: 'Jalankan Batch Penagihan',
                exact: true,
            })
            .click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Jalankan batch penagihan?',
            exact: true,
        });
        await expect(confirm).toBeVisible();
        await Promise.all([
            page.waitForResponse(
                (response) =>
                    response
                        .url()
                        .includes('/subscription-billing-runs/execute') &&
                    response.request().method() === 'POST',
            ),
            confirm
                .getByRole('button', { name: 'Ya, Jalankan', exact: true })
                .click(),
        ]);
        await expect(dialog).toBeHidden();

        const records = await listRecords(page, fx, subscription.id);
        expect(records).toHaveLength(1);
        expect(records[0].customer_invoice_id).not.toBeNull();
        expect(records[0].is_failed).toBe(false);

        // Eksekusi ulang tidak menggandakan catatan (idempoten per periode).
        const rerun = await page.request.post(
            '/api/subscription-billing-runs/execute',
            { headers: bearer(fx.token), data: {} },
        );
        expect(rerun.ok(), await rerun.text()).toBeTruthy();
        expect(await listRecords(page, fx, subscription.id)).toHaveLength(1);

        // Tabel riwayat: tautan faktur memakai pencarian nomor (bukan id).
        const invoiceNumber = records[0].invoice?.invoice_number as string;
        expect(invoiceNumber).toBeTruthy();
        await page.goto(
            `${PAGE_PATH}?search=${subscription.subscription_number}`,
        );
        const row = page
            .getByRole('row')
            .filter({ hasText: subscription.subscription_number });
        await expect(row).toBeVisible();
        const link = row.getByRole('link', { name: invoiceNumber });
        await expect(link).toBeVisible();
        const href = (await link.getAttribute('href')) ?? '';
        expect(href).toBe(
            `/customer-invoices?search=${encodeURIComponent(invoiceNumber)}`,
        );
    });

    test('catatan gagal tampil berstatus Gagal dan aksi coba ulang memanggil endpoint retry berbasis ULID', async ({
        page,
    }) => {
        const fx = await loadFixtures(page, PAGE_PATH);
        // Tanggal tagih tanpa tahun fiskal terbuka: penagihan gagal dan tercatat untuk dicoba ulang.
        const subscription = await activeSubscription(
            page,
            fx,
            '640000.00',
            NO_FISCAL_YEAR_DATE,
        );

        const run = await page.request.post(
            '/api/subscription-billing-runs/execute',
            { headers: bearer(fx.token), data: {} },
        );
        expect(run.ok(), await run.text()).toBeTruthy();

        const records = await listRecords(page, fx, subscription.id);
        expect(records).toHaveLength(1);
        const failed = records[0];
        expect(failed.is_failed).toBe(true);
        expect(failed.error_message).toBeTruthy();

        const filtered = await page.request.get(
            `/api/subscription-billing-records?status=failed&customer_subscription_id=${subscription.id}`,
            { headers: bearer(fx.token) },
        );
        expect(
            ((await filtered.json()) as { data: RecordRow[] }).data,
        ).toHaveLength(1);

        await page.goto(
            `${PAGE_PATH}?search=${subscription.subscription_number}`,
        );
        const row = page
            .getByRole('row')
            .filter({ hasText: subscription.subscription_number });
        await expect(row).toBeVisible();
        await expect(row.getByText('Gagal', { exact: true })).toBeVisible();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page
            .getByRole('menuitem', {
                name: 'Coba Ulang Catatan Gagal',
                exact: true,
            })
            .click();

        const confirm = page.getByRole('alertdialog', {
            name: 'Coba ulang catatan penagihan ini?',
            exact: true,
        });
        await expect(confirm).toBeVisible();

        const [retryResponse] = await Promise.all([
            page.waitForResponse(
                (response) =>
                    response.request().method() === 'POST' &&
                    response
                        .url()
                        .includes(
                            `/subscription-billing-records/${failed.ulid}/retry`,
                        ),
            ),
            confirm
                .getByRole('button', {
                    name: 'Coba Ulang Catatan Gagal',
                    exact: true,
                })
                .click(),
        ]);

        // Penyebab (tahun fiskal) belum diperbaiki: coba ulang ditolak, catatan tetap Gagal dan tidak ada faktur.
        expect(retryResponse.status()).toBe(422);
        await confirm
            .getByRole('button', { name: 'Batal', exact: true })
            .click();
        await expect(confirm).toBeHidden();

        const after = await listRecords(page, fx, subscription.id);
        expect(after).toHaveLength(1);
        expect(after[0].is_failed).toBe(true);
        expect(after[0].customer_invoice_id).toBeNull();
    });
});
