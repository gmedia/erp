import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import {
    DEFAULT_E2E_EMAIL,
    expectResponseOk,
    login,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T6C-FS-PR3 (#1458): UI kunjungan Field Sales.
 *
 * Setiap test membuat data sendiri (pelanggan, prospek, pengguna izin) dengan token unik
 * lewat tinker sehingga tidak bergantung pada data demo atau urutan test.
 */

const RUN =
    `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
const PHOTO_PNG = Buffer.from(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    'base64',
);

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

function phpString(value: string): string {
    return `'${value.replaceAll('\\', '\\\\').replaceAll("'", "\\'")}'`;
}

function parseLastJsonLine<T>(output: string): T {
    const line = output
        .split('\n')
        .map((entry) => entry.trim())
        .filter((entry) => entry.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error('Tinker fixture tidak mencetak JSON.');
    }

    return JSON.parse(line) as T;
}

async function useIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
}

type AdminVisitFixture = {
    customerName: string;
    leadCompanyName: string;
    leadNumber: string;
};

function createAdminVisitFixture(suffix: string): AdminVisitFixture {
    const customerName = `PT Pelanggan Field Sales ${suffix}`;
    const leadCompanyName = `PT Prospek Field Sales ${suffix}`;
    const php = [
        `$admin = \\App\\Models\\User::where('email', config('app.admin'))->firstOrFail();`,
        `$employment = $admin->employee?->currentEmployment;`,
        `$branch = \\App\\Models\\Branch::query()->findOrFail($employment?->branch_id ?? \\App\\Models\\Branch::query()->orderBy('id')->value('id'));`,
        `$companyId = $branch->company_id;`,
        `$customer = \\App\\Models\\Customer::factory()->create(['branch_id' => $branch->id, 'name' => ${phpString(customerName)}]);`,
        `$lead = \\App\\Models\\CrmLead::factory()->create(['branch_id' => $branch->id, 'company_id' => $companyId, 'company_name' => ${phpString(leadCompanyName)}]);`,
        `echo json_encode(['customerName' => $customer->name, 'leadCompanyName' => $lead->company_name, 'leadNumber' => $lead->lead_number]) . PHP_EOL;`,
    ].join('\n');

    return parseLastJsonLine<AdminVisitFixture>(runTinker(php));
}

type PermissionFixture = {
    viewerEmail: string;
    editorEmail: string;
    noPermissionEmail: string;
    visitPurpose: string;
    visitUlid: string;
};

function createPermissionFixture(suffix: string): PermissionFixture {
    const viewerEmail = `fs-viewer-${suffix}@example.com`;
    const editorEmail = `fs-editor-${suffix}@example.com`;
    const noPermissionEmail = `fs-none-${suffix}@example.com`;
    const visitPurpose = `Kunjungan Izin ${suffix}`;
    const php = [
        `$admin = \\App\\Models\\User::where('email', config('app.admin'))->firstOrFail();`,
        `$employment = $admin->employee?->currentEmployment;`,
        `$branch = \\App\\Models\\Branch::query()->findOrFail($employment?->branch_id ?? \\App\\Models\\Branch::query()->orderBy('id')->value('id'));`,
        `$companyId = $branch->company_id;`,
        `$perms = \\App\\Models\\Permission::whereIn('name', ['field_sales_visit', 'field_sales_visit.create', 'field_sales_visit.edit', 'customer', 'crm_lead', 'user'])->get()->keyBy('name');`,
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('password');`,
        `$make = function (string $email, string $name, array $names) use ($branch, $companyId, $perms, $hash) {`,
        `    $user = \\App\\Models\\User::factory()->create(['name' => $name, 'email' => $email, 'password' => $hash, 'email_verified_at' => now()]);`,
        `    $employee = \\App\\Models\\Employee::factory()->create(['user_id' => $user->id, 'name' => $name, 'email' => $email]);`,
        `    \\App\\Models\\Employment::factory()->withBranch($branch->id)->create(['employee_id' => $employee->id, 'company_id' => $companyId, 'is_current' => true]);`,
        `    $employee->permissions()->sync(collect($names)->map(fn ($n) => $perms[$n]->id)->all());`,
        `    return $user;`,
        `};`,
        `$viewer = $make(${phpString(viewerEmail)}, ${phpString(`Field Sales Viewer ${suffix}`)}, ['field_sales_visit']);`,
        `$editor = $make(${phpString(editorEmail)}, ${phpString(`Field Sales Editor ${suffix}`)}, ['field_sales_visit', 'field_sales_visit.create', 'field_sales_visit.edit', 'customer', 'crm_lead', 'user']);`,
        `$noPermission = $make(${phpString(noPermissionEmail)}, ${phpString(`Field Sales No Access ${suffix}`)}, []);`,
        `$visit = \\App\\Models\\FieldSalesVisit::factory()->checkedIn()->create(['company_id' => $companyId, 'branch_id' => $branch->id, 'sales_user_id' => $editor->id, 'purpose' => ${phpString(visitPurpose)}]);`,
        `echo json_encode(['viewerEmail' => $viewer->email, 'editorEmail' => $editor->email, 'noPermissionEmail' => $noPermission->email, 'visitPurpose' => $visit->purpose, 'visitUlid' => $visit->ulid]) . PHP_EOL;`,
    ].join('\n');

    return parseLastJsonLine<PermissionFixture>(runTinker(php));
}

