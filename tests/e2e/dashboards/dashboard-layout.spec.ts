import { expect, test, type Page } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const PAGE_PATH = '/reports/pivot-analytics';
const LAYOUT_API = '/api/dashboard/layout';

function collectErrors(page: Page): string[] {
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (msg) => {
        if (msg.type() !== 'error') return;
        const text = msg.text();
        if (text.includes('Failed to send logs: TypeError: Failed to fetch'))
            return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });
    return errors;
}

test.describe('Dashboard widget layout', () => {
    test('opens layout customization, toggles and saves a widget, and restores the default layout', async ({
        page,
    }) => {
        const errors = collectErrors(page);

        try {
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });

            const pivotLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === '/api/analytics/pivot',
                { timeout: 30000 },
            );
            await page.goto(PAGE_PATH);
            await expectResponseOk(await pivotLoaded);
            await expect(
                page.getByRole('heading', {
                    name: 'Pivot Analytics',
                    level: 1,
                }),
            ).toBeVisible();

            const layoutLoaded = page.waitForResponse(
                (response) =>
                    response.request().method() === 'GET' &&
                    new URL(response.url()).pathname === LAYOUT_API,
            );
            await page
                .getByRole('button', {
                    name: 'Manage Dashboard Widgets',
                    exact: true,
                })
                .click();
            await expectResponseOk(await layoutLoaded);

            const dialog = page.getByRole('dialog', {
                name: 'Dashboard Widget Layout',
            });
            await expect(dialog).toBeVisible();

            const visibilitySwitch = dialog.getByRole('switch', {
                name: 'Revenue Summary Visible',
                exact: true,
            });
            await expect(visibilitySwitch).toBeVisible();
            await expect(visibilitySwitch).toHaveAttribute(
                'aria-checked',
                'true',
            );
            await visibilitySwitch.click();
            await expect(visibilitySwitch).toHaveAttribute(
                'aria-checked',
                'false',
            );

            const saveResponsePromise = page.waitForResponse(
                (response) =>
                    response.request().method() === 'PUT' &&
                    new URL(response.url()).pathname === LAYOUT_API,
            );
            await dialog
                .getByRole('button', { name: 'Save layout', exact: true })
                .click();
            const saveResponse = await saveResponsePromise;
            expect(saveResponse.status()).toBe(200);
            const savedPayload = saveResponse.request().postDataJSON() as {
                widgets: Array<{ widget_key: string; visible: boolean }>;
            };
            expect(
                savedPayload.widgets.find(
                    (widget) => widget.widget_key === 'revenue_summary',
                )?.visible,
            ).toBe(false);
            const savedBody = (await saveResponse.json()) as {
                data: {
                    customized: boolean;
                    widgets: Array<{
                        widget_key: string;
                        visible: boolean;
                    }>;
                };
            };
            expect(savedBody.data.customized).toBe(true);
            expect(
                savedBody.data.widgets.find(
                    (widget) => widget.widget_key === 'revenue_summary',
                )?.visible,
            ).toBe(false);
            await expect(
                page.getByText('Dashboard layout saved.', { exact: true }),
            ).toBeVisible();

            const resetResponsePromise = page.waitForResponse(
                (response) =>
                    response.request().method() === 'DELETE' &&
                    new URL(response.url()).pathname === LAYOUT_API,
            );
            await dialog
                .getByRole('button', {
                    name: 'Reset to default',
                    exact: true,
                })
                .click();
            const resetResponse = await resetResponsePromise;
            expect(resetResponse.status()).toBe(200);
            const resetBody = (await resetResponse.json()) as {
                data: {
                    customized: boolean;
                    widgets: Array<{
                        widget_key: string;
                        visible: boolean;
                    }>;
                };
            };
            expect(resetBody.data.customized).toBe(false);
            expect(
                resetBody.data.widgets.every((widget) => widget.visible),
            ).toBe(true);
            await expect(
                page.getByText('Dashboard layout reset to default.', {
                    exact: true,
                }),
            ).toBeVisible();
            await expect(visibilitySwitch).toHaveAttribute(
                'aria-checked',
                'true',
            );

            expect(errors).toEqual([]);
        } finally {
            const token = await page
                .evaluate(() => localStorage.getItem('api_token'))
                .catch(() => null);
            if (token) {
                const response = await page.request.delete(LAYOUT_API, {
                    headers: {
                        Accept: 'application/json',
                        Authorization: `Bearer ${token}`,
                    },
                });
                expect(response.status()).toBe(200);
            }
        }
    });
});
