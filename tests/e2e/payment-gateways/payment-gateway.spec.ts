import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import {
    login,
    reloadAndWaitForApi,
    searchAndWaitForApi,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T5B-PG-PR7 (#1223): UI Pengaturan Payment Gateway dan dialog bayar faktur (VA/QRIS lokal).
 *
 * Setiap test MANDIRI: konfigurasi, faktur, dan instruksi pembayaran disiapkan sendiri lewat API
 * (ULID) atau artisan, dengan label/nomor unik. UI berbahasa Indonesia; tidak ada nama perusahaan
 * atau cabang statis dan tidak ada ketergantungan urutan antar-test.
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;

interface GatewayConfig {
    id: number;
    ulid: string;
    driver: string;
    display_label: string;
}

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toUpperCase();
}

async function openId(page: Page, path: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(path);
    await page.waitForLoadState('networkidle');
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

async function listConfigs(page: Page): Promise<GatewayConfig[]> {
    const response = await apiGet<{ data: GatewayConfig[] }>(
        page,
        '/api/payment-gateway-configs?per_page=100',
    );

    return response.data ?? [];
}

async function deleteConfig(page: Page, ulid: string): Promise<void> {
    const response = await page.request.fetch(
        `/api/payment-gateway-configs/${ulid}`,
        { method: 'DELETE', headers: await authHeaders(page) },
    );

    expect([204, 404]).toContain(response.status());
}

/**
 * Faktur IDR berstatus `sent` dengan sisa tagihan > 0.
 */
async function createSentInvoice(page: Page): Promise<{
    id: number;
    number: string;
    amountDue: string;
    branchId: number;
}> {
    const branches = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/branches?per_page=1',
    );
    const customers = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/customers?per_page=1',
    );
    const fiscalYears = await apiGet<{ data: Array<{ id: number }> }>(
        page,
        '/api/fiscal-years?per_page=1',
    );
    const accounts = await apiGet<{
        data: Array<{ id: number; code: string }>;
    }>(page, '/api/accounts?per_page=100');

    const branchId = Number(branches.data[0]?.id);
    const customerId = Number(customers.data[0]?.id);
    const fiscalYearId = Number(fiscalYears.data[0]?.id);
    const accountId = Number(
        accounts.data.find((row) => row.code === '11110')?.id,
    );

    const today = new Date();
    const iso = (date: Date) => date.toISOString().slice(0, 10);
    const due = new Date(today.getTime() + 30 * 24 * 60 * 60 * 1000);

    const created = await sendJson(page, 'POST', '/api/customer-invoices', {
        customer_id: customerId,
        branch_id: branchId,
        fiscal_year_id: fiscalYearId,
        invoice_date: iso(today),
        due_date: iso(due),
        currency: 'IDR',
        status: 'sent',
        items: [
            {
                account_id: accountId,
                description: 'Jasa implementasi modul pembayaran',
                quantity: 1,
                unit_price: 250000,
                discount_percent: 0,
                tax_percent: 0,
            },
        ],
    });
    expect(created.status, JSON.stringify(created.json)).toBe(201);

    const invoice = created.json.data as {
        id: number;
        invoice_number: string;
        amount_due: string;
    };

    return {
        id: Number(invoice.id),
        number: String(invoice.invoice_number),
        amountDue: String(invoice.amount_due),
        branchId,
    };
}

test.describe('Pengaturan payment gateway', () => {
    test('membuat, mengaktifkan, mengubah, dan menghapus konfigurasi dari UI', async ({
        page,
    }) => {
        await openId(page, '/admin/payment-gateways');

        // Driver unik per perusahaan: lepas konfigurasi Xendit hasil seed agar bisa dibuat ulang dari UI.
        const seeded = (await listConfigs(page)).find(
            (config) => config.driver === 'xendit',
        );
        if (seeded) {
            await deleteConfig(page, seeded.ulid);
        }

        const label = `Gerbang QRIS E2E ${suffix()}`;

        await page.getByRole('button', { name: 'Tambah' }).click();
        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Penyedia' }).click();
        await page.getByRole('option', { name: 'XENDIT' }).click();
        await dialog.getByLabel('Label tampilan').fill(label);
        await dialog
            .getByLabel('Kunci rahasia')
            .fill('xnd_e2e_secret_key_0123456789');
        await dialog
            .getByLabel('Secret webhook / token callback')
            .fill('rahasia-webhook-e2e-0123456789');

        await dialog.getByRole('checkbox', { name: 'BCA' }).click();
        await dialog.getByRole('checkbox', { name: 'QRIS' }).click();

        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Akun kliring' }),
            '11130',
        );
        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Akun bank penyelesaian' }),
            '11110',
        );
        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Akun beban biaya merchant' }),
            '52210',
        );

        const created = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/payment-gateway-configs') &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Simpan Gateway' }).click();
        const createdResponse = await created;
        expect(createdResponse.status()).toBe(201);
        const createdBody = (await createdResponse.json()) as {
            data: GatewayConfig;
        };
        expect(createdBody.data.ulid).toMatch(ULID);

        const row = page.locator('tbody tr', { hasText: label }).first();
        await expect(row).toBeVisible({ timeout: 15000 });
        await expect(row).toContainText('Tidak aktif');

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Aktifkan' }).click();
        await expect(row).toContainText('Aktif', { timeout: 15000 });

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Edit' }).click();
        const editDialog = page.getByRole('dialog');
        const webhookUrl = editDialog.getByTestId(
            'payment-gateway-webhook-url',
        );
        await expect(webhookUrl).toHaveValue(
            new RegExp(
                `/api/webhooks/payment-gateways/xendit/${createdBody.data.ulid}$`,
            ),
        );
        await editDialog.getByRole('button', { name: 'Batal' }).click();
        await expect(editDialog).toBeHidden();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Delete' }).click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toContainText(label);
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expect(row).toBeHidden({ timeout: 15000 });

        expect(
            (await listConfigs(page)).some(
                (c) => c.ulid === createdBody.data.ulid,
            ),
        ).toBe(false);
    });
});

