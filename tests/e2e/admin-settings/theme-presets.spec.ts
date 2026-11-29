import { expect, test, type Page, type Response } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

const SAVE_GENERAL_TESTID = 'save-general-settings';
const ACTIVE_SIDEBAR_ITEM =
    '[data-sidebar="menu-sub-button"][data-active="true"]';

async function openGeneralSettings(page: Page): Promise<void> {
    await page.goto('/admin-settings');
    await expect(page.getByText('General Settings')).toBeVisible();
}

async function ensureAdminMenuOpen(page: Page): Promise<void> {
    const adminButton = page.getByRole('button', {
        name: 'Admin',
        exact: true,
    });

    if (!(await adminButton.isVisible())) {
        return;
    }

    if ((await adminButton.getAttribute('data-state')) !== 'open') {
        await adminButton.click();
    }
}

async function selectPreset(page: Page, preset: string): Promise<void> {
    await page.getByTestId(`theme-preset-${preset}`).click();
}

async function saveGeneral(page: Page): Promise<void> {
    const postResponse = page.waitForResponse(
        (response: Response) =>
            response.url().includes('/api/admin-settings') &&
            ['POST', 'PUT'].includes(response.request().method()),
    );
    const refreshResponse = page.waitForResponse(
        (response: Response) =>
            response.url().includes('/api/admin-settings') &&
            response.request().method() === 'GET',
    );

    await page.getByTestId(SAVE_GENERAL_TESTID).click();

    await expectResponseOk(await postResponse);
    await expectResponseOk(await refreshResponse);
}

async function readPrimaryBackground(page: Page): Promise<string> {
    // Move the pointer off the button so the `hover:bg-primary/90` state does
    // not skew the base background color we compare against.
    await page.mouse.move(0, 0);

    return page
        .getByTestId(SAVE_GENERAL_TESTID)
        .evaluate((element) => getComputedStyle(element).backgroundColor);
}

async function readActiveSidebarShadow(page: Page): Promise<string> {
    const activeItem = page.locator(ACTIVE_SIDEBAR_ITEM).first();
    await expect(activeItem).toBeVisible();

    return activeItem.evaluate(
        (element) => getComputedStyle(element).boxShadow,
    );
}

async function resetToNeutral(page: Page): Promise<void> {
    await openGeneralSettings(page);
    await selectPreset(page, 'neutral');
    await saveGeneral(page);
}

test.describe('Admin Settings theme color presets', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        await resetToNeutral(page);
    });

    test.afterEach(async ({ page }) => {
        try {
            await resetToNeutral(page);
        } catch (error) {
            console.warn('Theme preset reset failed', error);
        }
    });

    test('blue preset themes primary button and sidebar, persists after reload and login', async ({
        page,
    }) => {
        await ensureAdminMenuOpen(page);

        const neutralPrimary = await readPrimaryBackground(page);
        const neutralSidebarShadow = await readActiveSidebarShadow(page);

        await selectPreset(page, 'blue');

        await expect
            .poll(() => readPrimaryBackground(page))
            .not.toBe(neutralPrimary);
        await expect
            .poll(() => readActiveSidebarShadow(page))
            .not.toBe(neutralSidebarShadow);

        const bluePrimary = await readPrimaryBackground(page);
        const blueSidebarShadow = await readActiveSidebarShadow(page);

        await saveGeneral(page);

        await expect.poll(() => readPrimaryBackground(page)).toBe(bluePrimary);

        await page.reload();
        await expect(page.getByText('General Settings')).toBeVisible();
        await ensureAdminMenuOpen(page);

        await expect.poll(() => readPrimaryBackground(page)).toBe(bluePrimary);
        await expect
            .poll(() => readActiveSidebarShadow(page))
            .toBe(blueSidebarShadow);
        await expect(page.getByTestId('theme-preset-blue')).toHaveAttribute(
            'aria-checked',
            'true',
        );

        await page.evaluate(() => localStorage.removeItem('api_token'));
        await page.context().clearCookies();
        await page.goto('/login');

        const loginButton = page.locator('[data-test="login-button"]');
        await expect(loginButton).toBeVisible();
        await expect
            .poll(() =>
                loginButton.evaluate(
                    (element) => getComputedStyle(element).backgroundColor,
                ),
            )
            .toBe(bluePrimary);

        await login(page, undefined, undefined, { requireDashboard: false });
        await resetToNeutral(page);

        await expect
            .poll(() => readPrimaryBackground(page))
            .toBe(neutralPrimary);
        await expect
            .poll(() => readActiveSidebarShadow(page))
            .toBe(neutralSidebarShadow);
        await expect(page.getByTestId('theme-preset-neutral')).toHaveAttribute(
            'aria-checked',
            'true',
        );
    });
});
