import { expect, type Locator, type Page, test } from '@playwright/test';
import { mkdirSync } from 'node:fs';

/**
 * E2E Proyek & WBS (T4C-PR4, #1086).
 *
 * Setiap test MANDIRI: proyek dibuat sendiri (UI atau API) dengan nama unik, tidak
 * bergantung pada urutan/data test lain. URL API/SPA memakai `ulid` (Rule 10);
 * dialog di-scope dengan `getByRole('dialog', { name })`; cabang dipilih dari opsi
 * pertama yang tersedia (tanpa nama cabang hard-coded).
 */

const TOKEN_KEY = 'api_token';
const SHOTS_DIR = process.env.E2E_SHOTS_DIR;

function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

function uniqueName(prefix: string): string {
    return `${prefix} ${Date.now()}-${Math.floor(Math.random() * 1e6)}`;
}

async function useIndonesian(page: Page, appearance?: 'dark'): Promise<void> {
    await page.addInitScript((mode) => {
        localStorage.setItem('app_locale', 'id');
        if (mode) localStorage.setItem('appearance', mode);
    }, appearance);
}

async function adminToken(page: Page): Promise<string> {
    await page.goto('/projects');
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

async function createProjectViaApi(
    page: Page,
    token: string,
    name: string,
): Promise<{ ulid: string; project_number: string }> {
    const me = await page.request.get('/api/me', { headers: bearer(token) });
    expect(me.ok()).toBeTruthy();
    const meJson = (await me.json()) as {
        employee?: { current_employment?: { branch_id?: number } };
    };
    const branchId = meJson.employee?.current_employment?.branch_id;
    expect(branchId, 'branch admin harus ada').toBeTruthy();

    const response = await page.request.post('/api/projects', {
        headers: bearer(token),
        data: {
            branch_id: branchId,
            name,
            billing_type: 'milestone',
            status: 'active',
            contract_value: '250000000',
            budget_amount: '180000000',
            start_date: '2031-02-01',
            target_end_date: '2031-08-31',
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    const json = (await response.json()) as {
        data: { ulid: string; project_number: string };
    };
    return json.data;
}

/** Buka AsyncSelect (combobox) lalu pilih opsi pertama yang tersedia. */
async function pickFirstOption(scope: Locator, label: RegExp): Promise<void> {
    const combobox = scope.getByRole('combobox', { name: label });
    await combobox.click();
    const option = scope.page().locator('ul[aria-busy] button:visible').first();
    await expect(option).toBeVisible();
    await option.click();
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

/** Nilai KPI (mis. "Rp 1.000.000.000") tidak boleh terpotong di tepi kartu. */
async function expectNoClippedKpiValue(page: Page): Promise<void> {
    const clipped = await page.evaluate(() =>
        Array.from(
            document.querySelectorAll<HTMLElement>(
                '[data-testid="project-kpi-grid"] [title]',
            ),
        )
            .filter((el) => el.scrollWidth > el.clientWidth + 1)
            .map((el) => el.textContent),
    );
    expect(clipped, 'nilai KPI terpotong').toEqual([]);
}

test.describe('Proyek & WBS', () => {
    test.beforeEach(async ({ page }) => {
        await useIndonesian(page);
    });

    test('buat proyek lewat dialog, muncul di daftar, lalu buka detail dengan ULID', async ({
        page,
    }) => {
        const name = uniqueName('Implementasi ERP');
        await page.goto('/projects');
        await expect(
            page.getByRole('heading', { level: 1, name: 'Proyek' }),
        ).toBeVisible();
        await expect(page.getByText('Total Proyek')).toBeVisible();

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', { name: 'Tambah Proyek' });
        await expect(dialog).toBeVisible();

        const branch = dialog.getByRole('combobox', { name: 'Cabang' });
        if (await branch.isVisible().catch(() => false)) {
            await pickFirstOption(dialog, /Cabang/);
        }
        await dialog.locator('input[name="name"]').fill(name);
        await dialog.locator('input[name="contract_value"]').fill('150000000');
        await dialog.locator('input[name="budget_amount"]').fill('100000000');
        await dialog.getByRole('button', { name: 'Tambah' }).click();
        await expect(dialog).toBeHidden();

        await page
            .getByPlaceholder('Cari nomor atau nama proyek...')
            .fill(name);
        const row = page.getByRole('row').filter({ hasText: name });
        await expect(row).toBeVisible();
        await expect(row.getByText(/^PRJ-/)).toBeVisible();

        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'View' }).click();
        await expect(page).toHaveURL(/\/projects\/[0-9A-HJKMNP-TV-Z]{26}$/i);
        await expect(page.getByTestId('project-number-badge')).toHaveText(
            /^PRJ-/,
        );
        await expect(
            page.getByRole('tab', { name: 'Tugas WBS' }),
        ).toBeVisible();
    });

    test('detail: tambah tugas induk + sub-tugas, anggota bertarif, dan milestone', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const project = await createProjectViaApi(
            page,
            token,
            uniqueName('Migrasi Data'),
        );
        await page.goto(`/projects/${project.ulid}`);
        await expect(page.getByTestId('project-number-badge')).toHaveText(
            project.project_number,
        );

        // WBS: induk
        await page.getByRole('button', { name: 'Tambah tugas' }).click();
        const taskDialog = page.getByRole('dialog', { name: 'Tambah Tugas' });
        await taskDialog.locator('input[name="code"]').fill('1');
        await taskDialog
            .locator('input[name="name"]')
            .fill('Analisis kebutuhan');
        await taskDialog.locator('input[name="estimated_hours"]').fill('40');
        await taskDialog.getByRole('button', { name: 'Tambah' }).click();
        await expect(taskDialog).toBeHidden();

        // WBS: sub-tugas lewat menu aksi baris induk
        const parentRow = page
            .getByTestId('project-task-row')
            .filter({ hasText: 'Analisis kebutuhan' });
        await expect(parentRow).toHaveAttribute('data-depth', '0');
        await parentRow.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Tambah sub-tugas' }).click();
        await taskDialog.locator('input[name="code"]').fill('1.1');
        await taskDialog
            .locator('input[name="name"]')
            .fill('Wawancara pengguna');
        await taskDialog.locator('input[name="estimated_hours"]').fill('16');
        await taskDialog.getByRole('button', { name: 'Tambah' }).click();
        await expect(taskDialog).toBeHidden();

        const childRow = page
            .getByTestId('project-task-row')
            .filter({ hasText: 'Wawancara pengguna' });
        await expect(childRow).toHaveAttribute('data-depth', '1');

        // Kode tugas duplikat → galat 422 tampil inline di dialog.
        await page.getByRole('button', { name: 'Tambah tugas' }).click();
        await taskDialog.locator('input[name="code"]').fill('1');
        await taskDialog.locator('input[name="name"]').fill('Duplikat kode');
        await taskDialog.getByRole('button', { name: 'Tambah' }).click();
        await expect(page.getByTestId('project-task-error')).toBeVisible();
        await taskDialog.getByRole('button', { name: 'Batal' }).click();
        await expect(taskDialog).toBeHidden();

        // Anggota & tarif
        await page.getByRole('tab', { name: 'Anggota & Tarif' }).click();
        await page.getByRole('button', { name: 'Tambah anggota' }).click();
        const memberDialog = page.getByRole('dialog', {
            name: 'Tambah Anggota',
        });
        await pickFirstOption(memberDialog, /Karyawan/);
        await memberDialog.locator('input[name="role"]').fill('Analis Bisnis');
        await memberDialog
            .locator('input[name="hourly_cost_rate"]')
            .fill('85000');
        await memberDialog
            .locator('input[name="hourly_bill_rate"]')
            .fill('150000');
        await memberDialog.getByRole('button', { name: 'Tambah' }).click();
        await expect(memberDialog).toBeHidden();
        const memberRow = page
            .getByTestId('project-member-row')
            .filter({ hasText: 'Analis Bisnis' });
        await expect(memberRow).toBeVisible();
        await expect(memberRow).toContainText('150.000');

        // Milestone
        await page.getByRole('tab', { name: 'Milestone' }).click();
        await page.getByRole('button', { name: 'Tambah milestone' }).click();
        const milestoneDialog = page.getByRole('dialog', {
            name: 'Tambah Milestone',
        });
        await milestoneDialog
            .locator('input[name="name"]')
            .fill('Uang muka 30%');
        await milestoneDialog.locator('input[name="amount"]').fill('75000000');
        await milestoneDialog.locator('input[name="percentage"]').fill('30');
        await milestoneDialog.getByRole('button', { name: 'Tambah' }).click();
        await expect(milestoneDialog).toBeHidden();
        await expect(
            page
                .getByTestId('project-milestone-row')
                .filter({ hasText: 'Uang muka 30%' }),
        ).toBeVisible();

        // Verifikasi lewat API (kunci ULID).
        const tasks = await page.request.get(
            `/api/projects/${project.ulid}/tasks`,
            { headers: bearer(token) },
        );
        const body = (await tasks.json()) as {
            data: { code: string; parent_task_id: number | null; id: number }[];
        };
        const parent = body.data.find((task) => task.code === '1');
        const child = body.data.find((task) => task.code === '1.1');
        expect(parent?.parent_task_id).toBeNull();
        expect(child?.parent_task_id).toBe(parent?.id);
    });

    test('tab dokumen memakai chunk upload (tanpa input berkas multipart di form proyek)', async ({
        page,
    }) => {
        const token = await adminToken(page);
        const project = await createProjectViaApi(
            page,
            token,
            uniqueName('Dokumen Kontrak'),
        );
        await page.goto(`/projects/${project.ulid}`);
        await page.getByRole('tab', { name: 'Dokumen & Ringkasan' }).click();

        const card = page.getByTestId('project-documents-card');
        await expect(card).toBeVisible();
        await expect(
            card.getByRole('button', { name: 'Simpan dokumen' }),
        ).toBeDisabled();

        const uploadInit = page.waitForResponse(
            (res) =>
                res.url().endsWith('/api/uploads') &&
                res.request().method() === 'POST',
        );
        await card.locator('input[type="file"]').setInputFiles({
            name: 'kontrak-proyek.pdf',
            mimeType: 'application/pdf',
            buffer: Buffer.from(
                '%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n',
            ),
        });
        expect((await uploadInit).status()).toBeLessThan(300);

        const save = card.getByRole('button', { name: 'Simpan dokumen' });
        await expect(save).toBeEnabled();

        const saveResponse = page.waitForResponse(
            (res) =>
                res.url().endsWith(`/api/projects/${project.ulid}`) &&
                res.request().method() === 'PUT',
        );
        await save.click();
        const response = await saveResponse;
        expect(response.status()).toBe(200);

        const body = (await response.json()) as {
            data: { attachment_path: string };
        };
        expect(body.data.attachment_path).toMatch(
            /^projects\/attachments\/[0-9A-HJKMNP-TV-Z]{26}\.pdf$/i,
        );

        const storedName = body.data.attachment_path.split('/').pop() ?? '';
        await expect(card.getByText(storedName).first()).toBeVisible();
        await expect(save).toBeDisabled();
    });

    test('ponsel 390px: daftar berkartu dan detail tanpa scroll horizontal', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        const token = await adminToken(page);
        const project = await createProjectViaApi(
            page,
            token,
            uniqueName('Proyek Ponsel'),
        );

        await page.goto('/projects');
        await expect(page.getByTestId('mobile-card-list')).toBeVisible();
        await expect(page.getByText('Total Proyek')).toBeVisible();
        await expectNoHorizontalOverflow(page);
        await expectNoClippedKpiValue(page);

        await page.goto(`/projects/${project.ulid}`);
        await expect(page.getByTestId('project-number-badge')).toBeVisible();
        await expect(page.getByTestId('project-wbs-tab')).toBeVisible();
        await expectNoHorizontalOverflow(page);
        await expectNoClippedKpiValue(page);
    });
});

test.describe('Proyek & WBS — bukti visual', () => {
    test.skip(
        !SHOTS_DIR,
        'Set E2E_SHOTS_DIR untuk menyimpan PNG bukti visual.',
    );

    async function seedDetail(page: Page, token: string) {
        const project = await createProjectViaApi(
            page,
            token,
            uniqueName('Implementasi Sistem Gudang'),
        );
        const post = async (path: string, data: Record<string, unknown>) => {
            const res = await page.request.post(
                `/api/projects/${project.ulid}/${path}`,
                { headers: bearer(token), data },
            );
            expect(res.status(), await res.text()).toBe(201);
            return (await res.json()) as { data: { id: number } };
        };
        const root = await post('tasks', {
            code: '1',
            name: 'Perancangan sistem',
            status: 'in_progress',
            estimated_hours: '80',
        });
        await post('tasks', {
            code: '1.1',
            name: 'Pemetaan alur gudang',
            parent_task_id: root.data.id,
            status: 'completed',
            estimated_hours: '24',
        });
        await post('tasks', {
            code: '1.2',
            name: 'Desain basis data',
            parent_task_id: root.data.id,
            estimated_hours: '32',
        });
        await post('tasks', {
            code: '2',
            name: 'Implementasi & uji coba',
            estimated_hours: '120',
        });
        await post('milestones', {
            sequence: 1,
            name: 'Uang muka 30%',
            amount: '75000000',
            percentage: '30',
            status: 'achieved',
        });
        return project;
    }

    async function capture(
        page: Page,
        url: string,
        file: string,
        viewport: { width: number; height: number },
        ready: () => Promise<void>,
    ) {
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
        mkdirSync(SHOTS_DIR as string, { recursive: true });
        await page.screenshot({ path: `${SHOTS_DIR}/${file}` });
        expect(problems, 'tanpa galat konsol/halaman').toEqual([]);
    }

    test('PNG: indeks desktop terang, gelap, ponsel, dan detail WBS', async ({
        browser,
    }) => {
        const desktop = { width: 1440, height: 900 };
        const light = await browser.newPage();
        await useIndonesian(light);
        const token = await adminToken(light);
        const project = await seedDetail(light, token);
        const listReady = async () => {
            await expect(light.getByText('Total Proyek')).toBeVisible();
            await expect(
                light
                    .getByRole('row')
                    .filter({ hasText: /^PRJ-|PRJ-/ })
                    .first(),
            ).toBeVisible();
        };
        await capture(
            light,
            '/projects',
            'projects-index-desktop-light.png',
            desktop,
            listReady,
        );
        await capture(
            light,
            `/projects/${project.ulid}`,
            'projects-detail-wbs-desktop-light.png',
            desktop,
            async () => {
                await expect(
                    light.getByText('Pemetaan alur gudang'),
                ).toBeVisible();
            },
        );
        await light.close();

        const dark = await browser.newPage();
        await useIndonesian(dark, 'dark');
        await capture(
            dark,
            '/projects',
            'projects-index-desktop-dark.png',
            desktop,
            async () => {
                await expect(dark.getByText('Total Proyek')).toBeVisible();
                await expect(
                    dark.getByRole('row').filter({ hasText: /PRJ-/ }).first(),
                ).toBeVisible();
            },
        );
        await dark.close();

        const mobile = await browser.newPage();
        await useIndonesian(mobile);
        await capture(
            mobile,
            '/projects',
            'projects-index-mobile-light.png',
            { width: 390, height: 844 },
            async () => {
                await expect(
                    mobile.getByTestId('mobile-card-list'),
                ).toBeVisible();
                await expect(mobile.getByText(/PRJ-/).first()).toBeVisible();
            },
        );
        await mobile.close();
    });
});
