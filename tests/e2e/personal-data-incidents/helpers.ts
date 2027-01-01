import { expect, type Locator, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    DEFAULT_E2E_PASSWORD,
    expectResponseOk,
    searchAndWaitForApi,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

export const PERSONAL_DATA_INCIDENTS_API = '/api/personal-data-incidents';
export const INCIDENT_APPROVER_EMAIL = 'incident-approver@example.com';

function runTinker(php: string): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { stdio: 'inherit' },
    );
}

/** Pengguna kedua khusus persetujuan penutupan insiden. */
export function ensureIncidentApprover(): void {
    runTinker(
        [
            `$hash = \\Illuminate\\Support\\Facades\\Hash::make(${JSON.stringify(DEFAULT_E2E_PASSWORD)});`,
            `$user = \\App\\Models\\User::updateOrCreate(['email' => '${INCIDENT_APPROVER_EMAIL}'], [`,
            `    'name' => 'Penyetuju Insiden Data', 'password' => $hash, 'email_verified_at' => now(),`,
            `]);`,
            `$employee = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
            `    'employee_id' => 'EMP-PDI-01', 'name' => 'Penyetuju Insiden Data', 'email' => '${INCIDENT_APPROVER_EMAIL}',`,
            `]);`,
            `$companyId = \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');`,
            `\\App\\Models\\Employment::query()->where('employee_id', $employee->id)->delete();`,
            `\\App\\Models\\Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $companyId, 'branch_id' => null, 'is_current' => true]);`,
            `$ids = \\App\\Models\\Permission::whereIn('name', ['personal_data_incident', 'personal_data_incident.approve_close'])->pluck('id');`,
            `$employee->permissions()->sync($ids);`,
        ].join('\n'),
    );
}

export async function submitIncidentStep(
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

export async function createIncident(
    page: Page,
    title: string,
): Promise<string> {
    await page.getByTestId('add-button').click();
    const dialog = page.getByRole('dialog', {
        name: 'Record personal data incident',
    });
    await expect(dialog).toBeVisible();

    await dialog.locator('#incident-title').fill(title);
    await dialog
        .locator('#incident-summary')
        .fill('Unauthorized internal export detected during routine review.');
    await dialog
        .locator('#incident-containment-actions')
        .fill('Access token revoked and account reviewed.');

    const response = page.waitForResponse(
        (candidate) =>
            candidate.request().method() === 'POST' &&
            new URL(candidate.url()).pathname === PERSONAL_DATA_INCIDENTS_API,
    );
    await dialog.getByRole('button', { name: 'Record incident' }).click();
    const created = await response;
    await expectResponseOk(created);
    await expect(dialog).toBeHidden();

    const body = (await created.json()) as {
        data: { incident_number: string };
    };

    return body.data.incident_number;
}

export async function openIncident(
    page: Page,
    incidentNumber: string,
): Promise<Locator> {
    await searchAndWaitForApi(
        page,
        page.getByTestId('search-input'),
        incidentNumber,
        (url) =>
            new URL(url).pathname === PERSONAL_DATA_INCIDENTS_API &&
            new URL(url).searchParams.get('search') === incidentNumber,
    );
    await page
        .getByRole('row')
        .filter({ hasText: incidentNumber })
        .getByRole('button', { name: 'Actions' })
        .click();
    await page.getByRole('menuitem', { name: 'View', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: incidentNumber });
    await expect(dialog).toBeVisible();

    return dialog;
}
