import { expect, test, type Locator, type Page } from '@playwright/test';
import { apiGet, sendJson } from '../business-flows/helpers';
import {
    DEFAULT_E2E_PASSWORD,
    E2E_DELEGATE_EMAIL,
    expectResponseOk,
    login,
} from '../helpers';

/**
 * T3A-PR8 (#1066): Pengaturan Penggajian + Payroll Run + Slip Gaji siap cetak.
 *
 * Setiap test mandiri: membuat cabang, karyawan, profil HR, gaji pokok, dan run sendiri lewat
 * API (kunci URL entitas payroll = ULID), lalu mengemudikan UI berbahasa Indonesia. Tidak ada
 * data acuan dari seed demo selain tarif resmi (TER/BPJS/komponen) yang memang data referensi.
 */

const ULID = /^[0-9a-hjkmnp-tv-z]{26}$/i;

interface Created {
    id: number;
    ulid: string;
}

interface Ids {
    department: number;
    position: number;
    company: number;
}

function suffix(): string {
    return `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toUpperCase();
}

/** NIK/NPWP/rekening unik per pemanggilan agar blind index duplikat tidak bentrok. */
function digits(length: number): string {
    let out = String(1 + Math.floor(Math.random() * 9));
    while (out.length < length) out += String(Math.floor(Math.random() * 10));

    return out;
}

async function openId(page: Page, path: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(path);
    await page.waitForLoadState('networkidle');
}

async function created(result: {
    status: number;
    json: Record<string, unknown>;
}): Promise<Created> {
    expect(result.status, JSON.stringify(result.json)).toBeLessThan(300);
    const data = result.json.data as Created;
    expect(data.ulid).toMatch(ULID);

    return data;
}

async function referenceIds(page: Page): Promise<Ids> {
    const first = async (path: string): Promise<number> =>
        (await apiGet<{ data: Array<{ id: number }> }>(page, path)).data[0].id;

    return {
        department: await first('/api/departments?per_page=5'),
        position: await first('/api/positions?per_page=5'),
        company: await first('/api/branches?per_page=1').then(async () => {
            const me = await apiGet<{
                employee?: { current_employment?: { company_id?: number } };
            }>(page, '/api/me');

            return me.employee?.current_employment?.company_id ?? 1;
        }),
    };
}

/** Cabang baru + satu karyawan bergaji pokok lengkap dengan profil HR. */
async function seedBranchWithEmployee(
    page: Page,
    tag: string,
    salary = '9000000.00',
): Promise<{
    branch: { id: number; name: string };
    employee: { id: number; name: string };
}> {
    const ids = await referenceIds(page);
    const branchName = `Cabang Payroll ${tag}`;
    const branch = (
        await sendJson(page, 'POST', '/api/branches', { name: branchName })
    ).json.data as {
        id: number;
    };
    expect(branch.id).toBeGreaterThan(0);

    const employeeName = `Karyawan Payroll ${tag}`;
    const employee = (
        await sendJson(page, 'POST', '/api/employees', {
            employee_id: `PY-${tag}`,
            name: employeeName,
            email: `payroll.${tag.toLowerCase()}@example.com`,
            current_employment: {
                department_id: ids.department,
                position_id: ids.position,
                branch_id: branch.id,
                company_id: ids.company,
                salary,
                hire_date: '2025-01-01',
                employment_status: 'regular',
            },
        })
    ).json.data as { id: number; ulid: string };
    expect(employee.id).toBeGreaterThan(0);
    expect(employee.ulid).toHaveLength(26);

    const profile = await page.request.fetch(
        `/api/employees/${employee.ulid}/hr-profile`,
        {
            method: 'PUT',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                Authorization: `Bearer ${await page.evaluate(() => localStorage.getItem('api_token'))}`,
            },
            data: {
                ptkp_status: 'TK/0',
                marital_status: 'single',
                dependents_count: 0,
                tax_calculation_method: 'gross',
                jkk_risk_group: 'low',
                is_bpjs_kesehatan_enrolled: true,
                is_bpjs_ketenagakerjaan_enrolled: true,
                bank_name: 'Bank Central Asia',
                bank_branch: 'KCP Sudirman',
                bank_account_holder: employeeName,
                nik: `3174${digits(12)}`,
                npwp_16: digits(16),
                bank_account_number: digits(10),
            },
        },
    );
    expect(profile.status(), await profile.text()).toBeLessThan(300);

    // Gaji pokok dibuat otomatis dari gaji penempatan sejak tanggal masuk (#1949).
    const components = await apiGet<{ data: Array<Record<string, unknown>> }>(
        page,
        `/api/employee-salary-components?employee_id=${employee.id}`,
    );
    expect(components.data).toHaveLength(1);
    expect(components.data[0]).toMatchObject({
        payroll_component: { code: 'BASIC_SALARY' },
        amount: salary,
        effective_from: '2025-01-01',
        effective_to: null,
        is_active: true,
    });

    return {
        branch: { id: branch.id, name: branchName },
        employee: { id: employee.id, name: employeeName },
    };
}

async function createRun(
    page: Page,
    branchId: number,
    month: number,
    notes: string,
): Promise<Created & { document_number: string }> {
    const run = (await sendJson(page, 'POST', '/api/payroll-runs', {
        branch_id: branchId,
        period_year: 2026,
        period_month: month,
        run_type: 'regular',
        notes,
    })) as { status: number; json: Record<string, unknown> };

    return (await created(run)) as Created & { document_number: string };
}

async function calculateRun(page: Page, run: Created): Promise<void> {
    const result = await sendJson(
        page,
        'POST',
        `/api/payroll-runs/${run.ulid}/calculate`,
        {},
    );
    expect(result.status, JSON.stringify(result.json)).toBeLessThan(300);
}

/** Alur persetujuan satu tahap oleh manajer HR (pengaju dan penerima gaji tidak boleh menyetujui). */
async function ensureApprovalFlow(page: Page): Promise<void> {
    const flows = await apiGet<{
        data: Array<{ approvable_type: string; is_active: boolean }>;
    }>(page, '/api/approval-flows?per_page=100');
    if (
        flows.data.some(
            (f) =>
                f.approvable_type === 'App\\Models\\PayrollRun' && f.is_active,
        )
    )
        return;

    const login = await page.context().request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email: E2E_DELEGATE_EMAIL, password: DEFAULT_E2E_PASSWORD },
    });
    expect(login.ok()).toBeTruthy();
    const approverId = ((await login.json()) as { user: { id: number } }).user
        .id;

    const result = await sendJson(page, 'POST', '/api/approval-flows', {
        name: `Persetujuan Payroll ${suffix()}`,
        code: `payroll_e2e_${suffix().toLowerCase()}`,
        approvable_type: 'App\\Models\\PayrollRun',
        is_active: true,
        steps: [
            {
                name: 'Persetujuan Manajer HR',
                approver_type: 'user',
                approver_user_id: approverId,
                required_action: 'approve',
                can_reject: true,
            },
        ],
    });
    expect(result.status, JSON.stringify(result.json)).toBeLessThan(300);
}

async function approveRunAsManager(
    page: Page,
    run: Created & { id: number },
): Promise<void> {
    const login = await page.context().request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email: E2E_DELEGATE_EMAIL, password: DEFAULT_E2E_PASSWORD },
    });
    expect(login.ok()).toBeTruthy();
    const { token } = (await login.json()) as { token: string };
    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${token}`,
    };

    const inbox = await page
        .context()
        .request.get('/api/my-approvals', { headers });
    const payload = (await inbox.json()) as {
        pending?: Array<{
            request?: {
                id?: number;
                ulid?: string;
                approvable_id?: number;
                approvable_type?: string;
            };
        }>;
    };
    const step = payload.pending?.find(
        (item) =>
            item.request?.approvable_id === run.id &&
            item.request?.approvable_type === 'App\\Models\\PayrollRun',
    );
    expect(
        step?.request?.ulid,
        'persetujuan payroll menunggu manajer',
    ).toBeTruthy();

    const approve = await page
        .context()
        .request.post(`/api/my-approvals/${step!.request!.ulid}/approve`, {
            headers,
            data: { comments: 'Disetujui untuk dibayarkan' },
        });
    expect(approve.ok(), await approve.text()).toBeTruthy();
}

