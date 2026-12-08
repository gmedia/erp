import {
    expect,
    test,
    type APIRequestContext,
    type Locator,
    type Page,
} from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { DEFAULT_E2E_EMAIL, login } from '../helpers';
import {
    createTimesheetFixture,
    TIMESHEET_PASSWORD,
    TIMESHEET_WEEK_INPUT,
    TIMESHEET_WEEK_START,
    uniqueToken,
    type TimesheetFixture,
} from './timesheet-fixture';

/**
 * E2E Timesheet Proyek (T4C-PR5, #1111).
 *
 * Setiap test MANDIRI: fixture (cabang, proyek, tugas WBS, karyawan, approver, absensi) dibuat
 * sendiri dengan token unik. URL API/SPA memakai `ulid`; dialog di-scope dengan
 * `getByRole('dialog', { name })`; tidak ada nama cabang yang di-hardcode.
 */

const SHOTS_DIR = process.env.E2E_SHOTS_DIR;
const ROUTE = '/projects/timesheets';

function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

async function useIndonesian(page: Page, appearance?: 'dark'): Promise<void> {
    await page.addInitScript((mode) => {
        localStorage.setItem('app_locale', 'id');
        if (mode) localStorage.setItem('appearance', mode);
    }, appearance);
}

async function apiToken(
    request: APIRequestContext,
    email: string,
): Promise<string> {
    const response = await request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email, password: TIMESHEET_PASSWORD },
    });
    expect(response.ok(), await response.text()).toBeTruthy();

    return ((await response.json()) as { token: string }).token;
}

interface TimesheetJson {
    ulid: string;
    status: string;
}

/** Buat timesheet lewat ESS API (pemilik = karyawan fixture) dan opsional ajukan. */
async function createTimesheetViaApi(
    request: APIRequestContext,
    fixture: TimesheetFixture,
    weekStart: string,
    options: { submit?: boolean; hours?: string } = {},
): Promise<TimesheetJson> {
    const token = await apiToken(request, fixture.employeeEmail);
    const created = await request.post('/api/ess/timesheets', {
        headers: bearer(token),
        data: {
            week_start_date: weekStart,
            entries: [
                {
                    project_id: fixture.projectId,
                    project_task_id: fixture.taskId,
                    work_date: weekStart,
                    hours: options.hours ?? '8',
                    is_billable: true,
                },
            ],
        },
    });
    expect(created.status(), await created.text()).toBe(201);
    const sheet = ((await created.json()) as { data: TimesheetJson }).data;

    if (!options.submit) return sheet;

    const submitted = await request.post(
        `/api/ess/timesheets/${sheet.ulid}/submit`,
        { headers: bearer(token) },
    );
    expect(submitted.ok(), await submitted.text()).toBeTruthy();

    return ((await submitted.json()) as { data: TimesheetJson }).data;
}

/** Buka AsyncSelect (combobox), cari, lalu pilih opsi yang memuat teks `search`. */
async function pickAsync(
    page: Page,
    scope: Locator,
    name: string,
    search: string,
): Promise<void> {
    await scope.getByRole('combobox', { name, exact: true }).click();
    await page.getByPlaceholder('Search...').fill(search);
    const option = page
        .locator('ul[aria-busy] button')
        .filter({ hasText: search })
        .first();
    await expect(option).toBeVisible();
    await option.click();
}

async function typeWeek(dialog: Locator, value: string): Promise<void> {
    const input = dialog.getByRole('textbox', {
        name: 'Awal minggu (Senin)',
        exact: true,
    });
    await input.fill(value);
    await input.blur();
}

async function searchRow(page: Page, text: string): Promise<Locator> {
    const search = page.getByPlaceholder(/^Cari/).first();
    await search.fill(text);
    await search.press('Enter');
    const row = page.getByRole('row').filter({ hasText: text }).first();
    await expect(row).toBeVisible();

    return row;
}

