import { expect, type Locator, type Page, test } from '@playwright/test';
import { DEFAULT_E2E_PASSWORD, E2E_DELEGATE_EMAIL } from '../helpers';

/**
 * E2E Transaksi Antar Perusahaan & Aturan Eliminasi (T4D-PR7, #1102).
 *
 * Setiap test MANDIRI: membuat perusahaan kedua unik lewat API, lalu membersihkannya di `finally`
 * (hapus draf + perusahaan; bila sudah ada jurnal cermin, FK `restrictOnDelete` menahan penghapusan
 * sehingga perusahaan dinonaktifkan). Rute API entitas ber-ULID memakai `ulid` (Rule 10); tautan
 * jurnal cermin memakai `/journal-entries?search=<nomor jurnal>`. Dialog di-scope dengan `{ name }`.
 */

const TOKEN_KEY = 'api_token';
/** Tahun fiskal 2026 terbuka pada data seed; tanggal tetap agar tidak bergantung jam CI. */
const TX_DATE_ISO = '2026-06-15';
const TX_DATE_TYPED = '15/06/2026';
const REVERSAL_DATE_ISO = '2026-06-20';
const REVERSAL_DATE_TYPED = '20/06/2026';

interface ApiCompany {
    id: number;
    ulid: string;
    code: string;
    name: string;
    is_default: boolean;
}

interface ApiTransaction {
    id: number;
    ulid: string;
    transaction_number: string;
    status: string;
    source_journal_entry: { entry_number: string } | null;
    target_journal_entry: { entry_number: string } | null;
}

interface World {
    token: string;
    idrId: number;
    defaultCompany: ApiCompany;
    second: ApiCompany;
    txUlids: string[];
}

function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

async function adminToken(page: Page): Promise<string> {
    await page.goto('/accounting/intercompany');
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

async function loginAsManager(page: Page): Promise<string> {
    const response = await page.request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: {
            email: E2E_DELEGATE_EMAIL,
            password: DEFAULT_E2E_PASSWORD,
            device_name: 'playwright-intercompany',
        },
    });
    expect(response.ok(), await response.text()).toBeTruthy();
    const body = (await response.json()) as { token?: string };
    expect(body.token).toBeTruthy();
    return body.token as string;
}

async function createWorld(page: Page): Promise<World> {
    const token = await adminToken(page);

    const currencies = await page.request.get(
        '/api/currencies?search=IDR&per_page=5',
        {
            headers: bearer(token),
        },
    );
    expect(currencies.ok()).toBeTruthy();
    const idr = (
        (await currencies.json()) as {
            data: Array<{ id: number; code: string }>;
        }
    ).data.find((row) => row.code === 'IDR');
    expect(idr, 'mata uang IDR harus ada').toBeTruthy();

    const companies = await page.request.get('/api/companies?per_page=100', {
        headers: bearer(token),
    });
    expect(companies.ok()).toBeTruthy();
    const defaultCompany = (
        (await companies.json()) as { data: ApiCompany[] }
    ).data.find((row) => row.is_default);
    expect(defaultCompany, 'perusahaan default harus ada').toBeTruthy();

    const suffix = uniqueSuffix();
    const created = await page.request.post('/api/companies', {
        headers: bearer(token),
        data: {
            code: `IC-${suffix}`,
            name: `Anak Usaha ${suffix}`,
            base_currency_id: idr?.id,
            is_active: true,
        },
    });
    expect(created.status(), await created.text()).toBe(201);
    const second = ((await created.json()) as { data: ApiCompany }).data;

    return {
        token,
        idrId: idr?.id as number,
        defaultCompany: defaultCompany as ApiCompany,
        second,
        txUlids: [],
    };
}