/** Run yang sudah dihitung, diajukan, dan disetujui manajer HR (siap diposting ke GL). */
async function createApprovedRun(
    page: Page,
    month: number,
    notes: string,
): Promise<{
    run: Created & { document_number: string };
    branch: { id: number; name: string };
}> {
    await ensureApprovalFlow(page);
    const { branch } = await seedBranchWithEmployee(page, suffix());
    const run = await createRun(page, branch.id, month, notes);
    await calculateRun(page, run);
    const submitted = await sendJson(
        page,
        'POST',
        `/api/payroll-runs/${run.ulid}/submit`,
        {},
    );
    expect(submitted.status, JSON.stringify(submitted.json)).toBeLessThan(300);
    await approveRunAsManager(page, run as Created & { id: number });

    return { run, branch };
}

async function openRunDetail(
    page: Page,
    run: { document_number: string },
): Promise<Locator> {
    await openId(page, '/hr/payroll-runs');
    await searchTable(page, run.document_number, '/api/payroll-runs');
    await rowActions(page, run.document_number);
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const detail = page.getByRole('dialog', { name: 'Detail Penggajian' });
    await expect(detail).toBeVisible();

    return detail;
}

async function searchTable(
    page: Page,
    term: string,
    apiPart: string,
): Promise<void> {
    const search = page.getByPlaceholder(/^Cari /).first();
    const response = page.waitForResponse(
        (r) => r.url().includes(apiPart) && r.request().method() === 'GET',
    );
    await search.fill(term);
    await search.press('Enter');
    await expectResponseOk(await response);
}

async function rowActions(page: Page, term: string): Promise<void> {
    const row = page.locator('tbody tr', { hasText: term }).first();
    await expect(row).toBeVisible();
    await row.getByRole('button').last().click();
}

