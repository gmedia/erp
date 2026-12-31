import { expect, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { sendJson } from '../business-flows/helpers';
import {
    DEFAULT_E2E_PASSWORD,
    expectResponseOk,
    searchAndWaitForApi,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * Data dan langkah UI E2E permintaan data pribadi (#2263). Setiap test membuat pelanggannya sendiri.
 */
export const PERSONAL_DATA_API = '/api/personal-data-requests';
/** Berbeda dari nama pelanggan, karena salinannya baru dihapus setelah pemberitahuan dicatat. */
const REQUESTER_NAME = 'Dimas Aryanto';
export const APPROVER_EMAIL = 'personal-data-approver@example.com';

export function uniqueSuffix(): string {
    return `${Date.now()}${Math.floor(Math.random() * 1000)}`;
}

function runTinker(php: string): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { stdio: 'inherit' },
    );
}

/** Orang kedua: hanya boleh melihat dan menyetujui, tidak mencatat atau memeriksa. */
export function ensureApprover(): void {
    runTinker(
        [
            `$hash = \\Illuminate\\Support\\Facades\\Hash::make(${JSON.stringify(DEFAULT_E2E_PASSWORD)});`,
            `$user = \\App\\Models\\User::updateOrCreate(['email' => '${APPROVER_EMAIL}'], [`,
            `    'name' => 'Pejabat Data Pribadi', 'password' => $hash, 'email_verified_at' => now(),`,
            `]);`,
            `$employee = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
            `    'employee_id' => 'EMP-PDR-01', 'name' => 'Pejabat Data Pribadi', 'email' => '${APPROVER_EMAIL}',`,
            `]);`,
            `$companyId = \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');`,
            `\\App\\Models\\Employment::query()->where('employee_id', $employee->id)->delete();`,
            `\\App\\Models\\Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $companyId, 'branch_id' => null, 'is_current' => true]);`,
            `$ids = \\App\\Models\\Permission::whereIn('name', ['personal_data_request', 'personal_data_request.approve_deletion'])->pluck('id');`,
            `$employee->permissions()->sync($ids);`,
        ].join('\n'),
    );
}

export async function createCustomer(
    page: Page,
    suffix: string,
): Promise<{ name: string }> {
    const branch = await sendJson(page, 'POST', '/api/branches', {
        name: `Cabang Layanan ${suffix}`,
    });
    expect(branch.status, JSON.stringify(branch.json)).toBe(201);
    const category = await sendJson(page, 'POST', '/api/customer-categories', {
        name: `Perorangan ${suffix}`,
    });
    expect(category.status, JSON.stringify(category.json)).toBe(201);

    const name = `Wulan Prameswari ${suffix}`;
    const customer = await sendJson(page, 'POST', '/api/customers', {
        name,
        email: `wulan.${suffix}@example.com`,
        phone: '081234567890',
        address: 'Jl. Merdeka No. 10, Semarang',
        branch_id: (branch.json.data as { id: number }).id,
        category_id: (category.json.data as { id: number }).id,
        status: 'active',
    });
    expect(customer.status, JSON.stringify(customer.json)).toBe(201);

    return { name };
}

export async function chooseOption(
    page: Page,
    trigger: Locator,
    option: string,
): Promise<void> {
    await trigger.click();
    await page.getByRole('option', { name: option, exact: true }).click();
}

/** Kirim langkah dari dialog dan tunggu respons API langkah itu. */
export async function submitStep(
    page: Page,
    step: string,
    submit: () => Promise<void>,
): Promise<void> {
    const response = page.waitForResponse(
        (candidate) =>
            candidate.request().method() === 'POST' &&
            new URL(candidate.url()).pathname.endsWith(`/${step}`),
    );
    await submit();
    await expectResponseOk(await response);
}

async function chooseSubject(
    dialog: Locator,
    page: Page,
    customerName: string,
): Promise<void> {
    await dialog.getByRole('combobox', { name: 'Name', exact: true }).click();
    const popover = page
        .locator('[data-slot="popover-content"][data-state="open"]')
        .last();
    await expect(popover).toBeVisible();

    const response = page.waitForResponse(
        (candidate) =>
            candidate.request().method() === 'GET' &&
            new URL(candidate.url()).pathname ===
                `${PERSONAL_DATA_API}/subjects` &&
            new URL(candidate.url()).searchParams.get('search') ===
                customerName,
    );
    await popover.getByPlaceholder('Search...').fill(customerName);
    await expectResponseOk(await response);
    await expect(popover.locator('ul[aria-busy="true"]')).toHaveCount(0);

    await popover
        .locator('ul[aria-busy="false"] button')
        .filter({ hasText: customerName })
        .first()
        .click();
    await expect(popover).toBeHidden();
}

export async function registerRequest(
    page: Page,
    options: { type: 'Access' | 'Correction' | 'Deletion'; customer: string },
): Promise<string> {
    await page.getByTestId('add-button').click();
    const dialog = page.getByRole('dialog', { name: 'Record a request' });
    await expect(dialog).toBeVisible();

    if (options.type !== 'Access') {
        await chooseOption(
            page,
            dialog.locator('#personal-data-type'),
            options.type,
        );
    }

    await chooseSubject(dialog, page, options.customer);
    await dialog.locator('#personal-data-requester-name').fill(REQUESTER_NAME);
    await dialog
        .locator('#personal-data-requester-contact')
        .fill('wulan@example.com');

    const response = page.waitForResponse(
        (candidate) =>
            candidate.request().method() === 'POST' &&
            new URL(candidate.url()).pathname === PERSONAL_DATA_API,
    );
    await dialog.getByRole('button', { name: 'Record request' }).click();
    const created = await response;
    await expectResponseOk(created);
    await expect(dialog).toBeHidden();

    const body = (await created.json()) as {
        data: { request_number: string };
    };

    return body.data.request_number;
}

export async function openRequest(
    page: Page,
    requestNumber: string,
): Promise<Locator> {
    await searchAndWaitForApi(
        page,
        page.getByTestId('search-input'),
        requestNumber,
        (url) =>
            new URL(url).pathname === PERSONAL_DATA_API &&
            new URL(url).searchParams.get('search') === requestNumber,
    );
    await page
        .getByRole('row')
        .filter({ hasText: requestNumber })
        .getByRole('button', { name: 'Actions' })
        .click();
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: requestNumber });
    await expect(dialog).toBeVisible();

    return dialog;
}

export async function verifyIdentity(
    page: Page,
    detail: Locator,
): Promise<void> {
    await detail.getByRole('button', { name: 'Verify identity' }).click();
    const dialog = page.getByRole('dialog', { name: 'Verify identity' });
    await dialog
        .locator('#personal-data-note')
        .fill('KTP ditunjukkan langsung, nama dan foto cocok.');
    await submitStep(page, 'verify', () =>
        dialog.getByRole('button', { name: 'Verify identity' }).click(),
    );
    await expect(dialog).toBeHidden();
}
