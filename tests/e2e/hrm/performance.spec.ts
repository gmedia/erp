import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

type ApiSeed = {
    appraisalUlid: string;
    indicatorId: number;
    cycleUlid: string;
    cycleName: string;
    employeeId: number;
    employeeName: string;
    kpiCode: string;
};

async function seedPerformanceData(page: Page): Promise<ApiSeed> {
    return page.evaluate(async () => {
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

        const call = async (
            method: string,
            url: string,
            body?: unknown,
        ): Promise<Record<string, unknown>> => {
            const response = await fetch(url, {
                method,
                headers,
                body: body === undefined ? undefined : JSON.stringify(body),
            });
            const json = (await response.json().catch(() => ({}))) as Record<
                string,
                unknown
            >;

            if (!response.ok) {
                throw new Error(
                    `${method} ${url} ${response.status}: ${JSON.stringify(json).slice(0, 300)}`,
                );
            }

            return json;
        };

        const stamp = Date.now().toString(36).toUpperCase();
        const kpiCode = `KPI-${stamp}`;
        const cycleName = `Siklus Penilaian ${stamp}`;

        const me = (await call('GET', '/api/me')) as {
            user: { id: number };
            employee?: { id: number } | null;
        };
        const loggedInEmployeeId = me.employee?.id ?? null;

        const employees = (await call('GET', '/api/employees?per_page=50')) as {
            data: Array<{ id: number; name: string }>;
        };
        const employee = employees.data.find(
            (row) => row.id !== loggedInEmployeeId,
        );

        if (!employee) {
            throw new Error(
                'no non-self employee available for appraisal seed',
            );
        }

        const existing = (await call(
            'GET',
            '/api/kpi-indicators?per_page=100',
        )) as {
            data: Array<{ ulid: string; is_active: boolean }>;
        };

        for (const row of existing.data.filter((item) => item.is_active)) {
            await call('PUT', `/api/kpi-indicators/${row.ulid}`, {
                is_active: false,
            });
        }

        const indicator = (await call('POST', '/api/kpi-indicators', {
            code: kpiCode,
            name: 'Ketepatan Waktu Penyelesaian',
            weight: '100',
            max_score: '100',
            is_active: true,
        })) as { data: { id: number } };

        const cycle = (await call('POST', '/api/appraisal-cycles', {
            name: cycleName,
            period_start: '2026-01-01',
            period_end: '2026-12-31',
        })) as { data: { id: number; ulid: string } };

        await call('POST', `/api/appraisal-cycles/${cycle.data.ulid}/activate`);

        const appraisal = (await call('POST', '/api/employee-appraisals', {
            appraisal_cycle_id: cycle.data.id,
            employee_id: employee.id,
            reviewer_user_id: me.user.id,
        })) as { data: { ulid: string } };

        return {
            appraisalUlid: appraisal.data.ulid,
            indicatorId: indicator.data.id,
            cycleUlid: cycle.data.ulid,
            cycleName,
            employeeId: employee.id,
            employeeName: employee.name,
            kpiCode,
        };
    });
}

test.describe('HRM performance appraisal', () => {
    test('creates a cycle, activates it, and records a KPI score', async ({
        page,
    }) => {
        await login(page);

        const seed = await seedPerformanceData(page);

        await page.goto('/hrm/appraisal-cycles');
        await expect(
            page.getByRole('heading', { name: 'Appraisal Cycles' }),
        ).toBeVisible();
        await expect(page.getByText(seed.cycleName).first()).toBeVisible();
        await expect(
            page.getByText('Active', { exact: true }).first(),
        ).toBeVisible();

        await page.goto('/hrm/kpi-indicators');
        await expect(
            page.getByRole('heading', { name: 'KPI Indicators' }),
        ).toBeVisible();
        await expect(page.getByText(seed.kpiCode).first()).toBeVisible();

        await page.goto('/hrm/employee-appraisals');
        await expect(
            page.getByRole('heading', { name: 'Employee Appraisals' }),
        ).toBeVisible();
    });

    test('scores, submits, and calibrates an appraisal', async ({ page }) => {
        await login(page);

        const seed = await seedPerformanceData(page);

        const listLoaded = page.waitForResponse(
            (response) =>
                response.url().includes('/api/employee-appraisals') &&
                response.request().method() === 'GET' &&
                response.ok(),
        );
        await page.goto('/hrm/employee-appraisals');
        await listLoaded;
        await expect(
            page.getByRole('heading', { name: 'Employee Appraisals' }),
        ).toBeVisible();
        await expect(page.getByText(seed.employeeName).first()).toBeVisible();

        await page
            .getByRole('row')
            .filter({ hasText: seed.employeeName })
            .getByRole('button', { name: /^(Aksi|Actions)$/ })
            .first()
            .click();
        await page.getByRole('menuitem', { name: /^(Skor|Score)$/ }).click();

        const scoreInput = page.getByLabel(`Score ${seed.kpiCode}`);
        await scoreInput.fill('100');
        await expect(page.getByText('Total (live): 100')).toBeVisible();

        await page.getByRole('button', { name: 'Save scores' }).click();
        await expect(page.getByText('Saved.').first()).toBeVisible();

        await page.getByRole('button', { name: 'Submit' }).last().click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Submit' })
            .click();
        await expect(page.getByText('Submitted').first()).toBeVisible();

        await page.getByRole('button', { name: 'Calibrate' }).last().click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Calibrate' })
            .click();
        await expect(page.getByText('Calibrated').first()).toBeVisible();

        await page.getByRole('button', { name: 'Finalize' }).last().click();
        await page
            .getByRole('alertdialog')
            .getByRole('button', { name: 'Finalize' })
            .click();
        await expect(page.getByText('Finalized').first()).toBeVisible();
    });
});
