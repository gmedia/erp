import { expect, test } from '@playwright/test';
import { login, openModule } from '../helpers';

const ROUTE = '/support-tickets';
const API = '/api/support-tickets';

test.describe('Support tickets', () => {
    test('creates a ticket, opens ULID detail, posts internal note and reply, and transitions status', async ({
        page,
    }) => {
        const suffix = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
        const subject = `Billing inquiry ${suffix}`;

        await login(page, undefined, undefined, { requireDashboard: false });
        await openModule(page, ROUTE, API);

        await page.getByTestId('add-button').click();
        const dialog = page.getByRole('dialog', {
            name: 'Create Support Ticket',
        });
        await dialog.getByLabel('Subject').fill(subject);
        await dialog
            .getByLabel('Description')
            .fill('Customer requested clarification on invoice totals.');

        const createdResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === API &&
                response.request().method() === 'POST',
        );
        await dialog.getByRole('button', { name: 'Save' }).click();
        const created = await (await createdResponse).json();
        const ulid: string = created.data.ulid;
        const ticketNumber: string = created.data.ticket_number;

        await expect(page.getByText(ticketNumber)).toBeVisible();
        await page.getByRole('link', { name: ticketNumber }).click();

        await expect(page).toHaveURL(new RegExp(`/support-tickets/${ulid}$`));
        await expect(page.getByText(subject)).toBeVisible();

        // Post an internal note
        await page
            .getByLabel('Message')
            .fill('Internal triage: checking invoice tax lines.');
        await page.getByLabel('Save as internal note').click();
        const noteResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === `${API}/${ulid}/comments`,
        );
        await page.getByRole('button', { name: 'Add Internal Note' }).click();
        expect((await noteResponse).status()).toBe(201);
        await expect(
            page.getByText('Internal triage: checking invoice tax lines.'),
        ).toBeVisible();
        await expect(page.getByLabel('Message')).toHaveValue('');

        // Post a customer-visible reply
        await page.getByLabel('Save as internal note').click();
        await page
            .getByLabel('Message')
            .fill('We reviewed your invoice and confirmed the breakdown.');
        const replyResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === `${API}/${ulid}/comments`,
        );
        await page.getByRole('button', { name: 'Send Reply' }).click();
        expect((await replyResponse).status()).toBe(201);
        await expect(
            page.getByText(
                'We reviewed your invoice and confirmed the breakdown.',
            ),
        ).toBeVisible();

        // Transition status to In Progress
        const transitionResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                `${API}/${ulid}/transition`,
        );
        await page.getByRole('button', { name: 'Move to In Progress' }).click();
        expect((await transitionResponse).status()).toBe(200);
        await expect(
            page.getByRole('button', { name: 'Delete Ticket' }),
        ).toHaveCount(0);
    });
});