async function openRowMenu(row: Locator): Promise<void> {
    await row.getByRole('button', { name: 'Aksi' }).click();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const overflow = await page.evaluate(
        () =>
            document.documentElement.scrollWidth -
            document.documentElement.clientWidth,
    );
    expect(overflow, 'tidak boleh ada scroll horizontal').toBeLessThanOrEqual(
        0,
    );
}

test.describe('Timesheet Proyek', () => {
    test.beforeEach(async ({ page }) => {
        await useIndonesian(page);
    });

    test('admin membuat, mengubah, dan mengajukan timesheet lewat grid mingguan; pengaju tidak dapat menyetujui (SoD)', async ({
        page,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        await login(page, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
        await page.goto(ROUTE);
        await expect(
            page.getByRole('heading', { level: 1, name: 'Timesheet Proyek' }),
        ).toBeVisible();
        await expect(page.getByText('Total Jam').first()).toBeVisible();
        await expect(
            page.getByTestId('page-size-select').first(),
        ).toContainText('15');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Timesheet' });
        await expect(dialog).toBeVisible();

        await pickAsync(page, dialog, 'Karyawan', fixture.employeeName);
        await typeWeek(dialog, TIMESHEET_WEEK_INPUT);
        await pickAsync(page, dialog, 'Proyek', fixture.projectName);
        await dialog.getByRole('combobox', { name: 'Tugas WBS' }).click();
        await page.getByRole('option', { name: fixture.taskLabel }).click();

        await dialog.getByRole('textbox', { name: 'Jam Sen 03/03' }).fill('8');

        // Indikator absensi HRM: Senin tercatat 8 jam dan tidak melebihi.
        const monday = dialog.getByTestId('timesheet-day-mon');
        await expect(monday).toContainText('8 j');
        await expect(monday).toHaveAttribute('data-exceeds', 'false');
        await dialog.getByRole('textbox', { name: 'Jam Sen 03/03' }).fill('9');
        await expect(monday).toHaveAttribute('data-exceeds', 'true');
        await dialog.getByRole('textbox', { name: 'Jam Sen 03/03' }).fill('8');

        const created = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/project-timesheets') &&
                r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Buat Timesheet' }).click();
        const createdResponse = await created;
        expect(createdResponse.status()).toBe(201);
        const sheet = (
            (await createdResponse.json()) as {
                data: TimesheetJson & { week_start_date: string };
            }
        ).data;
        expect(sheet.week_start_date).toBe(TIMESHEET_WEEK_START);
        await expect(dialog).toBeHidden();

        const row = await searchRow(page, fixture.employeeName);
        await expect(row).toContainText('Draf');
        await expect(row).toContainText('8,00');

        // Ubah: tambah 4 jam pada hari Selasa; tombol simpan eksplisit "Simpan Perubahan".
        await openRowMenu(row);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const editDialog = page.getByRole('dialog', { name: 'Ubah Timesheet' });
        await expect(editDialog).toBeVisible();
        await editDialog
            .getByRole('textbox', { name: 'Jam Sel 04/03' })
            .fill('4');
        const updated = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/project-timesheets/${sheet.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await editDialog
            .getByRole('button', { name: 'Simpan Perubahan' })
            .click();
        expect((await updated).status()).toBe(200);
        await expect(editDialog).toBeHidden();
        await expect(row).toContainText('12,00');

        // Ajukan lewat dialog konfirmasi.
        await openRowMenu(row);
        await page.getByRole('menuitem', { name: 'Ajukan' }).click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Ajukan timesheet?',
        });
        await expect(confirm).toBeVisible();
        const submitted = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(`/api/project-timesheets/${sheet.ulid}/submit`) &&
                r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Ajukan' }).click();
        expect((await submitted).status()).toBe(200);
        await expect(row).toContainText('Diajukan');

        // SoD: admin adalah pengaju, jadi Setujui/Tolak tidak ditawarkan dan API menjawab 403.
        await openRowMenu(row);
        await expect(
            page.getByRole('menuitem', { name: 'Setujui' }),
        ).toHaveCount(0);
        await expect(page.getByRole('menuitem', { name: 'Tolak' })).toHaveCount(
            0,
        );
        await page.keyboard.press('Escape');

        const adminToken = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        const denied = await request.post(
            `/api/project-timesheets/${sheet.ulid}/approve`,
            { headers: bearer(adminToken as string) },
        );
        expect(denied.status()).toBe(403);
    });

    test('approver menyetujui timesheet yang diajukan karyawan', async ({
        page,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        const sheet = await createTimesheetViaApi(
            request,
            fixture,
            TIMESHEET_WEEK_START,
            { submit: true },
        );
        expect(sheet.status).toBe('submitted');

        await login(page, fixture.approverEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto(ROUTE);
        // Approver tanpa izin create/edit/delete: tombol Tambah tersembunyi.
        await expect(page.getByTestId('add-button')).toHaveCount(0);
        const row = await searchRow(page, fixture.employeeName);
        await expect(row).toContainText('Diajukan');

        await openRowMenu(row);
        for (const hidden of ['Edit', 'Delete', 'Ajukan']) {
            await expect(
                page.getByRole('menuitem', { name: hidden, exact: true }),
            ).toHaveCount(0);
        }
        await page.getByRole('menuitem', { name: 'Setujui' }).click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Setujui timesheet?',
        });
        const approved = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(
                        `/api/project-timesheets/${sheet.ulid}/approve`,
                    ) && r.request().method() === 'POST',
        );
        await confirm.getByRole('button', { name: 'Setujui' }).click();
        expect((await approved).status()).toBe(200);
        await expect(row).toContainText('Disetujui');
    });

    test('approver menolak timesheet dengan alasan wajib', async ({
        page,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        const sheet = await createTimesheetViaApi(
            request,
            fixture,
            TIMESHEET_WEEK_START,
            { submit: true },
        );

        await login(page, fixture.approverEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto(ROUTE);
        const row = await searchRow(page, fixture.employeeName);

        await openRowMenu(row);
        await page.getByRole('menuitem', { name: 'Tolak' }).click();
        const dialog = page.getByRole('dialog', { name: 'Tolak Timesheet' });
        await expect(dialog).toBeVisible();

        // Alasan wajib: kirim kosong ditolak validasi klien.
        await dialog.getByRole('button', { name: 'Tolak' }).click();
        await expect(dialog.getByText('Isi alasan penolakan.')).toBeVisible();

        await dialog
            .getByRole('textbox', { name: 'Alasan penolakan' })
            .fill('Jam tidak sesuai dengan laporan kerja');
        const rejected = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .endsWith(`/api/project-timesheets/${sheet.ulid}/reject`) &&
                r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Tolak' }).click();
        expect((await rejected).status()).toBe(200);
        await expect(dialog).toBeHidden();
        await expect(row).toContainText('Ditolak');
    });

    test('tab Timesheet Saya di /ess: karyawan membuat dan mengajukan timesheet tanpa mengirim employee_id', async ({
        page,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        await login(page, fixture.employeeEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto('/ess');
        await page
            .getByRole('tab', { name: 'Timesheet Saya', exact: true })
            .click();
        await expect(page.getByTestId('ess-timesheets-tab')).toBeVisible();
        await expect(
            page.getByTestId('page-size-select').first(),
        ).toContainText('15');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Timesheet' });
        await expect(dialog).toBeVisible();
        // Jalur ESS: identitas karyawan dari server, tidak ada pilihan karyawan.
        await expect(
            dialog.getByRole('combobox', { name: 'Karyawan', exact: true }),
        ).toHaveCount(0);

        await typeWeek(dialog, TIMESHEET_WEEK_INPUT);
        await pickAsync(page, dialog, 'Proyek', fixture.projectName);
        await dialog.getByRole('textbox', { name: 'Jam Sen 03/03' }).fill('8');
        await expect(dialog.getByTestId('timesheet-day-mon')).toContainText(
            '8 j',
        );

        const created = page.waitForResponse(
            (r) =>
                r.url().endsWith('/api/ess/timesheets') &&
                r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Buat Timesheet' }).click();
        const response = await created;
        expect(response.status()).toBe(201);
        const body = JSON.parse(
            response.request().postData() ?? '{}',
        ) as Record<string, unknown>;
        expect(body).not.toHaveProperty('employee_id');
        const sheet = (
            (await response.json()) as {
                data: TimesheetJson & { timesheet_number: string };
            }
        ).data;
        await expect(dialog).toBeHidden();

        // Baris dikunci pada nomor timesheet (stabil walau status berubah).
        const row = page
            .getByRole('row')
            .filter({ hasText: sheet.timesheet_number })
            .first();
        await expect(row).toBeVisible();
        await expect(row).toContainText('Draf');
        await openRowMenu(row);
        await page.getByRole('menuitem', { name: 'Ajukan' }).click();
        const submitted = page.waitForResponse(
            (r) =>
                r.url().endsWith(`/api/ess/timesheets/${sheet.ulid}/submit`) &&
                r.request().method() === 'POST',
        );
        await page
            .getByRole('alertdialog', { name: 'Ajukan timesheet?' })
            .getByRole('button', { name: 'Ajukan' })
            .click();
        expect((await submitted).status()).toBe(200);
        await expect(row).toContainText('Diajukan');

        // Karyawan tidak pernah melihat aksi persetujuan di portal ESS.
        await openRowMenu(row);
        await expect(
            page.getByRole('menuitem', { name: 'Setujui' }),
        ).toHaveCount(0);
    });

    test('ESS murni (hanya izin ess): memilih proyek/tugas lewat endpoint ESS, pencarian menyaring, dan jam tidak valid menampilkan pesan', async ({
        page,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        await createTimesheetViaApi(request, fixture, TIMESHEET_WEEK_START);

        await login(page, fixture.employeeEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        const forbidden: string[] = [];
        page.on('response', (r) => {
            if (r.status() === 403) forbidden.push(r.url());
        });

        await page.goto('/ess');
        await page
            .getByRole('tab', { name: 'Timesheet Saya', exact: true })
            .click();
        await expect(page.getByTestId('ess-timesheets-tab')).toBeVisible();

        // Pencarian ESS benar-benar menyaring (backend mendukung `search`).
        const search = page.getByPlaceholder(/^Cari/).first();
        const filtered = page.waitForResponse(
            (r) =>
                r.url().includes('/api/ess/timesheets') &&
                r.url().includes('search=tidak-ada-yang-cocok'),
        );
        await search.fill('tidak-ada-yang-cocok');
        await search.press('Enter');
        await filtered;
        await expect(
            page.getByRole('row').filter({ hasText: 'Draf' }),
        ).toHaveCount(0);
        await search.fill('');
        await search.press('Enter');

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Timesheet' });
        await typeWeek(dialog, '10/03/2031');
        await pickAsync(page, dialog, 'Proyek', fixture.projectName);
        await dialog.getByRole('combobox', { name: 'Tugas WBS' }).click();
        await expect(
            page.getByRole('option', { name: fixture.taskLabel }),
        ).toBeVisible();
        await page.getByRole('option', { name: fixture.taskLabel }).click();

        // Jam tidak valid: pesan terlihat di bawah grid jam.
        await dialog.getByRole('textbox', { name: 'Jam Sen 10/03' }).fill('25');
        await dialog.getByRole('button', { name: 'Buat Timesheet' }).click();
        await expect(
            dialog.getByTestId('timesheet-grid-hours-error'),
        ).toBeVisible();

        expect(forbidden, 'tidak ada 403 untuk user ESS murni').toEqual([]);
    });
});

test.describe('Timesheet Proyek di ponsel (390x844)', () => {
    test.use({ viewport: { width: 390, height: 844 } });

    test.beforeEach(async ({ page }) => {
        await useIndonesian(page);
    });

    test('kartu ESS: menu aksi memuat View/Edit/Ajukan/Delete dan ketuk kartu membuka detail', async ({
        page,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        await createTimesheetViaApi(request, fixture, TIMESHEET_WEEK_START);

        await login(page, fixture.employeeEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto('/ess');
        await page
            .getByRole('tab', { name: 'Timesheet Saya', exact: true })
            .click();
        const card = page.getByTestId('mobile-card').first();
        await expect(card).toBeVisible();
        await expect(card).toContainText('Draf');

        await card.getByRole('button', { name: 'Aksi' }).click();
        for (const name of ['View', 'Edit', 'Ajukan', 'Delete']) {
            await expect(
                page.getByRole('menuitem', { name, exact: true }),
            ).toBeVisible();
        }
        await expect(
            page.getByRole('menuitem', { name: 'Setujui' }),
        ).toHaveCount(0);
        await page.keyboard.press('Escape');

        await card.getByTestId('mobile-card-title').click();
        const detail = page.getByRole('dialog', { name: 'Detail Timesheet' });
        await expect(detail).toBeVisible();
        await expect(detail.getByTestId('timesheet-detail')).toBeVisible();
        await expectNoHorizontalOverflow(page);
    });

    test('kartu approver: menu aksi memuat View/Setujui/Tolak tanpa Edit/Delete/Ajukan', async ({
        page,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        await createTimesheetViaApi(request, fixture, TIMESHEET_WEEK_START, {
            submit: true,
        });

        await login(page, fixture.approverEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        await page.goto(ROUTE);
        const search = page.getByPlaceholder(/^Cari/).first();
        await search.fill(fixture.employeeName);
        await search.press('Enter');
        const card = page
            .getByTestId('mobile-card')
            .filter({ hasText: fixture.employeeName })
            .first();
        await expect(card).toBeVisible();

        await card.getByRole('button', { name: 'Aksi' }).click();
        for (const name of ['View', 'Setujui', 'Tolak']) {
            await expect(
                page.getByRole('menuitem', { name, exact: true }),
            ).toBeVisible();
        }
        for (const name of ['Edit', 'Delete', 'Ajukan']) {
            await expect(
                page.getByRole('menuitem', { name, exact: true }),
            ).toHaveCount(0);
        }
        await page.keyboard.press('Escape');

        await card.getByTestId('mobile-card-title').click();
        await expect(
            page.getByRole('dialog', { name: 'Detail Timesheet' }),
        ).toBeVisible();
    });
});

test.describe('Bukti visual timesheet', () => {
    test.skip(
        !SHOTS_DIR,
        'Set E2E_SHOTS_DIR untuk menyimpan PNG bukti visual.',
    );

    async function seedTimesheets(
        request: APIRequestContext,
        fixture: TimesheetFixture,
    ): Promise<void> {
        const approver = await apiToken(request, fixture.approverEmail);
        const weeks = ['2031-03-03', '2031-03-10', '2031-03-17', '2031-03-24'];
        const sheets: TimesheetJson[] = [];
        for (const [index, week] of weeks.entries()) {
            sheets.push(
                await createTimesheetViaApi(request, fixture, week, {
                    submit: index > 0,
                    hours: index === 0 ? '8' : '9.5',
                }),
            );
        }
        const decide = async (ulid: string, action: string, data?: object) => {
            const res = await request.post(
                `/api/project-timesheets/${ulid}/${action}`,
                { headers: bearer(approver), data },
            );
            expect(res.ok(), await res.text()).toBeTruthy();
        };
        await decide(sheets[2]!.ulid, 'approve');
        await decide(sheets[3]!.ulid, 'reject', {
            reason: 'Jam melebihi absensi, mohon periksa kembali',
        });
    }

    async function shoot(
        page: Page,
        url: string,
        file: string,
        viewport: { width: number; height: number },
        ready: () => Promise<void>,
    ): Promise<void> {
        const problems: string[] = [];
        page.on('pageerror', (error) =>
            problems.push(`pageerror: ${error.message}`),
        );
        page.on('console', (message) => {
            if (message.type() === 'error')
                problems.push(`console: ${message.text()}`);
        });
        await page.setViewportSize(viewport);
        await page.goto(url);
        await ready();
        await page.waitForLoadState('networkidle');
        await expectNoHorizontalOverflow(page);
        mkdirSync(SHOTS_DIR as string, { recursive: true });
        await page.screenshot({ path: `${SHOTS_DIR}/${file}` });
        const real = problems.filter((p) => !p.includes('status of 4'));
        expect(real, 'tanpa galat konsol/halaman').toEqual([]);
    }

    test('PNG: daftar desktop terang, gelap, ponsel, grid, dan tab ESS', async ({
        browser,
        request,
    }) => {
        const fixture = createTimesheetFixture(uniqueToken());
        await seedTimesheets(request, fixture);
        const desktop = { width: 1440, height: 900 };

        // Ponsel menampilkan kartu (bukan baris tabel): kesiapan memakai teks karyawan.
        const listReady = (page: Page) => async () => {
            const search = page.getByPlaceholder(/^Cari/).first();
            await search.fill(fixture.token);
            await search.press('Enter');
            await expect(
                page.getByText(fixture.employeeName).first(),
            ).toBeVisible();
        };

        const light = await browser.newPage();
        await useIndonesian(light);
        await login(light, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
        await shoot(
            light,
            ROUTE,
            'timesheets-desktop-light.png',
            desktop,
            listReady(light),
        );

        // Grid mingguan terisi (dialog Tambah) untuk bukti editor.
        await light.getByTestId('add-button').click();
        const dialog = light.getByRole('dialog', { name: 'Tambah Timesheet' });
        await pickAsync(light, dialog, 'Karyawan', fixture.employeeName);
        await typeWeek(dialog, TIMESHEET_WEEK_INPUT);
        await pickAsync(light, dialog, 'Proyek', fixture.projectName);
        await dialog.getByRole('textbox', { name: 'Jam Sen 03/03' }).fill('9');
        await dialog
            .getByRole('textbox', { name: 'Jam Sel 04/03' })
            .fill('7.5');
        await expect(dialog.getByTestId('timesheet-day-mon')).toBeVisible();
        await light.waitForLoadState('networkidle');
        mkdirSync(SHOTS_DIR as string, { recursive: true });
        await light.screenshot({
            path: `${SHOTS_DIR}/timesheets-grid-dialog-desktop-light.png`,
        });
        await light.close();

        const dark = await browser.newPage();
        await useIndonesian(dark, 'dark');
        await login(dark, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
        await shoot(
            dark,
            ROUTE,
            'timesheets-desktop-dark.png',
            desktop,
            listReady(dark),
        );
        await dark.close();

        const mobile = await browser.newPage();
        await useIndonesian(mobile);
        await login(mobile, DEFAULT_E2E_EMAIL, undefined, {
            requireDashboard: false,
        });
        await shoot(
            mobile,
            ROUTE,
            'timesheets-mobile-light.png',
            { width: 390, height: 844 },
            listReady(mobile),
        );
        await mobile.close();

        const ess = await browser.newPage();
        await useIndonesian(ess);
        await login(ess, fixture.employeeEmail, TIMESHEET_PASSWORD, {
            requireDashboard: false,
        });
        await shoot(
            ess,
            '/ess',
            'ess-timesheets-desktop-light.png',
            desktop,
            async () => {
                await ess
                    .getByRole('tab', { name: 'Timesheet Saya', exact: true })
                    .click();
                await expect(
                    ess
                        .getByRole('row')
                        .filter({ hasText: 'Disetujui' })
                        .first(),
                ).toBeVisible();
            },
        );
        await ess.close();
    });
});
