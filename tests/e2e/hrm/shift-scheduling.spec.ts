import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

type SeedContext = {
    shiftId: number;
    shiftName: string;
    employeeIds: number[];
    employees: { id: number; branchId: number }[];
};

async function loadSeedContext(page: Page): Promise<SeedContext> {
    return page.evaluate(async () => {
        const token = localStorage.getItem('api_token') ?? '';
        const activeCompany = localStorage.getItem('active_company_id');
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            Authorization: `Bearer ${token}`,
        };

        if (activeCompany) {
            headers['X-Company-Id'] = activeCompany;
        }

        const shiftsResponse = await fetch('/api/work-shifts?per_page=100', {
            headers,
        });
        const shifts = await shiftsResponse.json();

        if (!shiftsResponse.ok || !Array.isArray(shifts.data)) {
            throw new Error(
                `work-shifts ${shiftsResponse.status}: ${JSON.stringify(shifts).slice(0, 300)}`,
            );
        }

        if (shifts.data.length === 0) {
            throw new Error('work-shifts seed missing');
        }

        const employeesResponse = await fetch('/api/employees?per_page=100', {
            headers,
        });
        const employees = await employeesResponse.json();

        if (!employeesResponse.ok || !Array.isArray(employees.data)) {
            throw new Error(
                `employees ${employeesResponse.status}: ${JSON.stringify(employees).slice(0, 300)}`,
            );
        }

        const employeeRows = employees.data
            .filter(
                (row: {
                    user_id: number | null;
                    current_employment: { branch_id: number | null } | null;
                }) =>
                    row.user_id === null &&
                    row.current_employment?.branch_id != null,
            )
            .slice(0, 2)
            .map(
                (row: {
                    id: number;
                    current_employment: { branch_id: number };
                }) => ({
                    id: Number(row.id),
                    branchId: Number(row.current_employment.branch_id),
                }),
            );

        return {
            shiftId: Number(shifts.data[0].id),
            shiftName: String(shifts.data[0].name),
            employeeIds: employeeRows.map((row) => row.id),
            employees: employeeRows,
        };
    });
}