async function createDraft(
    page: Page,
    world: World,
    amount = '1500000.00',
): Promise<ApiTransaction> {
    const response = await page.request.post('/api/intercompany-transactions', {
        headers: bearer(world.token),
        data: {
            source_company_id: world.defaultCompany.id,
            target_company_id: world.second.id,
            transaction_type: 'sale',
            transaction_date: TX_DATE_ISO,
            currency_id: world.idrId,
            amount,
            reference: `E2E-${world.second.code}`,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    const tx = ((await response.json()) as { data: ApiTransaction }).data;
    world.txUlids.push(tx.ulid);
    return tx;
}

async function advance(
    page: Page,
    token: string,
    tx: ApiTransaction,
    action: 'submit' | 'approve' | 'post',
): Promise<ApiTransaction> {
    const response = await page.request.post(
        `/api/intercompany-transactions/${tx.ulid}/${action}`,
        {
            headers: bearer(token),
            data: {},
        },
    );
    expect(response.status(), await response.text()).toBeLessThan(300);
    return ((await response.json()) as { data: ApiTransaction }).data;
}

/** draf -> diajukan (admin) -> disetujui (manajer, SoD) -> terposting (admin). */
async function createPosted(page: Page, world: World): Promise<ApiTransaction> {
    const draft = await createDraft(page, world);
    await advance(page, world.token, draft, 'submit');
    await advance(page, await loginAsManager(page), draft, 'approve');
    return advance(page, world.token, draft, 'post');
}

async function cleanupWorld(
    page: Page,
    world: World | undefined,
): Promise<void> {
    if (!world) {
        return;
    }
    for (const ulid of world.txUlids) {
        await page.request.delete(`/api/intercompany-transactions/${ulid}`, {
            headers: bearer(world.token),
        });
    }
    const removed = await page.request.delete(
        `/api/companies/${world.second.ulid}`,
        {
            headers: bearer(world.token),
        },
    );
    if (removed.status() !== 204) {
        // Jurnal cermin terposting menahan penghapusan (restrictOnDelete): nonaktifkan agar tidak muncul sebagai pilihan.
        const deactivated = await page.request.put(
            `/api/companies/${world.second.ulid}`,
            {
                headers: bearer(world.token),
                data: { is_active: false },
            },
        );
        expect(deactivated.ok(), await deactivated.text()).toBeTruthy();
    }
}

async function openPage(page: Page): Promise<void> {
    await page.goto('/accounting/intercompany');
    await expect(
        page.getByRole('tab', { name: 'Transaksi', exact: true }),
    ).toBeVisible();
}

async function searchRow(page: Page, number: string): Promise<Locator> {
    const search = page
        .getByPlaceholder('Cari nomor transaksi atau referensi...')
        .first();
    await search.fill(number);
    const row = page.getByRole('row').filter({ hasText: number });
    await expect(row).toBeVisible();
    return row;
}

async function rowAction(
    row: Locator,
    page: Page,
    item: string,
): Promise<void> {
    await row.getByRole('button', { name: 'Aksi' }).click();
    await page.getByRole('menuitem', { name: item, exact: true }).click();
}

async function pickAsync(
    page: Page,
    dialog: Locator,
    label: string,
    search: string,
    optionText: RegExp,
): Promise<void> {
    await dialog.getByRole('combobox', { name: label, exact: true }).click();
    await page
        .locator('input[placeholder="Search..."]:visible')
        .last()
        .fill(search);
    const option = page
        .locator('ul[aria-busy] button:visible')
        .filter({ hasText: optionText })
        .first();
    await expect(option).toBeVisible();
    await option.click();
}

test.describe('Transaksi Antar Perusahaan', () => {
    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
    });

    test('buat lewat dialog, ajukan, dan persetujuan sendiri ditolak SoD', async ({
        page,
    }) => {
        let world: World | undefined;
        try {
            world = await createWorld(page);
            await openPage(page);

            await page.getByTestId('add-button').click();
            const dialog = page.getByRole('dialog', {
                name: 'Transaksi Antar Perusahaan Baru',
            });
            await expect(dialog).toBeVisible();

            await pickAsync(
                page,
                dialog,
                'Perusahaan sumber',
                world.defaultCompany.name,
                new RegExp(world.defaultCompany.name),
            );
            await pickAsync(
                page,
                dialog,
                'Perusahaan target',
                world.second.name,
                new RegExp(world.second.name),
            );
            await pickAsync(page, dialog, 'Mata uang', 'IDR', /IDR/);
            await dialog
                .getByRole('textbox', { name: 'Tanggal', exact: true })
                .fill(TX_DATE_TYPED);
            await dialog
                .getByRole('textbox', { name: 'Tanggal', exact: true })
                .press('Tab');
            await dialog.getByLabel('Nominal', { exact: true }).fill('2500000');

            const created = page.waitForResponse(
                (response) =>
                    response.url().endsWith('/api/intercompany-transactions') &&
                    response.request().method() === 'POST',
            );
            await dialog
                .getByRole('button', { name: 'Tambah', exact: true })
                .click();
            const createdResponse = await created;
            expect(createdResponse.status()).toBe(201);
            const tx = (
                (await createdResponse.json()) as { data: ApiTransaction }
            ).data;
            world.txUlids.push(tx.ulid);
            await expect(dialog).toBeHidden();

            const row = await searchRow(page, tx.transaction_number);
            await expect(row).toContainText(world.defaultCompany.name);
            await expect(row).toContainText(world.second.name);
            await expect(row).toContainText('Draf');

            await rowAction(row, page, 'Ajukan');
            const submit = page.getByRole('alertdialog', {
                name: 'Ajukan transaksi',
            });
            await submit
                .getByRole('button', { name: 'Ajukan', exact: true })
                .click();
            await expect(submit).toBeHidden();
            await expect(row).toContainText('Menunggu Persetujuan');

            // SoD: pengaju tidak boleh menyetujui dokumennya sendiri; umpan balik server tampil di toast.
            await rowAction(row, page, 'Setujui');
            const approve = page.getByRole('alertdialog', {
                name: 'Setujui transaksi',
            });
            await approve
                .getByRole('button', { name: 'Setujui', exact: true })
                .click();
            await expect(
                page.getByText(
                    /tidak dapat menyetujui dokumen yang Anda ajukan sendiri/,
                ),
            ).toBeVisible();
            await approve.getByRole('button', { name: 'Batal' }).click();
            await expect(row).toContainText('Menunggu Persetujuan');
        } finally {
            await cleanupWorld(page, world);
        }
    });

    test('posting jurnal cermin, tautan jurnal, dan rekonsiliasi cocok', async ({
        page,
    }) => {
        let world: World | undefined;
        try {
            world = await createWorld(page);
            const draft = await createDraft(page, world);
            await advance(page, world.token, draft, 'submit');
            await advance(page, await loginAsManager(page), draft, 'approve');

            await openPage(page);
            const row = await searchRow(page, draft.transaction_number);
            await expect(row).toContainText('Disetujui');

            await rowAction(row, page, 'Posting Jurnal Cermin');
            const confirm = page.getByRole('alertdialog', {
                name: 'Posting jurnal cermin',
            });
            await confirm
                .getByRole('button', {
                    name: 'Posting Jurnal Cermin',
                    exact: true,
                })
                .click();
            await expect(confirm).toBeHidden();
            await expect(row).toContainText('Terposting');

            const sourceLink = row.getByTestId(
                'intercompany-source-journal-link',
            );
            const targetLink = row.getByTestId(
                'intercompany-target-journal-link',
            );
            await expect(sourceLink).toBeVisible();
            await expect(targetLink).toBeVisible();
            // Belum dibalik: tidak ada jurnal pembalik.
            await expect(
                row.getByTestId('intercompany-source-reversal-journal-link'),
            ).toHaveCount(0);
            const sourceNumber = (await sourceLink.innerText()).trim();
            const targetNumber = (await targetLink.innerText()).trim();
            expect(sourceNumber).not.toBe(targetNumber);
            await expect(sourceLink).toHaveAttribute(
                'href',
                `/journal-entries?search=${encodeURIComponent(sourceNumber)}`,
            );
            await expect(targetLink).toHaveAttribute(
                'href',
                `/journal-entries?search=${encodeURIComponent(targetNumber)}`,
            );

            await sourceLink.click();
            await expect(page).toHaveURL(
                new RegExp(
                    `/journal-entries\\?search=${encodeURIComponent(sourceNumber)}`,
                ),
            );

            await openPage(page);
            await page.getByRole('tab', { name: 'Rekonsiliasi' }).click();
            const pair = page
                .getByTestId('reconciliation-pair')
                .filter({ hasText: world.second.name });
            await expect(pair).toBeVisible();
            // Pesan terinterpolasi `{count}`: tidak boleh tersisa placeholder mentah.
            await expect(pair).toContainText('1 transaksi');
            await expect(pair).not.toContainText('{count}');
            await expect(pair).toContainText('11900 vs 21900');
            await expect(pair).toContainText('41950 vs 51950');
            await expect(
                pair.getByText('Cocok', { exact: true }).first(),
            ).toBeVisible();
            await expect(pair.getByText('Tidak Cocok')).toHaveCount(0);
        } finally {
            await cleanupWorld(page, world);
        }
    });

    test('balik transaksi terposting dengan tanggal dan alasan', async ({
        page,
    }) => {
        let world: World | undefined;
        try {
            world = await createWorld(page);
            const posted = await createPosted(page, world);

            await openPage(page);
            const row = await searchRow(page, posted.transaction_number);
            await expect(row).toContainText('Terposting');

            await rowAction(row, page, 'Balik');
            const dialog = page.getByRole('dialog', {
                name: 'Balik transaksi antar perusahaan',
            });
            await expect(dialog).toBeVisible();
            await dialog
                .getByRole('textbox', {
                    name: 'Tanggal pembalikan',
                    exact: true,
                })
                .fill(REVERSAL_DATE_TYPED);
            await dialog
                .getByRole('textbox', {
                    name: 'Tanggal pembalikan',
                    exact: true,
                })
                .press('Tab');
            await dialog
                .getByLabel('Alasan', { exact: true })
                .fill('Koreksi nominal E2E');

            const reversed = page.waitForResponse(
                (response) =>
                    response
                        .url()
                        .includes(
                            `/api/intercompany-transactions/${posted.ulid}/reverse`,
                        ) && response.request().method() === 'POST',
            );
            await dialog
                .getByRole('button', { name: 'Balik', exact: true })
                .click();
            const response = await reversed;
            expect(response.status(), await response.text()).toBe(200);
            expect(response.request().postDataJSON()).toMatchObject({
                reversal_date: REVERSAL_DATE_ISO,
                reason: 'Koreksi nominal E2E',
            });
            await expect(dialog).toBeHidden();
            await expect(row).toContainText('Dibalik');

            // Jurnal pembalik (sumber + target) tampil sebagai tautan pencarian jurnal.
            const sourceReversal = row.getByTestId(
                'intercompany-source-reversal-journal-link',
            );
            const targetReversal = row.getByTestId(
                'intercompany-target-reversal-journal-link',
            );
            await expect(sourceReversal).toBeVisible();
            await expect(targetReversal).toBeVisible();
            const sourceReversalNumber = (
                await sourceReversal.innerText()
            ).trim();
            const targetReversalNumber = (
                await targetReversal.innerText()
            ).trim();
            expect(sourceReversalNumber).not.toBe('');
            expect(sourceReversalNumber).not.toBe(targetReversalNumber);
            await expect(sourceReversal).toHaveAttribute(
                'href',
                `/journal-entries?search=${encodeURIComponent(sourceReversalNumber)}`,
            );
            await expect(targetReversal).toHaveAttribute(
                'href',
                `/journal-entries?search=${encodeURIComponent(targetReversalNumber)}`,
            );
        } finally {
            await cleanupWorld(page, world);
        }
    });

    test('aturan eliminasi: tambah, ubah, dan hapus', async ({ page }) => {
        const suffix = Math.floor(10000 + Math.random() * 89999);
        const name = `Eliminasi E2E ${uniqueSuffix()}`;
        const token = await adminToken(page);
        try {
            await openPage(page);
            await page.getByRole('tab', { name: 'Aturan Eliminasi' }).click();

            await page.getByTestId('add-button').click();
            const dialog = page.getByRole('dialog', {
                name: 'Aturan Eliminasi Baru',
            });
            await expect(dialog).toBeVisible();
            await dialog.getByLabel('Nama', { exact: true }).fill(name);
            await dialog
                .getByLabel('Akun sumber', { exact: true })
                .fill(`1${suffix}`);
            await dialog
                .getByLabel('Akun target', { exact: true })
                .fill(`2${suffix}`);
            await dialog
                .getByLabel('Catatan', { exact: true })
                .fill('Dibuat oleh E2E');
            await dialog
                .getByRole('button', { name: 'Tambah', exact: true })
                .click();
            await expect(dialog).toBeHidden();

            await page
                .getByPlaceholder('Cari nama aturan atau kode akun...')
                .first()
                .fill(name);
            const row = page.getByRole('row').filter({ hasText: name });
            await expect(row).toBeVisible();
            await expect(row).toContainText(`1${suffix}`);
            await expect(row).toContainText('Aktif');

            await row.getByRole('button', { name: 'Aksi' }).click();
            await page
                .getByRole('menuitem', { name: 'Edit', exact: true })
                .click();
            const edit = page.getByRole('dialog', {
                name: 'Ubah Aturan Eliminasi',
            });
            await expect(edit.getByLabel('Nama', { exact: true })).toHaveValue(
                name,
            );
            await edit
                .getByLabel('Catatan', { exact: true })
                .fill('Diperbarui oleh E2E');
            await edit
                .getByRole('button', { name: 'Perbarui', exact: true })
                .click();
            await expect(edit).toBeHidden();
            await expect(row).toContainText('Diperbarui oleh E2E');

            await row.getByRole('button', { name: 'Aksi' }).click();
            await page
                .getByRole('menuitem', { name: 'Delete', exact: true })
                .click();
            const confirm = page.getByRole('alertdialog', {
                name: 'Hapus aturan eliminasi',
            });
            await confirm
                .getByRole('button', { name: 'Hapus', exact: true })
                .click();
            await expect(
                page.getByRole('row').filter({ hasText: name }),
            ).toHaveCount(0);
        } finally {
            // Bersihkan aturan yang mungkin tertinggal bila test gagal sebelum langkah hapus.
            const leftovers = await page.request.get(
                `/api/intercompany-elimination-rules?search=${encodeURIComponent(name)}&per_page=50`,
                { headers: bearer(token) },
            );
            if (leftovers.ok()) {
                const rows = (
                    (await leftovers.json()) as {
                        data: Array<{ ulid: string; name: string }>;
                    }
                ).data;
                for (const rule of rows.filter((r) => r.name === name)) {
                    await page.request.delete(
                        `/api/intercompany-elimination-rules/${rule.ulid}`,
                        { headers: bearer(token) },
                    );
                }
            }
        }
    });

    test('paritas bahasa Indonesia: judul, KPI, dan tab tanpa teks Inggris', async ({
        page,
    }) => {
        await adminToken(page);
        await openPage(page);

        await expect(
            page.getByRole('heading', {
                name: 'Antar Perusahaan',
                exact: true,
            }),
        ).toBeVisible();
        const kpis = page.getByTestId('intercompany-kpis');
        for (const label of [
            'Total Transaksi',
            'Menunggu Persetujuan',
            'Volume Terposting',
            'Pasangan IC Tidak Cocok',
        ]) {
            await expect(kpis).toContainText(label);
        }
        for (const english of [
            'Total Transactions',
            'Pending Approval',
            'Posted Volume',
            'Unmatched IC Pairs',
        ]) {
            await expect(kpis).not.toContainText(english);
        }
        await expect(
            page.getByRole('tab', { name: 'Rekonsiliasi' }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Aturan Eliminasi' }),
        ).toBeVisible();
        await expect(
            page.getByRole('tab', { name: 'Reconciliation' }),
        ).toHaveCount(0);
    });

    test.describe('tampilan ponsel 390px', () => {
        test.use({
            viewport: { width: 390, height: 844 },
            hasTouch: true,
            isMobile: true,
        });

        test('daftar berkartu tanpa overflow horizontal', async ({ page }) => {
            let world: World | undefined;
            try {
                world = await createWorld(page);
                const draft = await createDraft(page, world);

                await openPage(page);
                await expect(
                    page.getByTestId('intercompany-kpis'),
                ).toBeVisible();
                await page
                    .getByPlaceholder('Cari nomor transaksi atau referensi...')
                    .first()
                    .fill(draft.transaction_number);

                const card = page
                    .getByTestId('mobile-card')
                    .filter({ hasText: draft.transaction_number });
                await expect(card).toBeVisible();
                await expect(card).toContainText(world.second.name);

                // Aksi kartu ponsel 1:1 dengan menu desktop untuk draf (Ajukan, Batalkan Transaksi, Edit, Delete).
                await card
                    .getByTestId('mobile-card-actions')
                    .getByRole('button', { name: 'Aksi' })
                    .click();
                for (const item of [
                    'Ajukan',
                    'Batalkan Transaksi',
                    'Edit',
                    'Delete',
                ]) {
                    await expect(
                        page.getByRole('menuitem', { name: item, exact: true }),
                    ).toBeVisible();
                }
                await page
                    .getByRole('menuitem', { name: 'Edit', exact: true })
                    .click();
                const editDialog = page.getByRole('dialog', {
                    name: 'Ubah Transaksi Antar Perusahaan',
                });
                await expect(editDialog).toBeVisible();
                await expect(
                    editDialog.getByRole('button', {
                        name: 'Perbarui',
                        exact: true,
                    }),
                ).toBeVisible();
                await editDialog.getByRole('button', { name: 'Batal' }).click();
                await expect(editDialog).toBeHidden();

                const overflow = await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth -
                        document.documentElement.clientWidth,
                );
                expect(
                    overflow,
                    'halaman tidak boleh overflow horizontal pada 390px',
                ).toBeLessThanOrEqual(0);
            } finally {
                await cleanupWorld(page, world);
            }
        });
    });
});
