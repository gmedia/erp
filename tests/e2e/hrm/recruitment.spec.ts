import {
    expect,
    test,
    type APIRequestContext,
    type Page,
} from '@playwright/test';

import { login } from '../helpers';

const VACANCIES_ROUTE = '/hr/recruitment/vacancies';
const APPLICANTS_ROUTE = '/hr/recruitment/applicants';

function uniqueToken(prefix: string): string {
    return `${prefix}${Date.now().toString(36).toUpperCase()}${Math.random().toString(36).slice(2, 6).toUpperCase()}`;
}

async function openAs(page: Page, route: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(route);
}

async function apiHeaders(page: Page): Promise<Record<string, string>> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));

    if (!token) {
        throw new Error('api_token tidak ada di localStorage');
    }

    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

async function createVacancy(
    api: APIRequestContext,
    headers: Record<string, string>,
    code: string,
): Promise<{ id: number; ulid: string }> {
    const response = await api.post('/api/job-vacancies', {
        headers,
        data: {
            code,
            title: `Staf ${code}`,
            employment_type: 'permanent',
            headcount: 1,
        },
    });
    expect(response.status()).toBe(201);

    const body = (await response.json()) as {
        data: { id: number; ulid: string };
    };

    return body.data;
}

test.describe('Recruitment (T6D-PR2)', () => {
    test('membuka lowongan kerja dari submenu Rekrutmen di sidebar', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openAs(page, '/dashboard');

        const sidebar = page.locator('[data-sidebar="sidebar"]').first();
        await expect(sidebar).toBeVisible();

        await sidebar
            .getByRole('button', { name: 'SDM & Penggajian', exact: true })
            .click();
        await sidebar
            .getByRole('button', { name: 'Rekrutmen', exact: true })
            .click();

        const vacanciesLink = sidebar.getByRole('link', {
            name: 'Lowongan Kerja',
            exact: true,
        });
        await expect(vacanciesLink).toBeVisible();
        await vacanciesLink.click();

        await expect(page).toHaveURL(/\/hr\/recruitment\/vacancies/);
        await expect(vacanciesLink).toHaveAttribute('data-active', 'true');
        await expect(
            page.getByRole('heading', { name: 'Lowongan Kerja', exact: true }),
        ).toBeVisible();
    });

    test('membuat lowongan lalu membukanya lewat aksi status', async ({
        page,
    }) => {
        await openAs(page, VACANCIES_ROUTE);
        await expect(
            page.getByRole('heading', { name: 'Lowongan Kerja', exact: true }),
        ).toBeVisible();

        const code = uniqueToken('LWG');
        const title = `Staf Akuntansi ${code}`;

        await page
            .getByRole('button', { name: 'Tambah Lowongan', exact: true })
            .click();
        const dialog = page.getByRole('dialog');
        await dialog.getByLabel('Kode', { exact: true }).fill(code);
        await dialog.getByLabel('Judul', { exact: true }).fill(title);
        await dialog.getByLabel('Kebutuhan orang', { exact: true }).fill('2');
        await dialog
            .getByRole('button', { name: 'Simpan', exact: true })
            .click();

        await expect(page.getByText('Berhasil disimpan.')).toBeVisible();

        const row = page.getByRole('row').filter({ hasText: code });
        await expect(row).toBeVisible();
        await expect(row.getByText('Draf', { exact: true })).toBeVisible();

        await row.getByRole('button', { name: 'Aksi', exact: true }).click();
        await page
            .getByRole('menuitem', { name: 'Buka lowongan', exact: true })
            .click();

        await expect(
            page.getByText('Status lowongan diperbarui.'),
        ).toBeVisible();
        await expect(
            page
                .getByRole('row')
                .filter({ hasText: code })
                .getByText('Dibuka', { exact: true }),
        ).toBeVisible();
    });

    test('menambah pelamar, memindahkan tahap, lalu mengkonversi menjadi karyawan', async ({
        page,
    }) => {
        await openAs(page, VACANCIES_ROUTE);
        await expect(
            page.getByRole('heading', { name: 'Lowongan Kerja', exact: true }),
        ).toBeVisible();

        const headers = await apiHeaders(page);
        const code = uniqueToken('LWA');
        const vacancy = await createVacancy(page.request, headers, code);

        const applicantName = `Pelamar ${code}`;
        const applicantEmail = `${code.toLowerCase()}@example.com`;

        const created = await page.request.post('/api/job-applicants', {
            headers,
            data: {
                job_vacancy_id: vacancy.id,
                name: applicantName,
                email: applicantEmail,
            },
        });
        expect(
            created.ok(),
            `POST /api/job-applicants gagal: ${created.status()}`,
        ).toBeTruthy();
        expect(created.status()).toBe(201);

        await page.goto(APPLICANTS_ROUTE);
        await expect(
            page.getByRole('heading', { name: 'Pelamar', exact: true }),
        ).toBeVisible();

        const applicantRow = page
            .getByRole('row')
            .filter({ hasText: applicantName });
        await expect(applicantRow).toBeVisible();
        await applicantRow
            .getByRole('button', { name: applicantName, exact: true })
            .click();

        const detail = page.getByRole('dialog', { name: applicantName });
        await expect(detail).toBeVisible();

        const moveToScreening = detail.getByRole('button', {
            name: 'Pindah ke Seleksi berkas',
            exact: true,
        });
        await expect(moveToScreening).toBeEnabled();
        const transition = page.waitForResponse(
            (res) =>
                res.request().method() === 'POST' &&
                res.url().includes('/transition'),
        );
        await moveToScreening.click();
        const transitionRes = await transition;
        expect(
            transitionRes.ok(),
            `transition gagal: ${transitionRes.status()}`,
        ).toBeTruthy();
        await expect(
            page.getByText('Pelamar dipindahkan ke Seleksi berkas.'),
        ).toBeVisible();

        const convertButton = detail.getByRole('button', {
            name: 'Konversi menjadi Karyawan',
            exact: true,
        });
        await expect(convertButton).toBeEnabled();
        await convertButton.click();

        const confirm = page.getByRole('alertdialog');
        await expect(
            confirm.getByText('Konversi pelamar menjadi karyawan?'),
        ).toBeVisible();

        const convert = page.waitForResponse(
            (res) =>
                res.request().method() === 'POST' &&
                res.url().includes('/convert'),
        );
        await confirm
            .getByRole('button', {
                name: 'Konversi menjadi Karyawan',
                exact: true,
            })
            .click();
        const convertRes = await convert;
        expect(
            convertRes.ok(),
            `convert gagal: ${convertRes.status()}`,
        ).toBeTruthy();

        await expect(
            page.getByText('Pelamar berhasil dikonversi menjadi karyawan.'),
        ).toBeVisible();
        await expect(
            page.getByTestId('applicant-converted-employee'),
        ).toBeVisible();
    });
});
