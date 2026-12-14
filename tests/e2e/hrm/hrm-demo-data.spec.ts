import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

/*
 * Smoke data demo HRM talent (T6D-PR8, #1398). Memastikan data yang ditanam `DemoAdvancedHrmSeeder`
 * tampil di halaman yang sudah ada. Alur tulis (buat, buka, kalibrasi, setujui) sudah dicakup
 * recruitment.spec.ts, performance.spec.ts, dan shift-scheduling.spec.ts; berkas ini tidak mengulanginya.
 *
 * Biometrik belum punya antarmuka, sehingga dicek lewat API (perangkat terlihat, token tidak bocor).
 */

const VACANCY_CODE = 'LOW-2027-001';
const VACANCY_TITLE = 'Staf Akuntansi';
const CYCLE_NAME = 'Penilaian Semester II 2027';
const SHIFT_PATTERN_NAME = 'Rotasi Pabrik 3 Shift';
const SWAP_REASON = 'Ada keperluan keluarga pada sore hari.';
const BIOMETRIC_DEVICE_SERIAL = 'ZK-DEMO-LOBBY-01';

async function openAs(page: Page, route: string): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page);
    await page.goto(route);
}

async function apiGet(page: Page, path: string): Promise<unknown> {
    return page.evaluate(async (url) => {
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

        const response = await fetch(url, { headers });

        return { status: response.status, body: await response.json() };
    }, path);
}

test.describe('Data demo HRM talent (T6D-PR8)', () => {
    test('lowongan demo tampil di daftar rekrutmen', async ({ page }) => {
        await openAs(page, '/hr/recruitment/vacancies');

        await expect(
            page.getByRole('heading', { name: 'Lowongan Kerja', exact: true }),
        ).toBeVisible();

        const row = page.getByRole('row').filter({ hasText: VACANCY_CODE });
        await expect(row).toBeVisible();
        await expect(row.getByText(VACANCY_TITLE, { exact: false })).toBeVisible();
    });

    test('pelamar demo tampil di daftar pelamar', async ({ page }) => {
        await openAs(page, '/hr/recruitment/applicants');

        await expect(
            page.getByRole('row').filter({ hasText: 'nurul.hidayati@example.com' }),
        ).toBeVisible();
    });

    test('siklus penilaian demo aktif tampil', async ({ page }) => {
        await openAs(page, '/hrm/appraisal-cycles');

        const row = page.getByRole('row').filter({ hasText: CYCLE_NAME });
        await expect(row).toBeVisible();
    });

    test('pola shift demo tampil di daftar pola', async ({ page }) => {
        await openAs(page, '/hrm/shift-patterns');

        await expect(
            page.getByRole('row').filter({ hasText: SHIFT_PATTERN_NAME }),
        ).toBeVisible();
    });

    test('pengajuan tukar shift demo yang menunggu tampil', async ({ page }) => {
        await openAs(page, '/hrm/shift-swaps');

        await expect(
            page.getByRole('row').filter({ hasText: SWAP_REASON }),
        ).toBeVisible();
    });

    test('perangkat biometrik demo ada, tanpa token atau template di respons', async ({
        page,
    }) => {
        await login(page);

        const result = (await apiGet(page, '/api/biometric-devices?per_page=50')) as {
            status: number;
            body: { data: Array<{ serial_number: string }> };
        };

        expect(result.status).toBe(200);
        expect(result.body.data.map((device) => device.serial_number)).toContain(
            BIOMETRIC_DEVICE_SERIAL,
        );

        const serialized = JSON.stringify(result.body);
        expect(serialized).not.toContain('token_hash');
        expect(serialized).not.toContain('template');
        expect(serialized).not.toContain('fingerprint');
    });
});
