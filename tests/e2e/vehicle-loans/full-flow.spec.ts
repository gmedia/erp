import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import {
    DEFAULT_E2E_EMAIL,
    approveViaScreenAsDelegate,
    expectResponseOk,
    login,
} from '../helpers';
import {
    VEHICLE_LOAN_RETURN_PATH,
    VEHICLE_LOAN_SECURITY_PATH,
    apiRequest,
    submitVehicleLoanRequest,
    uploadPhotoToken,
    waitForChunkedUploadComplete,
} from './helpers';
import { resolveArtisanRunner } from '../php-runner';

const enLang = JSON.parse(
    readFileSync(resolve(process.cwd(), 'lang/en.json'), 'utf8'),
) as {
    common: Record<string, string>;
    vehicle_loan_toast: Record<string, string>;
    vehicle_loan_page: Record<string, Record<string, string>>;
};
const commonText = enLang.common;
const toastText = enLang.vehicle_loan_toast;
const pageText = enLang.vehicle_loan_page;

// Tiga akun berbeda: pemohon tidak boleh menyetujui permintaannya sendiri
// (ResolveApprovalStepActorAction), jadi approver = DEFAULT_E2E_EMAIL (admin).
const REQUESTER_EMAIL = 'vl-full-requester@example.com';
const SECURITY_EMAIL = 'vl-full-security@example.com';
const FIXTURE_PASSWORD = 'password';

