import { expect, test, type Locator, type Page } from '@playwright/test';
import {
    bearer,
    cleanupSubscriptionData,
    createPlan,
    createSubscription,
    loadFixtures,
    trackPlanCode,
    uniqueSuffix,
    type Fixtures,
    type PlanItem,
    type SubscriptionItem,
} from './subscription-fixtures';

/**
 * E2E Subscription Plans & Customer Subscriptions UI (T4A-PR3, #1104).
 *
 * Setiap test MANDIRI: fixture dibuat lewat API dengan kode/nama unik per test
 * dan tidak bergantung pada urutan atau data test lain. URL API memakai `ulid`
 * (Rule 10). Dialog di-scope dengan `{ name, exact }`; nama cabang/produk/pelanggan
 * dibaca dari API, tidak ditulis statis.
 */

async function getSubscription(
    page: Page,
    fx: Fixtures,
    ulid: string,
): Promise<SubscriptionItem> {
    const response = await page.request.get(`/api/subscriptions/${ulid}`, {
        headers: bearer(fx.token),
    });
    expect(response.ok()).toBeTruthy();
    return ((await response.json()) as { data: SubscriptionItem }).data;
}

/** Pilih opsi AsyncSelect di dalam dialog: cari dulu agar opsi pasti termuat. */
async function pickAsync(
    dialog: Locator,
    page: Page,
    comboName: string,
    optionText: string,
) {
    const combo = dialog.getByRole('combobox', {
        name: comboName,
        exact: true,
    });
    await combo.click();
    // Popover milik combobox ini; popover pilihan sebelumnya bisa masih ada di DOM saat animasi tutup.
    const popover = page
        .locator('[data-radix-popper-content-wrapper]:visible')
        .last();
    await popover.getByPlaceholder('Search...').fill(optionText);
    const option = popover
        .locator('ul[aria-busy="false"] button:visible')
        .filter({ hasText: optionText })
        .first();
    await expect(option).toBeVisible({ timeout: 10000 });
    await option.click();
    await expect(combo).toContainText(optionText);
}

async function openRowAction(
    page: Page,
    rowText: string,
    item: string,
): Promise<void> {
    const row = page.getByRole('row').filter({ hasText: rowText }).first();
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: item, exact: true }).click();
}

test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
});

// Hapus paket, langganan, faktur, dan turunannya yang dibuat test ini (juga saat test gagal)
// supaya database demo tidak tercemar data `Paket E2E ...`.
test.afterEach(() => {
    cleanupSubscriptionData();
});

test.describe('Paket Langganan', () => {
    test('tambah, ubah (tombol Perbarui + pratinjau harga), lalu hapus paket', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const suffix = uniqueSuffix();
        const code = `UI-${suffix}`;
        const name = `Paket UI ${suffix}`;
        trackPlanCode(code);

        await page.goto(`/subscriptions/plans?search=${code}`);
        await page.getByTestId('add-button').click();

        const addDialog = page.getByRole('dialog', {
            name: 'Tambah Paket Langganan',
            exact: true,
        });
        await expect(addDialog).toBeVisible();
        await addDialog.locator('input[name="code"]').fill(code);
        await addDialog.locator('input[name="name"]').fill(name);
        await pickAsync(addDialog, page, 'Produk', fx.productName);
        await addDialog.locator('input[name="price"]').fill('250000');
        await addDialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expect(addDialog).toBeHidden();

        const listed = await page.request.get(
            `/api/subscription-plans?search=${code}`,
            {
                headers: bearer(fx.token),
            },
        );
        const plan = (
            (await listed.json()) as { data: (PlanItem & { price: string })[] }
        ).data[0];
        expect(plan.name).toBe(name);
        expect(plan.price).toBe('250000.00');

        await page.goto(`/subscriptions/plans?search=${code}`);
        await openRowAction(page, code, 'Edit');
        const editDialog = page.getByRole('dialog', {
            name: 'Ubah Paket Langganan',
            exact: true,
        });
        await expect(editDialog).toBeVisible();
        await expect(editDialog.locator('input[name="name"]')).toHaveValue(
            name,
        );
        await editDialog.locator('input[name="price"]').fill('300000');

        await editDialog
            .getByRole('button', { name: 'Pratinjau harga' })
            .click();
        await expect(
            editDialog.getByTestId('plan-price-preview-result'),
        ).toBeVisible();

        await editDialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expect(editDialog).toBeHidden();

        const edited = await page.request.get(
            `/api/subscription-plans/${plan.ulid}`,
            {
                headers: bearer(fx.token),
            },
        );
        expect(
            ((await edited.json()) as { data: { price: string } }).data.price,
        ).toBe('300000.00');

        await openRowAction(page, code, 'Delete');
        const confirm = page.getByRole('alertdialog', {
            name: 'Hapus paket langganan',
            exact: true,
        });
        // Pesan terinterpolasi (bukan literal `:name` / `{name}`).
        await expect(confirm).toContainText(`Paket ${name} akan dihapus`);
        await expect(confirm).not.toContainText(':name');
        await expect(confirm).not.toContainText('{name}');
        await confirm
            .getByRole('button', { name: 'Hapus', exact: true })
            .click();
        await expect(confirm).toBeHidden();

        const gone = await page.request.get(
            `/api/subscription-plans/${plan.ulid}`,
            {
                headers: bearer(fx.token),
            },
        );
        expect(gone.status()).toBe(404);
    });

    test('Edit, Batal, lalu Edit baris yang sama tetap menampilkan nilai baris', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const plan = await createPlan(page, fx);

        await page.goto(`/subscriptions/plans?search=${plan.code}`);
        const dialog = page.getByRole('dialog', {
            name: 'Ubah Paket Langganan',
            exact: true,
        });

        await openRowAction(page, plan.code as string, 'Edit');
        await expect(dialog.locator('input[name="name"]')).toHaveValue(
            plan.name,
        );
        await dialog.locator('input[name="name"]').fill('Nama sementara');
        await dialog
            .getByRole('button', { name: 'Batal', exact: true })
            .click();
        await expect(dialog).toBeHidden();

        await openRowAction(page, plan.code as string, 'Edit');
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('input[name="name"]')).toHaveValue(
            plan.name,
        );
    });
});

