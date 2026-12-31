import { expect, test } from '@playwright/test';
import { DEFAULT_E2E_PASSWORD, login, openModule } from '../helpers';
import {
    APPROVER_EMAIL,
    createCustomer,
    ensureApprover,
    openRequest,
    PERSONAL_DATA_API,
    registerRequest,
    submitStep,
    uniqueSuffix,
    verifyIdentity,
} from './helpers';

const ROUTE = '/personal-data-requests';

test.describe('Personal data requests', () => {
    test('records an access request, downloads the data, and completes it', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const customer = await createCustomer(page, uniqueSuffix());
        await openModule(page, ROUTE, PERSONAL_DATA_API);
        const number = await registerRequest(page, {
            type: 'Access',
            customer: customer.name,
        });

        const detail = await openRequest(page, number);
        await expect(
            detail.getByRole('button', { name: 'Download data' }),
        ).toHaveCount(0);
        await verifyIdentity(page, detail);

        const download = page.waitForEvent('download');
        await detail.getByRole('button', { name: 'Download data' }).click();
        expect((await download).suggestedFilename()).toBe(`${number}.xlsx`);

        await detail
            .getByRole('button', { name: 'Complete', exact: true })
            .click();
        const complete = page.getByRole('dialog', {
            name: 'Complete the request',
        });
        await submitStep(page, 'complete', () =>
            complete
                .getByRole('button', { name: 'Complete', exact: true })
                .click(),
        );
        await expect(
            detail.getByText('Removed after the request was answered'),
        ).toBeVisible();
    });

    test('anonymises a customer only after a second person approves', async ({
        page,
    }) => {
        ensureApprover();
        await login(page, undefined, undefined, { requireDashboard: false });
        const customer = await createCustomer(page, uniqueSuffix());
        await openModule(page, ROUTE, PERSONAL_DATA_API);
        const number = await registerRequest(page, {
            type: 'Deletion',
            customer: customer.name,
        });

        let detail = await openRequest(page, number);
        await verifyIdentity(page, detail);
        await expect(detail.getByTestId('deletion-summary')).toBeVisible();
        await expect(
            detail.getByRole('button', { name: 'Approve deletion' }),
        ).toHaveCount(0);

        await login(page, APPROVER_EMAIL, DEFAULT_E2E_PASSWORD, {
            requireDashboard: false,
        });
        const loaded = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === PERSONAL_DATA_API,
        );
        await page.goto(ROUTE);
        await loaded;

        detail = await openRequest(page, number);
        await detail.getByRole('button', { name: 'Approve deletion' }).click();
        const approve = page.getByRole('dialog', { name: 'Approve deletion' });
        await submitStep(page, 'approve', () =>
            approve.getByRole('button', { name: 'Approve deletion' }).click(),
        );

        await detail.getByRole('button', { name: 'Anonymise now' }).click();
        const confirm = page.getByRole('alertdialog');
        await submitStep(page, 'execute', () =>
            confirm.getByRole('button', { name: 'Anonymise now' }).click(),
        );

        await expect(
            detail.getByText('Notification not recorded'),
        ).toBeVisible();
        await expect(detail.getByText(customer.name)).toHaveCount(0);
        await expect(detail.getByText(/^ANON-CUSTOMERS-\d+$/)).toBeVisible();

        const download = page.waitForEvent('download');
        await detail
            .getByRole('button', { name: 'Deletion record (PDF)' })
            .click();
        expect((await download).suggestedFilename()).toBe(`${number}.pdf`);
    });
});