const FIXTURE_PHP = [
    `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${FIXTURE_PASSWORD}');`,
    `$names = ['vehicle_loan', 'vehicle_loan.request', 'vehicle_loan.pickup',`,
    `    'vehicle_loan.return', 'vehicle_loan.security'];`,
    `$perms = \\App\\Models\\Permission::whereIn('name', $names)->get()->keyBy('name');`,
    `$make = function (string $email, string $name, array $codes) use ($hash, $perms) {`,
    `    $user = \\App\\Models\\User::updateOrCreate(['email' => $email], [`,
    `        'name' => $name, 'password' => $hash, 'email_verified_at' => now(),`,
    `    ]);`,
    `    $code = 'EMP-' . strtoupper(substr(md5($email), 0, 8));`,
    `    $emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
    `        'employee_id' => $code, 'name' => $name, 'email' => $email,`,
    `    ]);`,
    `    $emp->permissions()->sync(collect($codes)->map(fn ($n) => $perms[$n]->id)->all());`,
    `};`,
    `$make('${REQUESTER_EMAIL}', 'Vehicle Full Requester', ['vehicle_loan',`,
    `    'vehicle_loan.request', 'vehicle_loan.pickup', 'vehicle_loan.return']);`,
    `$make('${SECURITY_EMAIL}', 'Vehicle Full Security', ['vehicle_loan', 'vehicle_loan.security']);`,
].join('\n');

const PNG = {
    name: 'selfie.png',
    mimeType: 'image/png',
    buffer: Buffer.from(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
        'base64',
    ),
};

async function loginAs(page: Page, email: string): Promise<void> {
    await page.context().clearCookies();
    await login(page, email, FIXTURE_PASSWORD, { requireDashboard: false });
}

async function loanDetail(
    page: Page,
    id: string,
): Promise<{ status?: string; code?: string }> {
    const response = await apiRequest(page, 'get', `/api/vehicle-loans/${id}`);
    expect(response.ok(), `GET vehicle loan ${id} must succeed`).toBeTruthy();
    const body = (await response.json()) as {
        data?: { status?: string; code?: string };
    };
    return { status: body.data?.status, code: body.data?.code };
}

test.describe('Vehicle loan full flow', () => {
    test.use({ locale: 'en-US' });

    test.beforeAll(() => {
        const runner = resolveArtisanRunner();
        execFileSync(
            runner.command,
            [...runner.baseArgs, 'tinker', `--execute=${FIXTURE_PHP}`],
            { stdio: 'inherit' },
        );
    });

    test('request, approve, pickup, key handover, and return end to end', async ({
        page,
    }) => {
        // 1. Ajukan permintaan sebagai pemohon.
        await loginAs(page, REQUESTER_EMAIL);
        const id = await submitVehicleLoanRequest(
            page,
            'E2E alur penuh peminjaman',
        );
        const { status: submittedStatus, code } = await loanDetail(page, id);
        expect(submittedStatus).not.toBe('draft');
        if (!code) throw new Error(`Vehicle loan ${id} has no code`);

        await page.goto('/my-approvals');
        await expect(page.getByRole('tab', { name: /Pending/i })).toBeVisible();
        await expect(page.getByText(code, { exact: true })).toHaveCount(0);

        // 2. Setujui dua langkah sebagai approver (admin, didelegasikan).
        await loginAs(page, DEFAULT_E2E_EMAIL);
        await approveViaScreenAsDelegate(
            page,
            code,
            'Vehicle assignment review',
            '/review-assignment',
        );
        await expect
            .poll(async () => (await loanDetail(page, id)).status, {
                timeout: 15000,
            })
            .toBe('in_progress');

        await loginAs(page, DEFAULT_E2E_EMAIL);
        await approveViaScreenAsDelegate(page, code);
        await expect
            .poll(async () => (await loanDetail(page, id)).status, {
                timeout: 15000,
            })
            .toBe('approved');

        // 3. Pengambilan (pickup) oleh pemohon, dipilih berdasarkan kode loan.
        await loginAs(page, REQUESTER_EMAIL);
        await page.goto('/vehicle-loans/pickup');
        const queueResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/vehicle-loans/pickup-queue') &&
                r.request().method() === 'GET',
        );
        await page
            .getByRole('button', {
                name: new RegExp(pageText.pickup.load_button, 'i'),
            })
            .click();
        await expectResponseOk(await queueResponse);
        await page.locator('#loan').click();
        await page.getByRole('option', { name: new RegExp(code) }).click();
        const selfieComplete = waitForChunkedUploadComplete(page);
        await page.locator('#selfie').setInputFiles(PNG);
        await expectResponseOk(await selfieComplete);
        const pickupResponse = page.waitForResponse(
            (r) =>
                r.url().includes(`/api/vehicle-loans/${id}/pickups`) &&
                r.request().method() === 'POST',
        );
        await page
            .getByRole('button', { name: pageText.pickup.submit_button })
            .click();
        await expectResponseOk(await pickupResponse);
        await expect(page.getByText(toastText.pickup_submitted)).toBeVisible();
        expect((await loanDetail(page, id)).status).toBe('pickup_done');

        // 4. Serah kunci oleh security pada antrean keamanan.
        await loginAs(page, SECURITY_EMAIL);
        await page.goto(VEHICLE_LOAN_SECURITY_PATH);
        await expect(
            page.getByRole('heading', { name: pageText.security.title }),
        ).toBeVisible();
        await page.locator('#security-search').fill(code);
        const card = page
            .locator('[data-slot="card"]')
            .filter({ hasText: code })
            .first();
        await card
            .getByRole('button', { name: pageText.security.handover_button })
            .click();
        const dialog = page.getByRole('alertdialog');
        await expect(dialog).toBeVisible();
        const handoverResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/handover') &&
                r.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: commonText.confirm }).click();
        await expectResponseOk(await handoverResponse);
        await expect(
            page.getByText(toastText.security_key_handed_over),
        ).toBeVisible();

        // 5. Pengembalian oleh pemohon, dipilih berdasarkan kode loan.
        await loginAs(page, REQUESTER_EMAIL);
        await page.goto(VEHICLE_LOAN_RETURN_PATH);
        const loadResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/api/vehicle-loans/my') &&
                r.request().method() === 'GET',
        );
        await page
            .getByRole('button', {
                name: new RegExp(pageText.return.load_button, 'i'),
            })
            .click();
        await expectResponseOk(await loadResponse);
        await page.locator('#pickup').click();
        await page.getByRole('option', { name: new RegExp(code) }).click();
        const handoverComplete = waitForChunkedUploadComplete(page);
        await page.locator('#handover').setInputFiles(PNG);
        await expectResponseOk(await handoverComplete);
        const conditionComplete = waitForChunkedUploadComplete(page);
        await page
            .locator('#condition')
            .setInputFiles({ ...PNG, name: 'kondisi.png' });
        await expectResponseOk(await conditionComplete);
        const returnResponse = page.waitForResponse(
            (r) =>
                r.url().includes('/returns') && r.request().method() === 'POST',
        );
        await page
            .getByRole('button', { name: pageText.return.submit_button })
            .click();
        await expectResponseOk(await returnResponse);
        await expect(page.getByText(toastText.return_recorded)).toBeVisible();

        expect((await loanDetail(page, id)).status).toBe('returned');
    });

    test('a non-requester does not see another employee loan in the pickup queue', async ({
        page,
    }) => {
        await loginAs(page, REQUESTER_EMAIL);
        const id = await submitVehicleLoanRequest(page, 'E2E pemohon lain');
        const { code } = await loanDetail(page, id);
        if (!code) throw new Error(`Vehicle loan ${id} has no code`);

        await loginAs(page, DEFAULT_E2E_EMAIL);
        const queue = await apiRequest(
            page,
            'get',
            '/api/vehicle-loans/pickup-queue',
        );
        expect(queue.ok()).toBeTruthy();
        const body = (await queue.json()) as {
            data?: Array<{ code?: string }>;
        };
        expect((body.data ?? []).map((item) => item.code)).not.toContain(code);

        const selfieUploadId = await uploadPhotoToken(
            page,
            'vehicle_loan_selfie',
            PNG,
        );
        const pickup = await page
            .context()
            .request.post(`/api/vehicle-loans/${id}/pickups`, {
                headers: {
                    Accept: 'application/json',
                    Authorization: `Bearer ${await page.evaluate(() => localStorage.getItem('api_token'))}`,
                },
                multipart: {
                    photo_mode: 'without_driver',
                    selfie_upload_id: selfieUploadId,
                },
            });
        expect(pickup.status()).toBe(403);
    });
});