test.describe('Dialog bayar faktur', () => {
    test('menampilkan QRIS lokal lalu webhook bertanda tangan menandai faktur lunas', async ({
        page,
    }) => {
        await openId(page, '/customer-invoices');

        // Konfigurasi Duitku hasil seed dipakai ulang dengan kredensial uji yang diketahui test.
        const seeded = (await listConfigs(page)).find(
            (config) => config.driver === 'duitku',
        );
        expect(
            seeded,
            'Seeder demo harus menyiapkan konfigurasi Duitku',
        ).toBeTruthy();

        const merchantCode = 'D9E2E001';
        const apiKey = 'kunci-api-e2e-0123456789';
        const webhookSecret = 'rahasia-webhook-duitku-e2e';

        const updated = await sendJson(
            page,
            'PUT',
            `/api/payment-gateway-configs/${seeded!.ulid}`,
            {
                is_active: true,
                credentials: { merchant_code: merchantCode, api_key: apiKey },
                webhook_secret: webhookSecret,
            },
        );
        expect(updated.status, JSON.stringify(updated.json)).toBe(200);

        try {
            const invoice = await createSentInvoice(page);
            const merchantReference = `PI-E2E-${suffix()}`;

            runTinker(
                `$inv = App\\Models\\CustomerInvoice::query()->findOrFail(${invoice.id});` +
                    `$cfg = App\\Models\\PaymentGatewayConfig::query()->where('ulid', '${seeded!.ulid}')->firstOrFail();` +
                    `App\\Models\\PaymentIntent::query()->create([` +
                    `'company_id' => $inv->company_id,` +
                    `'branch_id' => $inv->branch_id,` +
                    `'payment_gateway_config_id' => $cfg->id,` +
                    `'customer_id' => $inv->customer_id,` +
                    `'customer_invoice_id' => $inv->id,` +
                    `'merchant_reference' => '${merchantReference}',` +
                    `'provider_intent_id' => 'DUITKU-E2E-1',` +
                    `'idempotency_key' => 'e2e:${merchantReference}',` +
                    `'channel_category' => 'qris',` +
                    `'channel_code' => 'qris',` +
                    `'requested_amount' => '${invoice.amountDue}',` +
                    `'presentation_payload' => ['qr_string' => '00020101021226670016COM.NOBUBANK.WWW01189360050300000102031E2EQRIS5204599953033605802ID5910PERUSAHAAN6007JAKARTA6304ABCD'],` +
                    `'status' => 'awaiting_payment',` +
                    `'expires_at' => now()->addDay(),` +
                    `]);`,
            );

            await reloadAndWaitForApi(page, '/api/customer-invoices');
            await searchAndWaitForApi(
                page,
                page.getByPlaceholder(
                    'Cari no. faktur, pelanggan, atau catatan...',
                ),
                invoice.number,
                '/api/customer-invoices',
            );

            const row = page
                .locator('tbody tr', { hasText: invoice.number })
                .first();
            await expect(row).toBeVisible({ timeout: 15000 });

            await row.getByRole('button', { name: 'Aksi' }).click();
            await page.getByRole('menuitem', { name: 'Bayar online' }).click();

            const dialog = page.getByTestId('pay-invoice-dialog');
            await expect(dialog).toBeVisible();
            const qris = dialog.locator('svg[data-testid="pay-invoice-qris"]');
            await expect(qris).toBeVisible({ timeout: 15000 });
            // QRIS dirender sebagai SVG inline: tidak ada <img> yang memanggil URL eksternal.
            await expect(dialog.locator('img')).toHaveCount(0);

            const signature = createHash('md5')
                .update(
                    merchantCode +
                        invoice.amountDue +
                        merchantReference +
                        webhookSecret,
                )
                .digest('hex');

            const webhook = await page.request.post(
                `/api/webhooks/payment-gateways/duitku/${seeded!.ulid}`,
                {
                    data: {
                        merchantCode,
                        amount: invoice.amountDue,
                        merchantOrderId: merchantReference,
                        signature,
                        resultCode: '00',
                        reference: 'DUITKU-E2E-1',
                        fee: '0.00',
                    },
                },
            );
            expect(webhook.status()).toBe(200);

            const invoiceAfter = await apiGet<{ data: { status: string } }>(
                page,
                `/api/customer-invoices/${invoice.id}`,
            );
            expect(invoiceAfter.data.status).toBe('paid');

            await dialog.getByRole('button', { name: 'Tutup' }).click();
            await reloadAndWaitForApi(page, '/api/customer-invoices');
            await searchAndWaitForApi(
                page,
                page.getByPlaceholder(
                    'Cari no. faktur, pelanggan, atau catatan...',
                ),
                invoice.number,
                '/api/customer-invoices',
            );

            const paidRow = page
                .locator('tbody tr', { hasText: invoice.number })
                .first();
            await expect(paidRow).toContainText('Dibayar', {
                timeout: 15000,
            });
        } finally {
            // Kembalikan konfigurasi seed ke nonaktif agar test lain tidak memakai
            // konektor aktif dengan kredensial uji.
            await sendJson(
                page,
                'PUT',
                `/api/payment-gateway-configs/${seeded!.ulid}`,
                { is_active: false },
            );
        }
    });
});