async function createPatternViaApi(
    page: Page,
    name: string,
    shiftId: number,
): Promise<string> {
    return page.evaluate(
        async ({ name, shiftId }) => {
            const token = localStorage.getItem('api_token') ?? '';
            const activeCompany = localStorage.getItem('active_company_id');
            const headers: Record<string, string> = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${token}`,
            };

            if (activeCompany) {
                headers['X-Company-Id'] = activeCompany;
            }

            const response = await fetch('/api/shift-patterns', {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    name,
                    cycle_days: 2,
                    is_active: true,
                    pattern: [
                        { day: 1, is_off: false, work_shift_id: shiftId },
                        { day: 2, is_off: true, work_shift_id: null },
                    ],
                }),
            });

            if (!response.ok) {
                throw new Error(
                    `pattern ${response.status}: ${(await response.text()).slice(0, 300)}`,
                );
            }

            const body = await response.json();

            return String(body.data.ulid);
        },
        { name, shiftId },
    );
}

/**
 * Tanggal unik per run (hari di masa depan, di luar rentang data demo),
 * sehingga pengajuan pending dari run sebelumnya tidak pernah bentrok
 * (`swap_duplicate_pending`) dan tidak terdorong keluar halaman 1.
 */
function uniqueSwapWorkDate(suffix: number): string {
    const base = Date.UTC(2031, 0, 1);
    const offsetDays = suffix % 3650;
    return new Date(base + offsetDays * 86_400_000).toISOString().slice(0, 10);
}

/**
 * Absensi harian pemohon dan target pada `workDate`. Persetujuan tukar shift
 * menukar `work_shift_id` pada kedua baris absensi, jadi tanpa baris ini
 * backend menolak approve dengan 422 `swap_attendance_missing`.
 * Duplikat (employee_id, attendance_date) dari run sebelumnya dianggap sukses.
 */
async function ensureAttendanceViaApi(
    page: Page,
    input: {
        employees: { id: number; branchId: number }[];
        shiftId: number;
        workDate: string;
    },
): Promise<void> {
    await page.evaluate(async ({ employees, shiftId, workDate }) => {
        const token = localStorage.getItem('api_token') ?? '';
        const activeCompany = localStorage.getItem('active_company_id');
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            Authorization: `Bearer ${token}`,
        };

        if (activeCompany) {
            headers['X-Company-Id'] = activeCompany;
        }

        for (const employee of employees) {
            const response = await fetch('/api/attendance-records', {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    employee_id: employee.id,
                    branch_id: employee.branchId,
                    attendance_date: workDate,
                    work_shift_id: shiftId,
                    status: 'present',
                }),
            });

            // 422 = duplikat (employee_id, attendance_date) dari run sebelumnya.
            if (!response.ok && response.status !== 422) {
                throw new Error(
                    `attendance ${response.status}: ${(await response.text()).slice(0, 300)}`,
                );
            }
        }
    }, input);
}

/**
 * Membuat pengajuan tukar shift via API dan memastikan respons 2xx.
 * Pengajuan pending pemohon pada tanggal yang sama dibatalkan dulu
 * (backend menolak duplikat pending dengan 422).
 */
async function createPendingSwapViaApi(
    page: Page,
    input: {
        requesterEmployeeId: number;
        targetEmployeeId: number;
        shiftId: number;
        workDate: string;
        reason: string;
    },
): Promise<{ ulid: string }> {
    return page.evaluate(
        async ({ payload }) => {
            const token = localStorage.getItem('api_token') ?? '';
            const activeCompany = localStorage.getItem('active_company_id');
            const headers: Record<string, string> = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${token}`,
            };

            if (activeCompany) {
                headers['X-Company-Id'] = activeCompany;
            }

            const listResponse = await fetch(
                '/api/shift-swap-requests?per_page=100&status=pending',
                { headers },
            );

            if (!listResponse.ok) {
                throw new Error(
                    `swap list ${listResponse.status}: ${(await listResponse.text()).slice(0, 300)}`,
                );
            }

            const list = await listResponse.json();
            const stale = (list.data ?? []).filter(
                (row: {
                    status: string;
                    work_date: string;
                    requester_employee_id: number;
                }) =>
                    row.status === 'pending' &&
                    String(row.work_date).slice(0, 10) === payload.workDate &&
                    Number(row.requester_employee_id) ===
                        payload.requesterEmployeeId,
            );

            for (const row of stale) {
                const del = await fetch(
                    `/api/shift-swap-requests/${row.ulid ?? row.id}`,
                    { method: 'DELETE', headers },
                );

                if (!del.ok && del.status !== 404) {
                    throw new Error(
                        `swap cancel ${del.status}: ${(await del.text()).slice(0, 300)}`,
                    );
                }
            }

            const response = await fetch('/api/shift-swap-requests', {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    requester_employee_id: payload.requesterEmployeeId,
                    target_employee_id: payload.targetEmployeeId,
                    work_date: payload.workDate,
                    requester_shift_id: payload.shiftId,
                    target_shift_id: payload.shiftId,
                    reason: payload.reason,
                }),
            });

            if (!response.ok) {
                throw new Error(
                    `swap ${response.status}: ${(await response.text()).slice(0, 300)}`,
                );
            }

            const body = await response.json();

            return { ulid: String(body.data.ulid) };
        },
        { payload: input },
    );
}

