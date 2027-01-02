import { expect, test, type Page } from '@playwright/test';

import { openPortalLogin, portalFixtures, submitPortalLogin } from './helpers';

interface CreatedTicket {
    ulid: string;
    ticket_number: string;
    status: string;
}

async function staffRequest(
    page: Page,
    token: string,
    method: 'POST' | 'GET',
    path: string,
    data?: unknown,
): Promise<{ status: number; json: Record<string, unknown> }> {
    const response = await page.request.fetch(path, {
        method,
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
            ...(data !== undefined
                ? { 'Content-Type': 'application/json' }
                : {}),
        },
        data,
    });

    let json: Record<string, unknown> = {};
    try {
        json = (await response.json()) as Record<string, unknown>;
    } catch {
        json = {};
    }

    return { status: response.status(), json };
}

test.describe('Customer portal support tickets', () => {
    test('customer creates a ticket, replies, and sees public staff updates while internal notes stay hidden', async ({
        page,
    }) => {
        test.setTimeout(180000);
        const fixtures = portalFixtures();
        const suffix = `${Date.now().toString(36)}${Math.floor(Math.random() * 900 + 100)}`;
        const subject = `Portal billing question ${suffix}`;
        const description = `Please clarify invoice total ${suffix}.`;
        const customerReply = `Customer follow-up ${suffix}.`;
        const staffReply = `Staff public answer ${suffix}.`;
        const internalNote = `INTERNAL_ONLY_${suffix}`;

        await openPortalLogin(page, 'en');
        await submitPortalLogin(
            page,
            fixtures,
            fixtures.customer.email,
            fixtures.password,
        );
        await page.waitForURL('**/portal/customer');

        const staffToken = await page.evaluate(() =>
            localStorage.getItem('api_token'),
        );
        expect(staffToken, 'admin api_token must stay available').toBeTruthy();

        const ticketsLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    '/api/portal/v1/customer/support-tickets',
        );
        await page
            .getByRole('tab', { name: 'Support Tickets', exact: true })
            .click();
        expect((await ticketsLoaded).status()).toBe(200);

        await page.getByTestId('portal-ticket-create-open').click();
        const createDialog = page.getByTestId('portal-ticket-create-dialog');
        await expect(createDialog).toBeVisible();

        await createDialog.locator('#portal-ticket-subject').fill(subject);
        await createDialog
            .locator('#portal-ticket-description')
            .fill(description);
        await createDialog
            .getByRole('combobox', { name: 'Category', exact: true })
            .click();
        await page
            .getByRole('option', { name: 'Billing', exact: true })
            .click();
        await createDialog
            .getByRole('combobox', { name: 'Priority', exact: true })
            .click();
        await page.getByRole('option', { name: 'High', exact: true }).click();

        const listReloaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    '/api/portal/v1/customer/support-tickets',
        );
        const createdResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    '/api/portal/v1/customer/support-tickets',
        );
        await createDialog.getByTestId('portal-ticket-create-submit').click();
        const created = await createdResponse;
        expect(created.status()).toBe(201);
        const ticket = ((await created.json()) as { data: CreatedTicket }).data;
        expect(ticket.status).toBe('open');
        expect(ticket.ticket_number).toMatch(/^TKT-/);
        expect((await listReloaded).status()).toBe(200);
        await expect(createDialog).toBeHidden();

        const row = page
            .getByTestId('portal-tickets')
            .locator('tr')
            .filter({ hasText: ticket.ticket_number })
            .first();
        await expect(row).toBeVisible();
        await expect(row).toContainText(subject);
        await expect(row).toContainText('Open');

        const detailLoaded = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    `/api/portal/v1/customer/support-tickets/${ticket.ulid}`,
        );
        await page.getByTestId(`portal-tickets-view-${ticket.ulid}`).click();
        expect((await detailLoaded).status()).toBe(200);

        const detailDialog = page.getByTestId('portal-ticket-detail-dialog');
        await expect(detailDialog).toBeVisible();
        await expect(detailDialog).toContainText(ticket.ticket_number);
        await expect(detailDialog).toContainText(subject);
        await expect(detailDialog).toContainText(description);
        await expect(detailDialog).toContainText('Open');

        await detailDialog.locator('#portal-ticket-reply').fill(customerReply);
        const commentResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/portal/v1/customer/support-tickets/${ticket.ulid}/comments`,
        );
        await detailDialog.getByTestId('portal-ticket-reply-submit').click();
        expect((await commentResponse).status()).toBe(201);
        await expect(
            detailDialog.getByTestId('portal-ticket-comments'),
        ).toContainText(customerReply);

        const internal = await staffRequest(
            page,
            staffToken as string,
            'POST',
            `/api/support-tickets/${ticket.ulid}/comments`,
            { body: internalNote, is_internal: true },
        );
        expect(internal.status, JSON.stringify(internal.json)).toBe(201);

        const publicReply = await staffRequest(
            page,
            staffToken as string,
            'POST',
            `/api/support-tickets/${ticket.ulid}/comments`,
            { body: staffReply, is_internal: false },
        );
        expect(publicReply.status, JSON.stringify(publicReply.json)).toBe(201);

        const transition = await staffRequest(
            page,
            staffToken as string,
            'POST',
            `/api/support-tickets/${ticket.ulid}/transition`,
            { status: 'in_progress' },
        );
        expect(transition.status, JSON.stringify(transition.json)).toBe(200);

        await detailDialog
            .getByRole('button', { name: 'Close', exact: true })
            .first()
            .click();
        await expect(detailDialog).toBeHidden();

        const listRefreshed = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    '/api/portal/v1/customer/support-tickets',
        );
        await page
            .getByRole('button', { name: 'Refresh', exact: true })
            .click();
        expect((await listRefreshed).status()).toBe(200);
        await expect(row).toContainText('In progress');

        const detailRefreshed = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    `/api/portal/v1/customer/support-tickets/${ticket.ulid}`,
        );
        await page.getByTestId(`portal-tickets-view-${ticket.ulid}`).click();
        expect((await detailRefreshed).status()).toBe(200);
        await expect(detailDialog).toBeVisible();
        await expect(detailDialog).toContainText('In progress');
        await expect(
            detailDialog.getByTestId('portal-ticket-comments'),
        ).toContainText(staffReply);
        await expect(
            detailDialog.getByTestId('portal-ticket-comments'),
        ).toContainText(customerReply);
        await expect(detailDialog).not.toContainText(internalNote);
        await expect(page.getByText(internalNote)).toHaveCount(0);

        await detailDialog
            .getByRole('button', { name: 'Close', exact: true })
            .first()
            .click();
        await expect(detailDialog).toBeHidden();

        const resolved = await staffRequest(
            page,
            staffToken as string,
            'POST',
            `/api/support-tickets/${ticket.ulid}/transition`,
            { status: 'resolved' },
        );
        expect(resolved.status, JSON.stringify(resolved.json)).toBe(200);

        const listAfterResolve = page.waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).pathname ===
                    '/api/portal/v1/customer/support-tickets',
        );
        await page
            .getByRole('button', { name: 'Refresh', exact: true })
            .click();
        expect((await listAfterResolve).status()).toBe(200);
        await expect(row).toContainText('Resolved');
    });
});