async function pickAsyncOption(
    page: Page,
    dialog: Locator,
    label: string,
    term: string,
): Promise<void> {
    await dialog.getByRole('combobox', { name: label, exact: true }).click();
    const search = page
        .locator('input[placeholder="Search..."]:visible')
        .last();
    await expect(search).toBeVisible();
    await search.fill(term);
    const option = page
        .locator('ul[aria-busy] button:visible', { hasText: term })
        .first();
    await expect(option).toBeVisible({ timeout: 10000 });
    await option.click();
}

async function pickSelectOption(
    page: Page,
    dialog: Locator,
    label: string,
    option: string,
): Promise<void> {
    await dialog.getByRole('combobox', { name: label, exact: true }).click();
    await page.getByRole('option', { name: option, exact: true }).click();
}

test.describe('Pengaturan Penggajian', () => {
    test('menampilkan empat tab dan Baris per halaman 15', async ({ page }) => {
        await openId(page, '/hr/payroll-settings');

        await expect(
            page.getByRole('heading', { name: 'Pengaturan Penggajian' }),
        ).toBeVisible();
        for (const name of [
            'Komponen Gaji',
            'Gaji Karyawan',
            'Tarif PPh 21 & Simulasi',
            'Tarif BPJS',
        ]) {
            await expect(
                page.getByRole('tab', { name, exact: true }),
            ).toBeVisible();
        }
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(
            page.getByTestId('page-size-select').first(),
        ).toContainText('15');
        await expect(page.locator('tbody tr').first()).toBeVisible();
    });

    test('tambah komponen gaji lewat dialog dengan tombol Tambah', async ({
        page,
    }) => {
        await openId(page, '/hr/payroll-settings');
        const code = `KOMP_${suffix()}`;

        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', {
            name: 'Tambah Komponen Gaji',
        });
        await expect(dialog).toBeVisible();
        await dialog.locator('input[name="code"]').fill(code);
        await dialog.locator('input[name="name"]').fill(`Tunjangan ${code}`);

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('/api/payroll-components') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as { data: Created };
        expect(body.data.ulid).toMatch(ULID);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('ubah komponen gaji memakai tombol Perbarui dan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const code = `UBAH_${suffix()}`;
        const component = await created(
            await sendJson(page, 'POST', '/api/payroll-components', {
                code,
                name: `Tunjangan ${code}`,
                type: 'earning',
                calculation_type: 'fixed',
                is_taxable: true,
                is_active: true,
            }),
        );
        await openId(page, '/hr/payroll-settings');
        await searchTable(page, code, '/api/payroll-components');

        await rowActions(page, code);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Ubah Komponen Gaji' });
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('input[name="code"]')).toBeDisabled();
        await dialog
            .locator('input[name="name"]')
            .fill(`Tunjangan Revisi ${code}`);

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-components/${component.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expectResponseOk(await saved);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('hapus komponen gaji lewat dialog konfirmasi dengan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const code = `HAPUS_${suffix()}`;
        const component = await created(
            await sendJson(page, 'POST', '/api/payroll-components', {
                code,
                name: `Tunjangan ${code}`,
                type: 'earning',
                calculation_type: 'manual',
            }),
        );
        await openId(page, '/hr/payroll-settings');
        await searchTable(page, code, '/api/payroll-components');

        await rowActions(page, code);
        await page
            .getByRole('menuitem', { name: 'Delete', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toBeVisible();
        const deleted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-components/${component.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expectResponseOk(await deleted);
    });

    test('tab Gaji Karyawan menampilkan nama dan mengubah nominal dengan label awal', async ({
        page,
    }) => {
        await login(page);
        const tag = suffix();
        const { employee } = await seedBranchWithEmployee(page, tag);
        const list = await apiGet<{
            data: Array<{ ulid: string; employee_id: number }>;
        }>(
            page,
            `/api/employee-salary-components?search=${encodeURIComponent(employee.name)}`,
        );
        const salary = list.data.find((row) => row.employee_id === employee.id);
        expect(salary?.ulid).toMatch(ULID);

        await openId(page, '/hr/payroll-settings');
        await page
            .getByRole('tab', { name: 'Gaji Karyawan', exact: true })
            .click();
        await searchTable(
            page,
            employee.name,
            '/api/employee-salary-components',
        );
        await expect(
            page.locator('tbody tr', { hasText: employee.name }).first(),
        ).toBeVisible();

        await rowActions(page, employee.name);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Ubah Gaji Karyawan' });
        await expect(dialog).toBeVisible();
        // initialLabel: karyawan dan komponen terpilih tampil sebagai nama, bukan id mentah.
        await expect(
            dialog.getByRole('combobox', { name: 'Karyawan', exact: true }),
        ).toContainText(employee.name);
        await expect(
            dialog.getByRole('combobox', {
                name: 'Komponen gaji',
                exact: true,
            }),
        ).toContainText('Gaji Pokok');
        await dialog.locator('input[name="amount"]').fill('9500000.00');

        const saved = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/employee-salary-components/${salary!.ulid}`,
                    ) && r.request().method() === 'PUT',
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        await expectResponseOk(await saved);
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('tambah gaji karyawan memilih karyawan dan komponen dari daftar', async ({
        page,
    }) => {
        await login(page);
        const tag = suffix();
        const { employee } = await seedBranchWithEmployee(page, tag);
        await openId(page, '/hr/payroll-settings');
        await page
            .getByRole('tab', { name: 'Gaji Karyawan', exact: true })
            .click();

        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', {
            name: 'Tambah Gaji Karyawan',
        });
        await expect(dialog).toBeVisible();
        await pickAsyncOption(page, dialog, 'Karyawan', employee.name);
        await pickAsyncOption(
            page,
            dialog,
            'Komponen gaji',
            'Tunjangan Jabatan',
        );
        await dialog.locator('input[name="amount"]').fill('750000.00');
        await dialog
            .getByRole('textbox', { name: 'Berlaku dari' })
            .fill('01/01/2026');

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('/api/employee-salary-components') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        expect(
            ((await response.json()) as { data: Created }).data.ulid,
        ).toMatch(ULID);
    });

    test('tab Tarif PPh 21 menyaring kategori TER dan menampilkan Pasal 17 serta PTKP', async ({
        page,
    }) => {
        await openId(page, '/hr/payroll-settings');
        await page
            .getByRole('tab', { name: 'Tarif PPh 21 & Simulasi', exact: true })
            .click();

        await expect(
            page.getByRole('tab', { name: 'TER Bulanan', exact: true }),
        ).toBeVisible();
        await expect(page.locator('tbody tr').first()).toBeVisible();

        await page.getByRole('tab', { name: 'Pasal 17', exact: true }).click();
        await expect(page.locator('tbody tr').first()).toBeVisible();

        await page.getByRole('tab', { name: 'PTKP', exact: true }).click();
        await expect(
            page.locator('tbody tr', { hasText: 'TK/0' }).first(),
        ).toBeVisible();
    });

    test('simulasi pajak bulanan Gross dan Gross-Up menampilkan hasil', async ({
        page,
    }) => {
        await openId(page, '/hr/payroll-settings');
        await page
            .getByRole('tab', { name: 'Tarif PPh 21 & Simulasi', exact: true })
            .click();
        await page
            .getByRole('tab', { name: 'Simulasi Pajak', exact: true })
            .click();

        const form = page.getByTestId('tax-simulation-form');
        await expect(form).toBeVisible();
        await form.locator('input[name="taxable_gross"]').fill('12000000');
        await form.locator('input[name="bpjs_wage"]').fill('12000000');

        const gross = page.waitForResponse(
            (r) =>
                r.url().includes('/api/payroll-rules/preview-tax') &&
                r.request().method() === 'POST',
        );
        await form
            .getByRole('button', { name: 'Jalankan simulasi', exact: true })
            .click();
        await expectResponseOk(await gross);
        const result = page.getByTestId('tax-simulation-result');
        await expect(result).toBeVisible();
        await expect(result.getByText('PPh 21 bulan ini')).toBeVisible();
        await expect(result.getByText('Iuran BPJS perusahaan')).toBeVisible();

        await pickSelectOption(page, form, 'Metode pajak', 'Gross-up');
        const grossUp = page.waitForResponse(
            (r) =>
                r.url().includes('/api/payroll-rules/preview-tax') &&
                r.request().method() === 'POST',
        );
        await form
            .getByRole('button', { name: 'Jalankan simulasi', exact: true })
            .click();
        const response = await grossUp;
        await expectResponseOk(response);
        expect(response.request().postDataJSON()).toMatchObject({
            method: 'gross_up',
        });
        await expect(
            result.getByText('Tunjangan pajak (gross-up)'),
        ).toBeVisible();
    });

    test('simulasi rekonsiliasi Desember mengirim field YTD', async ({
        page,
    }) => {
        await openId(page, '/hr/payroll-settings');
        await page
            .getByRole('tab', { name: 'Tarif PPh 21 & Simulasi', exact: true })
            .click();
        await page
            .getByRole('tab', { name: 'Simulasi Pajak', exact: true })
            .click();

        const form = page.getByTestId('tax-simulation-form');
        await pickSelectOption(
            page,
            form,
            'Mode perhitungan',
            'Rekonsiliasi Desember',
        );
        await form.locator('input[name="ytd_taxable_gross"]').fill('120000000');
        await form.locator('input[name="ytd_employee_jht_jp"]').fill('2880000');
        await form.locator('input[name="ytd_pph21_paid"]').fill('1000000');
        await form.locator('input[name="months_worked"]').fill('12');

        const response = page.waitForResponse(
            (r) =>
                r.url().includes('/api/payroll-rules/preview-tax') &&
                r.request().method() === 'POST',
        );
        await form
            .getByRole('button', { name: 'Jalankan simulasi', exact: true })
            .click();
        await expectResponseOk(await response);
        await expect(
            page
                .getByTestId('tax-simulation-result')
                .getByText('PPh 21 Desember'),
        ).toBeVisible();
    });

    test('tab Tarif BPJS menampilkan program beserta batas upah', async ({
        page,
    }) => {
        await openId(page, '/hr/payroll-settings');
        await page
            .getByRole('tab', { name: 'Tarif BPJS', exact: true })
            .click();

        await expect(
            page
                .locator('tbody tr', { hasText: 'BPJS Kesehatan (JKN)' })
                .first(),
        ).toBeVisible();
        await expect(
            page
                .locator('tbody tr', { hasText: 'Jaminan Pensiun (JP)' })
                .first(),
        ).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
    });
});

test.describe('Penggajian (Payroll Run)', () => {
    test('menampilkan tabel, tombol Tambah, dan Baris per halaman 15', async ({
        page,
    }) => {
        await login(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        await createRun(page, branch.id, 3, `Daftar ${suffix()}`);
        await openId(page, '/hr/payroll-runs');

        await expect(
            page.getByRole('heading', { name: 'Penggajian', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /Tambah/ }).first(),
        ).toBeVisible();
        await expect(page.getByText('Baris per halaman').first()).toBeVisible();
        await expect(
            page.getByTestId('page-size-select').first(),
        ).toContainText('15');
        await expect(page.locator('tbody tr').first()).toBeVisible();
    });

    test('buat run lewat dialog dengan cabang dari daftar', async ({
        page,
    }) => {
        await login(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        await openId(page, '/hr/payroll-runs');

        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Penggajian' });
        await expect(dialog).toBeVisible();
        await pickAsyncOption(page, dialog, 'Cabang', branch.name);
        await dialog.locator('input[name="period_year"]').fill('2026');
        await pickSelectOption(page, dialog, 'Bulan', 'Februari');
        await pickSelectOption(page, dialog, 'Jenis run', 'Reguler');
        await dialog
            .locator('textarea[name="notes"]')
            .fill(`Penggajian Februari ${branch.name}`);

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('/api/payroll-runs') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as {
            data: Created & { status: string };
        };
        expect(body.data.ulid).toMatch(ULID);
        expect(body.data.status).toBe('draft');
        await expect(dialog).not.toBeVisible({ timeout: 10000 });
    });

    test('run THR meminta tanggal hari raya dan menyimpannya', async ({
        page,
    }) => {
        await login(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        await openId(page, '/hr/payroll-runs');

        await page
            .getByRole('button', { name: /Tambah/ })
            .first()
            .click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Penggajian' });
        await pickAsyncOption(page, dialog, 'Cabang', branch.name);
        await dialog.locator('input[name="period_year"]').fill('2026');
        await pickSelectOption(page, dialog, 'Bulan', 'Maret');
        await expect(dialog.getByText('Tanggal hari raya')).toHaveCount(0);
        await pickSelectOption(
            page,
            dialog,
            'Jenis run',
            'Tunjangan Hari Raya (THR)',
        );
        const holiday = dialog.getByLabel('Tanggal hari raya').first();
        await expect(holiday).toBeVisible();
        await holiday.fill('20/03/2026');
        await holiday.press('Tab');

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes('/api/payroll-runs') &&
                r.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as {
            data: Created & { holiday_date: string };
        };
        expect(body.data.holiday_date).toBe('2026-03-20');
    });

    test('ubah catatan run draf memakai tombol Perbarui dan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        const run = await createRun(page, branch.id, 4, `Awal ${suffix()}`);
        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');

        await rowActions(page, run.document_number);
        await page.getByRole('menuitem', { name: 'Edit', exact: true }).click();
        const dialog = page.getByRole('dialog', { name: 'Ubah Penggajian' });
        await expect(dialog).toBeVisible();
        await dialog
            .locator('textarea[name="notes"]')
            .fill('Catatan direvisi oleh HR');

        const saved = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}`) &&
                r.request().method() === 'PUT',
        );
        await dialog
            .getByRole('button', { name: 'Perbarui', exact: true })
            .click();
        const response = await saved;
        await expectResponseOk(response);
        const body = (await response.json()) as { data: { notes: string } };
        expect(body.data.notes).toBe('Catatan direvisi oleh HR');
    });

    test('hapus run draf lewat dialog konfirmasi dengan URL ULID', async ({
        page,
    }) => {
        await login(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        const run = await createRun(page, branch.id, 5, `Hapus ${suffix()}`);
        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');

        await rowActions(page, run.document_number);
        await page
            .getByRole('menuitem', { name: 'Delete', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog');
        await expect(confirm).toBeVisible();
        const deleted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}`) &&
                r.request().method() === 'DELETE',
        );
        await confirm.getByRole('button', { name: 'Hapus' }).click();
        await expectResponseOk(await deleted);
    });

    test('hitung run dari menu baris lewat StatusActionDialog lalu lihat detail dan ringkasan total', async ({
        page,
    }) => {
        await login(page);
        const { branch, employee } = await seedBranchWithEmployee(
            page,
            suffix(),
        );
        const run = await createRun(page, branch.id, 6, `Hitung ${suffix()}`);
        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');

        await rowActions(page, run.document_number);
        await page
            .getByRole('menuitem', { name: 'Hitung', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Hitung penggajian ini?',
        });
        await expect(confirm).toBeVisible();
        const calculated = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}/calculate`) &&
                r.request().method() === 'POST',
        );
        await confirm
            .getByRole('button', { name: 'Ya, hitung', exact: true })
            .click();
        await expectResponseOk(await calculated);
        await expect(confirm).not.toBeVisible({ timeout: 10000 });

        await rowActions(page, run.document_number);
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        const detail = page.getByRole('dialog', { name: 'Detail Penggajian' });
        await expect(detail).toBeVisible();
        await expect(
            detail.getByText('Dihitung', { exact: true }).first(),
        ).toBeVisible();
        await expect(detail.getByText('Total bersih')).toBeVisible();
        await expect(
            detail.getByText('PPh 21', { exact: true }).first(),
        ).toBeVisible();
        await expect(detail.getByText('BPJS perusahaan')).toBeVisible();
        await expect(detail.getByText('BPJS karyawan')).toBeVisible();
        await expect(detail.getByText(employee.name)).toBeVisible();
        // Slip dan CSV bank belum tersedia sebelum run disetujui.
        await expect(
            detail.getByRole('button', { name: 'Slip Gaji', exact: true }),
        ).toHaveCount(0);
        await expect(
            detail.getByRole('button', { name: 'Unduh CSV Bank' }),
        ).toHaveCount(0);
        // Banner informasi peninjauan konsultan pajak (U6).
        await expect(
            detail.getByText(
                'Coretax Bupot 21 menunggu peninjauan konsultan pajak (U6)',
            ),
        ).toBeVisible();
    });

    test('hitung dari detail, ajukan, lalu batalkan menutup detail', async ({
        page,
    }) => {
        await login(page);
        await ensureApprovalFlow(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        const run = await createRun(page, branch.id, 7, `Ajukan ${suffix()}`);
        await calculateRun(page, run);
        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');

        await rowActions(page, run.document_number);
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        const detail = page.getByRole('dialog', { name: 'Detail Penggajian' });
        await expect(detail).toBeVisible();

        await detail
            .getByRole('button', { name: 'Ajukan', exact: true })
            .click();
        const confirm = page.getByRole('alertdialog', {
            name: 'Ajukan penggajian ini untuk persetujuan?',
        });
        await expect(confirm).toBeVisible();
        const submitted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}/submit`) &&
                r.request().method() === 'POST',
        );
        await confirm
            .getByRole('button', { name: 'Ya, ajukan', exact: true })
            .click();
        await expectResponseOk(await submitted);
        await expect(confirm).not.toBeVisible({ timeout: 10000 });
        await expect(
            detail.getByText('Menunggu Persetujuan').first(),
        ).toBeVisible();

        await detail
            .getByRole('button', { name: 'Batalkan', exact: true })
            .click();
        const cancelConfirm = page.getByRole('alertdialog', {
            name: 'Batalkan penggajian ini?',
        });
        await expect(cancelConfirm).toBeVisible();
        const cancelled = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}/cancel`) &&
                r.request().method() === 'POST',
        );
        await cancelConfirm
            .getByRole('button', { name: 'Ya, batalkan', exact: true })
            .click();
        await expectResponseOk(await cancelled);
        // Batalkan menutup detail: run tidak lagi dapat dikerjakan.
        await expect(detail).not.toBeVisible({ timeout: 10000 });
    });

    test('run disetujui: slip gaji siap cetak, identitas masked, dan unduh CSV bank', async ({
        page,
    }) => {
        await login(page);
        await ensureApprovalFlow(page);
        const { branch, employee } = await seedBranchWithEmployee(
            page,
            suffix(),
        );
        const run = await createRun(page, branch.id, 8, `Slip ${suffix()}`);
        await calculateRun(page, run);
        const submitted = await sendJson(
            page,
            'POST',
            `/api/payroll-runs/${run.ulid}/submit`,
            {},
        );
        expect(submitted.status, JSON.stringify(submitted.json)).toBeLessThan(
            300,
        );
        await approveRunAsManager(page, run as Created & { id: number });

        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');
        await rowActions(page, run.document_number);
        await page.getByRole('menuitem', { name: 'View', exact: true }).click();
        const detail = page.getByRole('dialog', { name: 'Detail Penggajian' });
        await expect(detail).toBeVisible();
        // Cabang tampil sebagai nama (bukan "-") karena show() memuat relasi branch.
        await expect(
            detail.getByText(branch.name, { exact: true }),
        ).toBeVisible();
        await expect(
            detail.getByText('Disetujui', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            detail.getByRole('button', { name: 'Batalkan', exact: true }),
        ).toHaveCount(0);

        // Unduh CSV bank memakai request terautentikasi (URL ULID).
        const csv = page.waitForResponse(
            (r) =>
                r
                    .url()
                    .includes(
                        `/api/payroll-runs/${run.ulid}/bank-transfer-csv`,
                    ) && r.request().method() === 'GET',
        );
        const download = page.waitForEvent('download');
        await detail.getByRole('button', { name: 'Unduh CSV Bank' }).click();
        await expectResponseOk(await csv);
        expect((await download).suggestedFilename()).toContain(
            run.document_number,
        );

        // Slip gaji siap cetak: identitas masked tanpa izin lihat data sensitif penuh.
        const payslip = page.waitForResponse(
            (r) =>
                /\/api\/payroll-runs\/[^/]+\/items\/[^/]+\/payslip/.test(
                    r.url(),
                ) && r.request().method() === 'GET',
        );
        await detail
            .getByRole('button', { name: 'Slip Gaji', exact: true })
            .first()
            .click();
        const slip = page.getByRole('dialog', { name: 'Slip Gaji' });
        await expect(slip).toBeVisible();
        const payslipResponse = await payslip;
        await expectResponseOk(payslipResponse);
        expect(payslipResponse.url()).toMatch(
            new RegExp(
                `/api/payroll-runs/${run.ulid}/items/${ULID.source.replace(/^\^|\$$/g, '')}/payslip`,
                'i',
            ),
        );
        await expect(slip.getByTestId('payslip-body')).toContainText(
            employee.name,
        );
        await expect(slip.getByText('Gaji bersih diterima')).toBeVisible();
        await expect(
            slip.getByText('Penghasilan', { exact: true }),
        ).toBeVisible();
        await expect(slip.getByText('Gaji Pokok')).toBeVisible();
        await expect(
            slip.getByRole('button', { name: 'Cetak', exact: true }),
        ).toBeVisible();

        // Media cetak: hanya slip yang tampil; dialog detail run di belakangnya tidak ikut tercetak.
        // Dialog detail di-aria-hidden Radix saat slip terbuka, jadi diukur lewat CSS (display), bukan role.
        const behindSlip = page.locator(
            "[data-slot='dialog-content']:not([data-print-area='payslip'])",
        );
        await expect(behindSlip).toHaveCount(1);
        await expect(behindSlip).not.toHaveCSS('display', 'none');
        await page.emulateMedia({ media: 'print' });
        await expect(behindSlip).toHaveCSS('display', 'none');
        await expect(slip).toBeVisible();
        await expect(slip.getByTestId('payslip-body')).toBeVisible();
        await expect(slip).toHaveCSS('translate', 'none');
        const box = await slip.boundingBox();
        expect(box).not.toBeNull();
        expect(box!.x).toBeGreaterThanOrEqual(0);
        expect(box!.y).toBeGreaterThanOrEqual(0);
        await page.emulateMedia({ media: 'screen' });
        await expect(behindSlip).not.toHaveCSS('display', 'none');

        // Unduhan memakai PDF ber-kop dari server, bukan hasil cetak halaman.
        const pdfResponse = page.waitForResponse((r) =>
            r.url().endsWith('/payslip/pdf'),
        );
        const pdfDownload = page.waitForEvent('download');
        await slip
            .getByRole('button', { name: 'Unduh PDF', exact: true })
            .click();
        await expectResponseOk(await pdfResponse);
        expect((await pdfDownload).suggestedFilename()).toContain(
            run.document_number,
        );
    });

    test('kartu ponsel menampilkan run tanpa tabel dan ketukan membuka detail', async ({
        page,
    }) => {
        await login(page);
        const { branch } = await seedBranchWithEmployee(page, suffix());
        const run = await createRun(page, branch.id, 9, `Ponsel ${suffix()}`);
        await calculateRun(page, run);
        await page.setViewportSize({ width: 390, height: 844 });
        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');

        const card = page
            .getByTestId('mobile-card')
            .filter({ hasText: run.document_number });
        await expect(card).toBeVisible();
        await expect(page.locator('table')).toHaveCount(0);
        await expect(card.getByTestId('mobile-card-title')).toContainText(
            run.document_number,
        );
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);

        await card.click();
        await expect(
            page.getByRole('dialog', { name: 'Detail Penggajian' }),
        ).toBeVisible();
    });

    test('kartu ponsel run disetujui tidak menawarkan Edit dan Delete, run terhitung tetap Edit', async ({
        page,
    }) => {
        await login(page);
        const { run: approved } = await createApprovedRun(
            page,
            10,
            `Kunci ${suffix()}`,
        );
        const { branch } = await seedBranchWithEmployee(page, suffix());
        const open = await createRun(
            page,
            branch.id,
            11,
            `Terbuka ${suffix()}`,
        );
        await calculateRun(page, open);
        await page.setViewportSize({ width: 390, height: 844 });
        await openId(page, '/hr/payroll-runs');

        await searchTable(page, approved.document_number, '/api/payroll-runs');
        const lockedCard = page
            .getByTestId('mobile-card')
            .filter({ hasText: approved.document_number });
        await expect(lockedCard).toBeVisible();
        await lockedCard.getByRole('button', { name: 'Aksi' }).click();
        await expect(
            page.getByRole('menuitem', { name: 'View', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('menuitem', { name: 'Edit', exact: true }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('menuitem', { name: 'Delete', exact: true }),
        ).toHaveCount(0);
        await page.keyboard.press('Escape');

        await searchTable(page, open.document_number, '/api/payroll-runs');
        const openCard = page
            .getByTestId('mobile-card')
            .filter({ hasText: open.document_number });
        await expect(openCard).toBeVisible();
        await openCard.getByRole('button', { name: 'Aksi' }).click();
        await expect(
            page.getByRole('menuitem', { name: 'Edit', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('menuitem', { name: 'Delete', exact: true }),
        ).toHaveCount(0);
    });

    test('menu baris desktop run diposting: Tandai dibayar membuka dialog buku besar, bukan konfirmasi ya/tidak', async ({
        page,
    }) => {
        await login(page);
        const { run } = await createApprovedRun(page, 2, `Baris ${suffix()}`);
        const posted = await sendJson(
            page,
            'POST',
            `/api/payroll-runs/${run.ulid}/post`,
            {},
        );
        expect(posted.status, JSON.stringify(posted.json)).toBeLessThan(300);

        await openId(page, '/hr/payroll-runs');
        await searchTable(page, run.document_number, '/api/payroll-runs');
        await rowActions(page, run.document_number);
        await page
            .getByRole('menuitem', { name: 'Tandai dibayar', exact: true })
            .click();

        const payDialog = page.getByRole('dialog', {
            name: 'Tandai penggajian ini sebagai dibayar?',
        });
        await expect(payDialog).toBeVisible();
        await expect(
            payDialog.getByText('Tanggal pembayaran', { exact: true }),
        ).toBeVisible();
        await expect(
            payDialog.getByRole('combobox', {
                name: 'Akun kas atau bank',
                exact: true,
            }),
        ).toBeVisible();
        await expect(
            page.getByRole('alertdialog', {
                name: 'Tandai penggajian ini sebagai dibayar?',
            }),
        ).toHaveCount(0);

        await payDialog
            .getByRole('button', { name: 'Batal', exact: true })
            .click();
        await expect(payDialog).not.toBeVisible({ timeout: 10000 });
    });

    test('run disetujui: posting ke GL, tandai dibayar, lalu balik', async ({
        page,
    }) => {
        await login(page);
        // Periode Januari: tanggal jurnal (akhir bulan) sudah lewat, sehingga tanggal pembalikan
        // bawaan (hari ini) tidak lebih awal dari jurnal asli.
        const { run } = await createApprovedRun(page, 1, `GL ${suffix()}`);
        const cash = await apiGet<{ data: Array<{ name: string }> }>(
            page,
            '/api/accounts?is_active=1&type=asset&is_cash_flow=1&postable=1&per_page=1',
        );
        expect(cash.data.length, 'akun kas/bank demo tersedia').toBeGreaterThan(
            0,
        );
        const cashName = cash.data[0].name;

        const detail = await openRunDetail(page, run);
        await expect(
            detail.getByRole('button', { name: 'Tandai dibayar', exact: true }),
        ).toHaveCount(0);

        // Posting ke GL dari run disetujui.
        await detail
            .getByRole('button', { name: 'Posting ke GL', exact: true })
            .click();
        const postConfirm = page.getByRole('alertdialog', {
            name: 'Posting penggajian ini ke buku besar?',
        });
        await expect(postConfirm).toBeVisible();
        const posted = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}/post`) &&
                r.request().method() === 'POST',
        );
        await postConfirm
            .getByRole('button', { name: 'Ya, posting ke GL', exact: true })
            .click();
        await expectResponseOk(await posted);
        await expect(postConfirm).not.toBeVisible({ timeout: 10000 });
        await expect(
            detail.getByText('Diposting', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            detail.getByRole('button', { name: 'Posting ke GL', exact: true }),
        ).toHaveCount(0);

        // Tandai dibayar: tanggal + akun kas/bank aktif.
        await detail
            .getByRole('button', { name: 'Tandai dibayar', exact: true })
            .click();
        const payDialog = page.getByRole('dialog', {
            name: 'Tandai penggajian ini sebagai dibayar?',
        });
        await expect(payDialog).toBeVisible();
        await pickAsyncOption(page, payDialog, 'Akun kas atau bank', cashName);
        const paid = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}/pay`) &&
                r.request().method() === 'POST',
        );
        await payDialog
            .getByRole('button', { name: 'Tandai dibayar', exact: true })
            .click();
        await expectResponseOk(await paid);
        await expect(payDialog).not.toBeVisible({ timeout: 10000 });
        await expect(
            detail.getByText('Dibayar', { exact: true }).first(),
        ).toBeVisible();

        // Balik: tanggal + alasan wajib.
        await detail
            .getByRole('button', { name: 'Balik', exact: true })
            .click();
        const reverseDialog = page.getByRole('dialog', {
            name: 'Balik penggajian ini?',
        });
        await expect(reverseDialog).toBeVisible();
        await reverseDialog
            .getByRole('button', { name: 'Balik run', exact: true })
            .click();
        await expect(
            reverseDialog.getByText('Masukkan alasan minimal 3 karakter.'),
        ).toBeVisible();
        await reverseDialog
            .locator('textarea[name="reason"]')
            .fill('Salah periode penggajian');
        const reversed = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/payroll-runs/${run.ulid}/reverse`) &&
                r.request().method() === 'POST',
        );
        await reverseDialog
            .getByRole('button', { name: 'Balik run', exact: true })
            .click();
        await expectResponseOk(await reversed);
        await expect(reverseDialog).not.toBeVisible({ timeout: 10000 });
        await expect(
            detail.getByText('Dibalik', { exact: true }).first(),
        ).toBeVisible();
        await expect(
            detail.getByRole('button', { name: 'Balik', exact: true }),
        ).toHaveCount(0);
    });
});