type ApiResult = {
    status: number;
    body: Record<string, unknown>;
};

async function apiRequest(
    page: Page,
    method: string,
    path: string,
    body?: Record<string, unknown>,
): Promise<ApiResult> {
    return page.evaluate(
        async ({ requestMethod, requestPath, requestBody }) => {
            const token = localStorage.getItem('api_token') ?? '';
            const response = await fetch(requestPath, {
                method: requestMethod,
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    Authorization: `Bearer ${token}`,
                },
                ...(requestBody ? { body: JSON.stringify(requestBody) } : {}),
            });
            let parsed: Record<string, unknown> = {};

            try {
                parsed = (await response.json()) as Record<string, unknown>;
            } catch {
                parsed = {};
            }

            return { status: response.status, body: parsed };
        },
        { requestMethod: method, requestPath: path, requestBody: body },
    );
}

test.describe('Kunjungan Field Sales', () => {
    test('admin melihat daftar, check-in dengan consent dan koordinat, unggah foto, check-out, dan memfilter status', async ({
        page,
    }) => {
        const suffix = `${RUN}${Math.floor(Math.random() * 1000)}`;
        const fixture = createAdminVisitFixture(suffix);
        const purpose = `Kunjungan E2E ${suffix}`;

        await useIndonesian(page);
        await login(page, DEFAULT_E2E_EMAIL, 'password', {
            requireDashboard: false,
        });

        const listResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/field-sales/visits') &&
                response.request().method() === 'GET',
        );
        await page.goto('/field-sales/visits');
        await expectResponseOk(await listResponse);
        await expect(
            page.getByRole('heading', { name: 'Kunjungan Field Sales' }),
        ).toBeVisible();
        await expect(page.locator('table')).toBeVisible();

        await page.getByRole('button', { name: 'Check-in Baru' }).click();
        const checkInDialog = page.getByRole('dialog', {
            name: 'Check-in Kunjungan',
        });
        await expect(checkInDialog).toBeVisible();

        await selectAsyncOption(
            page,
            checkInDialog.getByRole('combobox', { name: 'Pelanggan' }),
            fixture.customerName,
        );
        await selectAsyncOption(
            page,
            checkInDialog.getByRole('combobox', { name: 'Prospek CRM' }),
            fixture.leadCompanyName,
        );
        await checkInDialog.getByLabel('Tujuan').fill(purpose);
        await checkInDialog
            .getByLabel('Catatan')
            .fill(`Catatan kunjungan ${suffix}`);
        await checkInDialog.getByLabel('Lintang').fill('-6.2');
        await checkInDialog.getByLabel('Bujur').fill('106.8166667');
        await checkInDialog.getByLabel('Akurasi (m)').fill('12.5');

        await checkInDialog
            .getByRole('button', { name: 'Check-in', exact: true })
            .click();
        await expect(checkInDialog.getByRole('alert')).toContainText(
            'Persetujuan lokasi wajib diberikan.',
        );

        await checkInDialog
            .getByRole('checkbox', { name: /Saya menyetujui/ })
            .check();

        const checkInResponsePromise = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/field-sales/visits') &&
                response.request().method() === 'POST',
        );
        await checkInDialog
            .getByRole('button', { name: 'Check-in', exact: true })
            .click();
        const checkInResponse = await checkInResponsePromise;
        await expectResponseOk(checkInResponse);
        expect(checkInResponse.status()).toBe(201);
        const createdVisit = (await checkInResponse.json()) as {
            data: { ulid: string };
        };
        const visitUlid = createdVisit.data.ulid;
        expect(visitUlid).toHaveLength(26);
        await expect(
            page.getByText('Kunjungan berhasil check-in.'),
        ).toBeVisible();

        const row = page.getByRole('row').filter({ hasText: purpose });
        await expect(row).toBeVisible();
        await row.getByRole('button', { name: 'Aksi' }).click();
        await page.getByRole('menuitem', { name: 'Detail' }).click();

        const detailDialog = page.getByRole('dialog', {
            name: 'Detail Kunjungan',
        });
        await expect(detailDialog).toBeVisible();
        await expect(
            detailDialog.getByTestId('field-sales-timeline'),
        ).toContainText('Check-in');
        await expect(
            detailDialog.getByText('Belum ada foto yang diunggah.'),
        ).toBeVisible();

        const fileName = `kunjungan-${suffix}.png`;
        const uploadComplete = page.waitForResponse(
            (response) =>
                /\/api\/uploads\/[^/]+\/complete$/.test(response.url()) &&
                response.request().method() === 'POST',
        );
        await detailDialog.locator('input[type="file"]').setInputFiles({
            name: fileName,
            mimeType: 'image/png',
            buffer: PHOTO_PNG,
        });
        expect((await uploadComplete).ok()).toBeTruthy();
        await expect(detailDialog.getByText(`Siap: ${fileName}`)).toBeVisible();

        const attachResponsePromise = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(`/api/field-sales/visits/${visitUlid}/photos`) &&
                response.request().method() === 'POST',
        );
        await detailDialog
            .getByRole('button', { name: 'Lampirkan Foto' })
            .click();
        const attachResponse = await attachResponsePromise;
        await expectResponseOk(attachResponse);
        expect(attachResponse.status()).toBe(201);
        await expect(
            page.getByText('Foto berhasil dilampirkan.'),
        ).toBeVisible();
        await expect(
            detailDialog
                .getByTestId('field-sales-photo-item')
                .filter({ hasText: fileName }),
        ).toBeVisible();
        await expect(
            detailDialog.getByTestId('field-sales-timeline'),
        ).toContainText('Foto diunggah');

        await detailDialog
            .getByRole('button', { name: 'Check-out', exact: true })
            .click();
        const checkOutDialog = page.getByRole('dialog', {
            name: 'Check-out Kunjungan',
        });
        await expect(checkOutDialog).toBeVisible();
        await checkOutDialog.getByLabel('Lintang').fill('-6.21');
        await checkOutDialog.getByLabel('Bujur').fill('106.82');
        await checkOutDialog
            .getByLabel('Catatan')
            .fill(`Kunjungan selesai ${suffix}`);

        const checkOutResponsePromise = page.waitForResponse(
            (response) =>
                response
                    .url()
                    .includes(`/api/field-sales/visits/${visitUlid}`) &&
                response.request().method() === 'PATCH',
        );
        await checkOutDialog
            .getByRole('button', { name: 'Check-out', exact: true })
            .click();
        const checkOutResponse = await checkOutResponsePromise;
        await expectResponseOk(checkOutResponse);
        await expect(
            page.getByText('Kunjungan berhasil check-out.'),
        ).toBeVisible();
        await expect(row.getByText('Selesai')).toBeVisible();

        await page.getByRole('button', { name: 'Filter', exact: true }).click();
        const filterDialog = page.getByRole('dialog', { name: 'Filter' });
        await expect(filterDialog).toBeVisible();
        await filterDialog.getByRole('combobox').first().click();
        await page
            .getByRole('option', { name: 'Selesai', exact: true })
            .click();
        const filteredResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/field-sales/visits') &&
                response.url().includes('status=completed') &&
                response.request().method() === 'GET',
        );
        await filterDialog
            .getByRole('button', { name: 'Terapkan filter' })
            .click();
        await expectResponseOk(await filteredResponse);
        await expect(
            page
                .getByRole('row')
                .filter({ hasText: purpose })
                .getByText('Selesai'),
        ).toBeVisible();
    });

    test('menyembunyikan aksi tanpa izin field_sales_visit.* dan menampilkannya untuk editor', async ({
        page,
    }) => {
        const suffix = `${RUN}${Math.floor(Math.random() * 1000)}`;
        const fixture = createPermissionFixture(suffix);

        await useIndonesian(page);
        await login(page, fixture.viewerEmail, 'password', {
            requireDashboard: false,
        });

        const viewerListResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/field-sales/visits') &&
                response.request().method() === 'GET',
        );
        await page.goto('/field-sales/visits');
        await expectResponseOk(await viewerListResponse);
        await expect(
            page.getByRole('heading', { name: 'Kunjungan Field Sales' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Check-in Baru' }),
        ).toHaveCount(0);

        const viewerRow = page
            .getByRole('row')
            .filter({ hasText: fixture.visitPurpose });
        await expect(viewerRow).toBeVisible();
        await viewerRow.getByRole('button', { name: 'Aksi' }).click();
        await expect(
            page.getByRole('menuitem', { name: 'Detail' }),
        ).toBeVisible();
        await expect(
            page.getByRole('menuitem', { name: 'Check-out' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('menuitem', { name: 'Batalkan Kunjungan' }),
        ).toHaveCount(0);

        await login(page, fixture.editorEmail, 'password', {
            requireDashboard: false,
        });
        const editorListResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/field-sales/visits') &&
                response.request().method() === 'GET',
        );
        await page.goto('/field-sales/visits');
        await expectResponseOk(await editorListResponse);
        await expect(
            page.getByRole('button', { name: 'Check-in Baru' }),
        ).toBeVisible();

        const editorRow = page
            .getByRole('row')
            .filter({ hasText: fixture.visitPurpose });
        await expect(editorRow).toBeVisible();
        await editorRow.getByRole('button', { name: 'Aksi' }).click();
        await expect(
            page.getByRole('menuitem', { name: 'Check-out' }),
        ).toBeVisible();
        await expect(
            page.getByRole('menuitem', { name: 'Batalkan Kunjungan' }),
        ).toBeVisible();
    });

    test('menolak API kunjungan tanpa izin field_sales_visit dan menegakkan izin aksi', async ({
        page,
    }) => {
        const suffix = `${RUN}${Math.floor(Math.random() * 1000)}`;
        const fixture = createPermissionFixture(suffix);

        await useIndonesian(page);
        await login(page, fixture.viewerEmail, 'password', {
            requireDashboard: false,
        });

        const viewerStore = await apiRequest(
            page,
            'POST',
            '/api/field-sales/visits',
            {
                check_in_lat: -6.2088,
                check_in_lng: 106.8456,
                consent_given: true,
                purpose: `Upaya check-in ${suffix}`,
            },
        );
        expect(viewerStore.status).toBe(403);
        expect(viewerStore.body.error_code).toBe('permission.denied');

        const viewerPhoto = await apiRequest(
            page,
            'POST',
            `/api/field-sales/visits/${fixture.visitUlid}/photos`,
            { upload_id: '01ARZ3NDEKTSV4RRFFQ69G5FAV' },
        );
        expect(viewerPhoto.status).toBe(403);
        expect(viewerPhoto.body.error_code).toBe('permission.denied');

        await login(page, fixture.noPermissionEmail, 'password', {
            requireDashboard: false,
        });

        const noPermissionList = await apiRequest(
            page,
            'GET',
            '/api/field-sales/visits',
        );
        expect(noPermissionList.status).toBe(403);
        expect(noPermissionList.body.error_code).toBe('permission.denied');
    });
});
