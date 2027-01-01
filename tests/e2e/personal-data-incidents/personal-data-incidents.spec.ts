import { expect, test } from '@playwright/test';
import { DEFAULT_E2E_PASSWORD, login, openModule } from '../helpers';
import {
    createIncident,
    ensureIncidentApprover,
    INCIDENT_APPROVER_EMAIL,
    openIncident,
    PERSONAL_DATA_INCIDENTS_API,
    submitIncidentStep,
} from './helpers';

const ROUTE = '/personal-data-incidents';

test.describe('Personal data incidents', () => {
    test('tracks lifecycle through two-person closure and downloads PDF record', async ({
        page,
    }) => {
        ensureIncidentApprover();
        await login(page, undefined, undefined, { requireDashboard: false });
        await openModule(page, ROUTE, PERSONAL_DATA_INCIDENTS_API);

        const suffix = `${Date.now()}`;
        const number = await createIncident(
            page,
            `Export anomaly review ${suffix}`,
        );

        let detail = await openIncident(page, number);
        await expect(
            detail.getByText(
                'Do not enter raw personal data such as national ID numbers',
            ),
        ).toBeVisible();

        await detail.getByRole('button', { name: 'Start assessment' }).click();
        const assessDialog = page.getByRole('dialog', {
            name: 'Start assessment',
        });
        await submitIncidentStep(page, 'assess', () =>
            assessDialog
                .getByRole('button', { name: 'Start assessment' })
                .click(),
        );
        await expect(assessDialog).toBeHidden();

        await detail
            .getByRole('button', { name: 'Record notification' })
            .click();
        const notifyDialog = page.getByRole('dialog', {
            name: 'Record notification',
        });
        const now = new Date();
        const pad = (value: number) => String(value).padStart(2, '0');
        const localTimestamp = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}T${pad(now.getHours())}:${pad(now.getMinutes())}`;
        await notifyDialog
            .locator('#incident-authority-notified-at')
            .fill(localTimestamp);
        await notifyDialog
            .locator('#incident-notification-reference')
            .fill(`REF-${suffix}`);
        await submitIncidentStep(page, 'notify', () =>
            notifyDialog
                .getByRole('button', { name: 'Record notification' })
                .click(),
        );
        await expect(notifyDialog).toBeHidden();

        await detail.getByRole('button', { name: 'Request closure' }).click();
        const requestCloseDialog = page.getByRole('dialog', {
            name: 'Request incident closure',
        });
        await requestCloseDialog
            .locator('#incident-closure-notes')
            .fill('Containment completed and access controls tightened.');
        await submitIncidentStep(page, 'request-close', () =>
            requestCloseDialog
                .getByRole('button', { name: 'Request closure' })
                .click(),
        );
        await expect(requestCloseDialog).toBeHidden();

        await expect(
            detail.getByRole('button', { name: 'Approve closure' }),
        ).toHaveCount(0);

        await login(page, INCIDENT_APPROVER_EMAIL, DEFAULT_E2E_PASSWORD, {
            requireDashboard: false,
        });
        const loaded = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                PERSONAL_DATA_INCIDENTS_API,
        );
        await page.goto(ROUTE);
        await loaded;

        detail = await openIncident(page, number);
        await detail.getByRole('button', { name: 'Approve closure' }).click();
        const confirm = page.getByRole('alertdialog');
        await submitIncidentStep(page, 'approve-close', () =>
            confirm.getByRole('button', { name: 'Approve closure' }).click(),
        );
        await expect(detail.getByText('Closed', { exact: true })).toBeVisible();

        const download = page.waitForEvent('download');
        await detail
            .getByRole('button', { name: 'Incident record (PDF)' })
            .click();
        expect((await download).suggestedFilename()).toBe(`${number}.pdf`);
    });
});