test.describe('Langganan Pelanggan', () => {
    test('tambah langganan: pelanggan dikosongkan saat cabang berubah, lalu simpan draf', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const plan = await createPlan(page, fx);

        await page.goto('/subscriptions');
        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: 'Tambah Langganan',
            exact: true,
        });
        await expect(dialog).toBeVisible();

        await pickAsync(dialog, page, 'Cabang', fx.branchName);
        await pickAsync(dialog, page, 'Pelanggan', fx.customerName);
        await expect(
            dialog.getByRole('combobox', { name: 'Pelanggan', exact: true }),
        ).toContainText(fx.customerName);

        // Ganti ke cabang lain (bila ada): pelanggan wajib terkosongkan.
        const branches = await page.request.get('/api/branches?per_page=100', {
            headers: bearer(fx.token),
        });
        const other = (
            (await branches.json()) as { data: { id: number; name: string }[] }
        ).data.find((row) => row.id !== fx.branchId);
        if (other) {
            await pickAsync(dialog, page, 'Cabang', other.name);
            await expect(
                dialog.getByRole('combobox', {
                    name: 'Pelanggan',
                    exact: true,
                }),
            ).not.toContainText(fx.customerName);
            await pickAsync(dialog, page, 'Cabang', fx.branchName);
            await pickAsync(dialog, page, 'Pelanggan', fx.customerName);
        }

        await pickAsync(dialog, page, 'Paket', plan.name);
        await dialog.locator('input[name="quantity"]').fill('2');
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        await expect(dialog).toBeHidden();

        const listed = await page.request.get(
            `/api/subscriptions?plan_id=${plan.id}&per_page=5`,
            { headers: bearer(fx.token) },
        );
        const rows = (
            (await listed.json()) as {
                data: (SubscriptionItem & {
                    quantity: string;
                    customer_id: number;
                })[];
            }
        ).data;
        expect(rows).toHaveLength(1);
        expect(rows[0].status).toBe('draft');
        expect(rows[0].customer_id).toBe(fx.customerId);
        expect(Number(rows[0].quantity)).toBe(2);
    });

    test('ubah draf memakai tombol Perbarui dan hapus draf', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const plan = await createPlan(page, fx);
        const sub = await createSubscription(page, fx, plan);

        await page.goto(`/subscriptions?search=${sub.subscription_number}`);
        await openRowAction(page, sub.subscription_number, 'Edit');
        const dialog = page.getByRole('dialog', {
            name: 'Ubah Langganan',
            exact: true,
        });
        await expect(dialog).toBeVisible();
        await dialog.locator('input[name="quantity"]').fill('3');
        await dialog
            .locator('textarea[name="notes"]')
            .fill('Catatan diperbarui E2E');
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expect(dialog).toBeHidden();

        const updated = await page.request.get(
            `/api/subscriptions/${sub.ulid}`,
            {
                headers: bearer(fx.token),
            },
        );
        const json = (await updated.json()) as {
            data: { quantity: string; notes: string };
        };
        expect(Number(json.data.quantity)).toBe(3);
        expect(json.data.notes).toBe('Catatan diperbarui E2E');

        await openRowAction(page, sub.subscription_number, 'Delete');
        const confirm = page.getByRole('alertdialog', {
            name: 'Hapus langganan',
            exact: true,
        });
        await expect(confirm).toContainText(
            `Langganan draf ${sub.subscription_number} akan dihapus`,
        );
        await expect(confirm).not.toContainText(':number');
        await expect(confirm).not.toContainText('{number}');
        await confirm
            .getByRole('button', { name: 'Hapus', exact: true })
            .click();
        await expect(confirm).toBeHidden();

        const gone = await page.request.get(`/api/subscriptions/${sub.ulid}`, {
            headers: bearer(fx.token),
        });
        expect(gone.status()).toBe(404);
    });

    test('siklus hidup: aktifkan, jeda, lanjutkan, lalu batalkan', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const plan = await createPlan(page, fx);
        const sub = await createSubscription(page, fx, plan);

        await page.goto(`/subscriptions?search=${sub.subscription_number}`);

        const steps: {
            menu: string;
            dialog: string;
            confirm: string;
            status: string;
        }[] = [
            {
                menu: 'Aktifkan',
                dialog: 'Aktifkan langganan?',
                confirm: 'Aktifkan',
                status: 'active',
            },
            {
                menu: 'Jeda',
                dialog: 'Jeda langganan?',
                confirm: 'Jeda',
                status: 'paused',
            },
            {
                menu: 'Lanjutkan',
                dialog: 'Lanjutkan langganan?',
                confirm: 'Lanjutkan',
                status: 'active',
            },
            {
                menu: 'Batalkan Langganan',
                dialog: 'Batalkan langganan?',
                confirm: 'Batalkan Langganan',
                status: 'cancelled',
            },
        ];

        for (const step of steps) {
            await openRowAction(page, sub.subscription_number, step.menu);
            const confirm = page.getByRole('alertdialog', {
                name: step.dialog,
                exact: true,
            });
            await expect(confirm).toBeVisible();
            await confirm
                .getByRole('button', { name: step.confirm, exact: true })
                .click();
            await expect(confirm).toBeHidden();
            await expect
                .poll(
                    async () =>
                        (await getSubscription(page, fx, sub.ulid)).status,
                )
                .toBe(step.status);
        }
    });

    test('ganti paket menampilkan modal pratinjau prorata sebelum eksekusi', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const current = await createPlan(page, fx, { price: '100000.00' });
        const upgrade = await createPlan(page, fx, { price: '400000.00' });
        const sub = await createSubscription(page, fx, current);
        const activate = await page.request.post(
            `/api/subscriptions/${sub.ulid}/activate`,
            {
                headers: bearer(fx.token),
            },
        );
        expect(activate.ok(), await activate.text()).toBeTruthy();

        await page.goto(`/subscriptions?search=${sub.subscription_number}`);
        await openRowAction(page, sub.subscription_number, 'Ganti Paket');

        const form = page.getByRole('dialog', {
            name: 'Ganti Paket',
            exact: true,
        });
        await expect(form).toBeVisible();
        await pickAsync(form, page, 'Paket baru', upgrade.name);
        await form
            .getByRole('button', { name: 'Pratinjau Prorata', exact: true })
            .click();

        const preview = page.getByRole('dialog', {
            name: 'Pratinjau Prorata',
            exact: true,
        });
        await expect(preview).toBeVisible();
        await expect(preview.getByTestId('proration-preview')).toBeVisible();
        await expect(preview.getByTestId('proration-net')).not.toBeEmpty();

        // Kembali dari pratinjau: tidak boleh ada GET /api/subscription-plans/<id numerik> (404)
        // dan combobox tetap menampilkan paket terpilih.
        const numericPlanRequests: string[] = [];
        page.on('request', (request) => {
            if (/\/api\/subscription-plans\/\d+(\?|$)/.test(request.url())) {
                numericPlanRequests.push(request.url());
            }
        });
        await preview
            .getByRole('button', { name: 'Kembali', exact: true })
            .click();
        await expect(form).toBeVisible();
        await expect(
            form.getByRole('combobox', { name: 'Paket baru', exact: true }),
        ).toContainText(upgrade.name);
        expect(numericPlanRequests).toEqual([]);
        await form
            .getByRole('button', { name: 'Pratinjau Prorata', exact: true })
            .click();
        await expect(preview).toBeVisible();
        await expect(preview.getByTestId('proration-net')).not.toBeEmpty();

        // Sebelum konfirmasi, paket langganan belum berubah.
        expect(
            (await getSubscription(page, fx, sub.ulid)).subscription_plan_id,
        ).toBe(current.id);

        await preview
            .getByRole('button', {
                name: 'Konfirmasi Ganti Paket',
                exact: true,
            })
            .click();
        await expect(preview).toBeHidden();
        await expect
            .poll(
                async () =>
                    (await getSubscription(page, fx, sub.ulid))
                        .subscription_plan_id,
            )
            .toBe(upgrade.id);
    });

    test('drawer riwayat penagihan menampilkan catatan dan tautan faktur via pencarian nomor', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const plan = await createPlan(page, fx);
        const sub = await createSubscription(page, fx, plan);
        const activate = await page.request.post(
            `/api/subscriptions/${sub.ulid}/activate`,
            {
                headers: bearer(fx.token),
            },
        );
        expect(activate.ok(), await activate.text()).toBeTruthy();

        const run = await page.request.post(
            '/api/subscription-billing-runs/execute',
            {
                headers: bearer(fx.token),
                data: { branch_id: fx.branchId },
            },
        );
        expect(run.ok(), await run.text()).toBeTruthy();

        const records = await page.request.get(
            `/api/subscription-billing-records?customer_subscription_id=${sub.id}`,
            { headers: bearer(fx.token) },
        );
        const recordRows = (
            (await records.json()) as {
                data: { invoice: { invoice_number: string } | null }[];
            }
        ).data;
        expect(
            recordRows.length,
            'penagihan harus membuat satu catatan',
        ).toBeGreaterThan(0);
        const invoiceNumber = recordRows.find((row) => row.invoice !== null)
            ?.invoice?.invoice_number;
        expect(
            invoiceNumber,
            'penagihan harus menerbitkan faktur untuk catatan langganan',
        ).toBeTruthy();

        await page.goto(`/subscriptions?search=${sub.subscription_number}`);
        await openRowAction(page, sub.subscription_number, 'Riwayat Penagihan');

        const drawer = page.getByRole('dialog', {
            name: 'Riwayat Penagihan',
            exact: true,
        });
        await expect(drawer).toBeVisible();
        await expect(
            drawer.getByTestId('billing-record').first(),
        ).toBeVisible();

        const link = drawer.getByRole('link', {
            name: invoiceNumber as string,
            exact: true,
        });
        await expect(link).toHaveAttribute(
            'href',
            `/customer-invoices?search=${encodeURIComponent(invoiceNumber as string)}`,
        );
    });

    test('kartu mobile (390x844): menu aksi berisi Edit, Hapus, dan aksi siklus hidup', async ({
        page,
    }) => {
        const fx = await loadFixtures(page);
        const plan = await createPlan(page, fx);
        const draft = await createSubscription(page, fx, plan);
        await page.setViewportSize({ width: 390, height: 844 });

        await page.goto(`/subscriptions?search=${draft.subscription_number}`);
        const card = page
            .getByTestId('mobile-card')
            .filter({ hasText: draft.subscription_number })
            .first();
        await expect(card).toBeVisible();
        await card.getByRole('button', { name: 'Aksi' }).click();
        const menu = page.getByRole('menu');
        for (const item of [
            'Edit',
            'Delete',
            'Riwayat Penagihan',
            'Aktifkan',
            'Batalkan Langganan',
        ]) {
            await expect(
                menu.getByRole('menuitem', { name: item, exact: true }),
            ).toBeVisible();
        }
        await page.keyboard.press('Escape');

        // Paket langganan: menu aksi kartu mobile juga tidak boleh kosong.
        await page.goto(`/subscriptions/plans?search=${plan.code}`);
        const planCard = page
            .getByTestId('mobile-card')
            .filter({ hasText: plan.name })
            .first();
        await expect(planCard).toBeVisible();
        await planCard.getByRole('button', { name: 'Aksi' }).click();
        const planMenu = page.getByRole('menu');
        await expect(
            planMenu.getByRole('menuitem', { name: 'Edit', exact: true }),
        ).toBeVisible();
        await expect(
            planMenu.getByRole('menuitem', { name: 'Delete', exact: true }),
        ).toBeVisible();
    });
});