test.describe('HRM shift scheduling UI', () => {
    test.beforeEach(async ({ page }) => {
        await login(page);
    });

    test('creates a shift pattern from the cycle editor', async ({ page }) => {
        const seed = await loadSeedContext(page);
        const suffix = `${Date.now()}`.slice(-6);
        const patternName = `Pola Uji ${suffix}`;

        await page.goto('/hrm/shift-patterns');

        await expect(
            page.getByRole('heading', { name: /Pola Shift|Shift Patterns/ }),
        ).toBeVisible();

        await page
            .getByRole('button', { name: /Tambah pola|Add pattern/ })
            .click();

        await page.getByLabel(/Nama pola|Pattern name/).fill(patternName);
        await page.getByLabel(/Panjang siklus|Cycle length/).fill('2');

        const dialog = page.getByRole('dialog');

        const dayShiftSelects = dialog.getByRole('combobox');
        await expect(dayShiftSelects).toHaveCount(2);

        for (let index = 0; index < 2; index += 1) {
            await dayShiftSelects.nth(index).click();
            await page
                .getByRole('option', { name: seed.shiftName })
                .first()
                .click();
        }

        await dialog.getByRole('button', { name: /^(Simpan|Save)$/ }).click();

        await expect(
            page.getByText(/Pola shift disimpan|Shift pattern saved/),
        ).toBeVisible();

        await expect(
            page.getByRole('cell', { name: patternName }),
        ).toBeVisible();

        expect(seed.shiftId).toBeGreaterThan(0);
    });

    test('generates rotations for employees over a cycle', async ({ page }) => {
        const seed = await loadSeedContext(page);
        const suffix = `${Date.now()}`.slice(-6);
        const patternName = `Rotasi Uji ${suffix}`;
        await createPatternViaApi(page, patternName, seed.shiftId);

        await page.goto('/hrm/shift-rotations');

        await expect(
            page.getByRole('heading', { name: /Rotasi Shift|Shift Rotations/ }),
        ).toBeVisible();

        await page.getByRole('combobox').first().click();
        await page.getByRole('option', { name: patternName }).click();

        await page
            .getByLabel(/Karyawan \(ID|Employees \(IDs/)
            .fill(seed.employeeIds.join(','));
        await expect(
            page.locator(
                'input[type="date"], input[type="datetime-local"], input[type="month"]',
            ),
        ).toHaveCount(0);
        const startDate = page.getByRole('textbox', {
            name: /Tanggal mulai|Start date/,
        });
        await expect(startDate).toBeVisible();
        await expect(
            page
                .getByRole('button', { name: /Tanggal mulai|Start date/ })
                .filter({ has: page.locator('svg.lucide-calendar') }),
        ).toBeVisible();
        await startDate.fill('2026-01-05');
        await page.getByLabel(/Jumlah siklus|Number of cycles/).fill('1');

        await expect(
            page.getByRole('heading', { name: /Pratinjau|Preview/ }),
        ).toBeVisible();

        const generate = page
            .getByRole('button', { name: /^(Buat rotasi|Generate rotations)$/ })
            .first();

        await expect(generate).toBeEnabled();
        await generate.click();

        await expect(
            page.getByText(/Rotasi dibuat|Rotations generated/),
        ).toBeVisible();
    });

    test('approves a pending shift swap request', async ({ page }) => {
        const seed = await loadSeedContext(page);

        expect(seed.employeeIds).toHaveLength(2);

        const suffix = Date.now();
        const swapReason = `Tukar uji ${suffix}`;
        const workDate = uniqueSwapWorkDate(suffix);
        await ensureAttendanceViaApi(page, {
            employees: seed.employees,
            shiftId: seed.shiftId,
            workDate,
        });
        await createPendingSwapViaApi(page, {
            requesterEmployeeId: seed.employeeIds[0],
            targetEmployeeId: seed.employeeIds[1],
            shiftId: seed.shiftId,
            workDate,
            reason: swapReason,
        });

        await page.goto('/hrm/shift-swaps');

        await expect(
            page.getByRole('heading', {
                name: /Pengajuan Tukar Shift|Shift Swap Requests/,
            }),
        ).toBeVisible();

        await page.getByRole('combobox').first().click();
        await page
            .getByRole('option', { name: /^(Menunggu|Pending)$/ })
            .click();

        const row = page
            .getByRole('row')
            .filter({ hasText: swapReason })
            .filter({ hasText: workDate });

        await expect(row).toBeVisible({ timeout: 15_000 });
        await row.getByRole('button', { name: /^(Setujui|Approve)$/ }).click();

        const dialog = page.getByRole('dialog');
        await expect(dialog).toBeVisible();
        const approveResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                /\/api\/shift-swap-requests\/[^/]+\/approve$/.test(
                    new URL(response.url()).pathname,
                ),
        );
        await dialog
            .getByRole('button', { name: /^(Setujui|Approve)$/ })
            .click();

        const approved = await approveResponse;
        expect(
            approved.status(),
            `approve body: ${(await approved.text()).slice(0, 400)}`,
        ).toBe(200);

        await expect(
            page.getByText(/Pengajuan disetujui|Request approved/i),
        ).toBeVisible();

        await page.getByRole('combobox').first().click();
        await page
            .getByRole('option', { name: /^(Semua status|All statuses)$/ })
            .click();

        const decidedRow = page
            .getByRole('row')
            .filter({ hasText: swapReason })
            .filter({ hasText: workDate });

        await expect(decidedRow.getByText(/Disetujui|Approved/)).toBeVisible({
            timeout: 15_000,
        });
    });
});
