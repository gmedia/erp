import {
    APIRequestContext,
    Locator,
    Page,
    Response as PlaywrightResponse,
    expect,
} from '@playwright/test';

type ApiResponseMatcher = string | RegExp | ((url: string) => boolean);

export const APPLY_FILTERS_LABEL = {
    en: 'Apply Filters',
    id: 'Terapkan filter',
} as const;

export async function expectResponseOk(response: PlaywrightResponse): Promise<void> {
    const status = response.status();
    if (status < 400) {
        return;
    }
    const body = await response.text().catch(() => '<body unavailable>');
    expect(
        status,
        `${response.request().method()} ${response.url()} -> ${body.slice(0, 500)}`,
    ).toBeLessThan(400);
}

const pageDebugListenersAttached = new WeakSet<Page>();
export const DEFAULT_E2E_EMAIL = process.env.APP_ADMIN ?? 'admin@example.com';
export const DEFAULT_E2E_PASSWORD = 'password';

interface LoginOptions {
    requireDashboard?: boolean;
}

export const E2E_DELEGATE_EMAIL = 'manager.hr@example.com';

const ensuredDelegations = new Set<number>();

async function ensureAdminDelegation(
    api: APIRequestContext,
    adminHeaders: Record<string, string>,
    delegateId: number,
): Promise<void> {
    const meResponse = await api.get('/api/me', { headers: adminHeaders });
    expect(meResponse.ok()).toBeTruthy();
    const me = (await meResponse.json()) as { id?: number; user?: { id?: number } };
    const adminId = me.user?.id ?? me.id;
    if (!adminId) throw new Error('Could not resolve admin user id');
    if (ensuredDelegations.has(adminId)) return;

    const inDays = (days: number) =>
        new Date(Date.now() + days * 24 * 60 * 60 * 1000).toISOString().slice(0, 10);

    const delegation = await api.post('/api/approval-delegations', {
        headers: adminHeaders,
        data: {
            delegator_user_id: adminId,
            delegate_user_id: delegateId,
            approvable_type: null,
            start_date: inDays(-1),
            end_date: inDays(1),
            is_active: true,
        },
    });
    expect(delegation.ok()).toBeTruthy();
    ensuredDelegations.add(adminId);
}

async function delegateAndLogin(page: Page): Promise<{ delegateId: number; delegateToken: string }> {
    const adminToken = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!adminToken) throw new Error('api_token missing from browser localStorage');

    const api = page.context().request;
    const adminHeaders = { Accept: 'application/json', Authorization: `Bearer ${adminToken}` };

    const delegateLogin = await api.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: { email: E2E_DELEGATE_EMAIL, password: DEFAULT_E2E_PASSWORD },
    });
    expect(delegateLogin.ok()).toBeTruthy();
    const login = (await delegateLogin.json()) as { token?: string; user?: { id?: number } };
    const delegateId = login.user?.id;
    const delegateToken = login.token;
    if (!delegateId || !delegateToken) throw new Error('Delegate login returned no token');

    await ensureAdminDelegation(api, adminHeaders, delegateId);

    return { delegateId, delegateToken };
}

export async function approveApprovableAsDelegate(
    page: Page,
    approvableId: number,
    comments = 'E2E approved',
    approvableType?: string,
): Promise<void> {
    const { delegateToken } = await delegateAndLogin(page);
    const api = page.context().request;

    const delegateHeaders = { Accept: 'application/json', Authorization: `Bearer ${delegateToken}` };
    const inbox = await api.get('/api/my-approvals', { headers: delegateHeaders });
    expect(inbox.ok()).toBeTruthy();
    const payload = (await inbox.json()) as {
        pending?: Array<{
            request?: { id?: number; ulid?: string; approvable_id?: number; approvable_type?: string };
        }>;
    };
    const step = payload.pending?.find(
        (item) =>
            item.request?.approvable_id === approvableId &&
            (approvableType === undefined || item.request?.approvable_type === approvableType),
    );
    const requestUlid = step?.request?.ulid;
    if (!requestUlid) throw new Error(`No pending approval for approvable ${approvableId}`);

    const approve = await api.post(`/api/my-approvals/${requestUlid}/approve`, {
        headers: delegateHeaders,
        data: { comments },
    });
    expect(approve.ok()).toBeTruthy();
}

export async function approveViaScreenAsDelegate(
    page: Page,
    documentText: string,
    extraDialogText?: string,
    confirmResponseMatch = '/api/my-approvals/',
): Promise<void> {
    if (!documentText.trim()) {
        throw new Error('approveViaScreenAsDelegate: documentText must not be empty');
    }

    await delegateAndLogin(page);
    await page.context().clearCookies();
    await login(page, E2E_DELEGATE_EMAIL, DEFAULT_E2E_PASSWORD, { requireDashboard: false });

    await page.goto('/my-approvals');
    await expect(page.getByRole('tab', { name: /Pending/i })).toBeVisible();

    const card = page
        .locator('div')
        .filter({ has: page.getByRole('button', { name: /^Approve$/ }) })
        .filter({ hasText: documentText })
        .last();
    await expect(card.getByText(documentText).first()).toBeVisible({ timeout: 15000 });
    await expect(card).toBeVisible({ timeout: 15000 });
    await card.getByRole('button', { name: /^Approve$/ }).click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    if (extraDialogText) {
        await expect(dialog.getByText(extraDialogText)).toBeVisible();
    }

    const approveResponse = page.waitForResponse(
        (response) =>
            response.url().includes(confirmResponseMatch) &&
            response.request().method() === 'POST',
    );
    await page.getByRole('button', { name: 'Confirm Approval', exact: true }).click();
    await expectResponseOk(await approveResponse);
}

function matchesApiUrl(url: string, matcher: ApiResponseMatcher): boolean {
    if (typeof matcher === 'string') {
        return url.includes(matcher);
    }

    if (matcher instanceof RegExp) {
        return matcher.test(url);
    }

    return matcher(url);
}

export async function waitForApiAfterAction(
    page: Page,
    matcher: ApiResponseMatcher,
    action: () => Promise<unknown>,
    timeout = 10000,
): Promise<void> {
    const responsePromise = page.waitForResponse(
        (response) => matchesApiUrl(response.url(), matcher),
        { timeout },
    );

    await action();
    await expectResponseOk(await responsePromise);
}

export async function reloadAndWaitForApi(
    page: Page,
    matcher: ApiResponseMatcher,
    timeout = 10000,
): Promise<void> {
    await waitForApiAfterAction(page, matcher, () => page.reload(), timeout);
}

export async function searchAndWaitForApi(
    page: Page,
    searchInput: ReturnType<Page['getByPlaceholder']>,
    value: string,
    matcher: ApiResponseMatcher,
    timeout = 10000,
): Promise<void> {
    if ((await searchInput.inputValue()) === value) {
        await searchInput.clear();
        await searchInput.press('Enter');
        await expect(searchInput).toHaveValue('');
    }

    const responsePromise = page
        .waitForResponse(
            (response) =>
                response.request().method() === 'GET' &&
                matchesApiUrl(response.url(), matcher),
            { timeout },
        )
        .catch((error: unknown) => {
            const reason = error instanceof Error ? error.message : String(error);
            throw new Error(
                `searchAndWaitForApi: tidak ada respons GET yang cocok setelah mencari "${value}" dalam ${timeout}ms. ${reason}`,
            );
        });

    await searchInput.fill(value);
    await searchInput.press('Enter');

    await expectResponseOk(await responsePromise);
}

export async function expectImportDialogWithoutStructureCheck(
    page: Page,
    path: string,
    waitForReady?: () => Promise<void>,
): Promise<void> {
    await page.goto(path);
    await waitForReady?.();

    const importButton = page
        .getByRole('button', { name: /^(import|impor)$/i })
        .first();
    await expect(importButton).toBeVisible({ timeout: 15000 });
    await importButton.click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('import-structure-check')).toHaveCount(0);
    await expect(
        dialog.getByTestId('import-structure-check-button'),
    ).toHaveCount(0);
}

export async function changeDateFieldValue(
    page: Page,
    dialog: Locator,
    label: string,
): Promise<string> {
    const trigger = dialog.getByRole('button', {
        name: label,
        exact: true,
    });
    await expect(trigger).toBeVisible();
    await trigger.click();

    // Calendar popovers are portaled to <body> and Radix keeps a closing
    // popover mounted (data-state="closed") until its exit animation ends, so
    // a global `.last()` can resolve to that detaching sibling. Scope to the
    // single open calendar popover, then wait until it is fully rendered.
    const calendar = page
        .locator('[data-slot="popover-content"][data-state="open"]')
        .filter({ has: page.locator('[data-slot="calendar"]') });
    await expect(calendar).toBeVisible();

    // Read the 15th of the currently shown month (single view, so unambiguous)
    // to derive the previous month's 15th as the target date.
    const shownDay15 = calendar
        .locator('button[data-date]')
        .filter({ hasText: /^15$/ })
        .first();
    await expect(shownDay15).toBeVisible();
    const [year, month] = ((await shownDay15.getAttribute('data-date')) ?? '')
        .split('-')
        .map(Number);
    const targetDate =
        month === 1
            ? `${year - 1}-12-15`
            : `${year}-${String(month - 1).padStart(2, '0')}-15`;

    // Click via the auto-waiting action (waits on actionTimeout) rather than a
    // short expect, so a slow month-nav button render does not trip a 5s gate.
    await calendar
        .getByRole('button', { name: 'Go to the Previous Month' })
        .click();

    // The month transition keeps the old month mounted briefly, so a text
    // "15" match is ambiguous. Target the exact data-date of the previous
    // month's 15th, which is unique.
    const dayButton = calendar.locator(`button[data-date="${targetDate}"]`);
    await expect(dayButton).toBeVisible();

    const expectedDate = await dayButton.getAttribute('data-date');
    // Clicking an already-selected day deselects it (react-day-picker single
    // mode), which a prior --repeat-each run can cause. Only click when needed.
    if ((await dayButton.getAttribute('data-selected-single')) !== 'true') {
        await dayButton.click();
    } else {
        // Keep the existing value but close the popover like a selection does.
        await page.keyboard.press('Escape');
    }

    // Selecting a day closes the calendar popover, so the day button unmounts
    // with it. Assert the popover is gone instead of the day button state.
    await expect(calendar).toBeHidden();

    expect(expectedDate).not.toBeNull();

    return expectedDate ?? '';
}

export async function ensureAppOrigin(page: Page): Promise<void> {
    const currentUrl = page.url();

    if (currentUrl.startsWith('http://') || currentUrl.startsWith('https://')) {
        return;
    }

    let lastError: unknown;

    for (let attempt = 0; attempt < 3; attempt++) {
        try {
            await page.goto('/login', {
                waitUntil: 'domcontentloaded',
                timeout: 60000,
            });
            return;
        } catch (error) {
            lastError = error;
            const message =
                error instanceof Error ? error.message : String(error);
            const retriable =
                message.includes('net::ERR_ABORTED') ||
                message.toLowerCase().includes('frame was detached') ||
                message.toLowerCase().includes('navigation');

            if (!retriable) {
                throw error;
            }

            // Backoff sebelum retry navigasi; tidak ada elemen UI yang bisa ditunggu saat navigasi gagal.
            await page.waitForTimeout(750);
        }
    }

    throw lastError instanceof Error ? lastError : new Error(String(lastError));
}

// Generic entity creation helper
export interface EntityField {
    name: string;
    type: 'text' | 'email' | 'select' | 'textarea';
    selector?: string;
    defaultValue: string;
    optionSelector?: string;
}

export interface EntityConfig {
    route: string;
    fields: EntityField[];
    returnField: string; // field name to return as identifier
}

/**
 * Generic function to create any entity via the UI.
 *
 * @param page - Playwright Page object.
 * @param config - Entity configuration.
 * @param overrides - Optional field overrides.
 * @returns The unique identifier field value used for the created entity.
 */
export async function openModule(
    page: Page,
    route: string,
    apiPath: string,
): Promise<void> {
    await login(page, undefined, undefined, { requireDashboard: false });
    const basePath = apiPath.replace(/\/+$/, '');
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === basePath,
        { timeout: 15000 },
    );
    await page.goto(route);
    await expectResponseOk(await responsePromise);
}

const ASYNC_SELECT_POPOVER_SELECTOR =
    '[data-slot="popover-content"][data-state="open"], [role="listbox"]:visible';
const ASYNC_SELECT_OPTION_SELECTOR = '[role="option"], ul[aria-busy] button';

async function fillAsyncSelectSearch(
    popover: Locator,
    value: string,
): Promise<void> {
    // Locale-agnostic: the placeholder may be "Search..." or "Cari...".
    const searchInput = popover.locator('input').first();
    if ((await searchInput.count()) > 0) {
        await searchInput.fill(value);
    }
}

async function clickAsyncSelectOption(option: Locator): Promise<void> {
    try {
        await option.scrollIntoViewIfNeeded({ timeout: 3000 });
        await option.click({ timeout: 5000 });
    } catch (error) {
        const message = error instanceof Error ? error.message : String(error);
        if (!/outside of the viewport/i.test(message)) {
            throw error;
        }
        // Popover taller than the viewport (e.g. inside a tall modal): a
        // dispatched click avoids viewport hit-testing but still fires the
        // React onClick handler.
        await option.dispatchEvent('click');
    }
}

/**
 * Opens the combobox popover idempotently: a click that lands while the host
 * dialog is still animating/refocusing can be swallowed, so retry only when
 * the combobox is not already expanded (never toggles an open popover shut).
 */
async function openAsyncSelectPopover(
    page: Page,
    combobox: Locator,
): Promise<Locator> {
    await expect(combobox).toBeVisible();
    const popover = page.locator(ASYNC_SELECT_POPOVER_SELECTOR).last();
    await expect(async () => {
        if ((await combobox.getAttribute('aria-expanded')) !== 'true') {
            await combobox.click();
        }
        await expect(combobox).toHaveAttribute('aria-expanded', 'true', {
            timeout: 2000,
        });
        await expect(popover).toBeVisible({ timeout: 2000 });
    }).toPass({ timeout: 15000 });
    return popover;
}

/**
 * Pins a role-based combobox locator to its concrete DOM element. While a
 * modal popover is open Radix marks the rest of the page aria-hidden, so the
 * original getByRole locator stops matching and cannot be asserted against.
 */
async function pinCombobox(page: Page, combobox: Locator): Promise<Locator> {
    const pinId = `e2e-select-${Math.random().toString(36).slice(2)}`;
    await combobox.evaluate(
        (el, id) => el.setAttribute('data-e2e-pin', id),
        pinId,
    );
    return page.locator(`[data-e2e-pin="${pinId}"]`);
}

/**
 * Opens an AsyncSelect/Select combobox, searches for `value` inside the active
 * popover only, and picks the matching option without viewport flakiness.
 */
export async function selectAsyncOption(
    page: Page,
    combobox: Locator,
    value: string,
): Promise<void> {
    await expect(combobox).toBeVisible();
    const pinned = await pinCombobox(page, combobox);
    const popover = await openAsyncSelectPopover(page, pinned);

    await fillAsyncSelectSearch(popover, value);

    const option = popover
        .locator(ASYNC_SELECT_OPTION_SELECTOR)
        .filter({ hasText: new RegExp(value, 'i') })
        .first();
    await expect(option).toBeVisible();
    // Wait until AsyncSelect finished fetching so options stop shifting.
    await expect(popover.locator('ul[aria-busy="true"]')).toHaveCount(0);

    await clickAsyncSelectOption(option);

    await expect(pinned).toHaveAttribute('aria-expanded', 'false', {
        timeout: 10000,
    });
    await expect(popover).toBeHidden({ timeout: 10000 });
}

export async function createEntity(
    page: Page,
    config: EntityConfig,
    overrides: Record<string, string> = {},
): Promise<string> {
    // 1️⃣ Login
    await login(page, undefined, undefined, { requireDashboard: false });

    // 2️⃣ Navigate to entity list page
    await page.goto(config.route);

    // 3️⃣ Open the "Add Entity" dialog
    const addButton = page.getByRole('button', { name: /Add/i });
    try {
        await expect(addButton).toBeVisible({ timeout: 5000 });
    } catch (error) {
        console.error('Add button hidden. Page content:');
        console.error(await page.textContent('body'));
        await page.screenshot({
            path: 'tests/e2e/test-results/debug-add-button.png',
        });
        throw error;
    }
    await addButton.click();

    // 4️⃣ Fill the form fields
    let returnValue = '';

    for (const field of config.fields) {
        const value = overrides[field.name] ?? field.defaultValue;

        if (field.name === config.returnField) {
            returnValue = value;
        }

        if (field.type === 'select') {
            // Find the combobox by role and name (using partial match for robustness)
            const combobox = page
                .getByRole('combobox', {
                    name: new RegExp(field.selector || value, 'i'),
                })
                .first();
            await selectAsyncOption(page, combobox, value);
        } else if (field.type === 'textarea') {
            await page.fill(`textarea[name="${field.name}"]`, value);
        } else {
            await page.fill(`input[name="${field.name}"]`, value);
        }
    }

    // Ensure the dialog is visible before interacting
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    const submitButton = dialog.getByRole('button', {
        name: /Add|Tambah|Create|Buat|Update|Perbarui|Submit|Kirim/i,
    });
    await expect(submitButton).toBeVisible();
    await submitButton.click();

    // Wait for dialog to disappear with a descriptive error
    try {
        await expect(dialog).not.toBeVisible({ timeout: 15000 });
    } catch (error) {
        console.error(
            `Dialog did not close after 15s. Likely validation error or backend failure.`,
        );
        // Check for visible error messages in the dialog
        const errorMessages = await dialog
            .locator('.text-destructive, .text-destructive-foreground, .text-red-500, [role="alert"]')
            .allTextContents();
        if (errorMessages.length > 0) {
            console.error(
                `Found error messages in dialog: ${errorMessages.join(', ')}`,
            );
        }
        throw error;
    }

    return returnValue;
}

/**
 * Logs in a user using the provided credentials.
 *
 * @param page - Playwright Page object.
 * @param email - User email address. Defaults to APP_ADMIN.
 * @param password - User password. Defaults to 'password'.
 *
 * @returns A promise that resolves when navigation to the dashboard is complete.
 */
export async function login(
    page: Page,
    email = DEFAULT_E2E_EMAIL,
    password = DEFAULT_E2E_PASSWORD,
    options: LoginOptions = {},
): Promise<void> {
    const requireDashboard = options.requireDashboard ?? true;

    if (!pageDebugListenersAttached.has(page)) {
        pageDebugListenersAttached.add(page);

        // Listen for uncaught JS errors
        page.on('pageerror', (exception) => {
            console.error(`Uncaught exception: "${exception}"`);
        });

        // Listen for console errors
        page.on('console', (msg) => {
            if (msg.type() === 'error') {
                const text = msg.text();
                // Ignore known expected errors to keep test output clean
                if (
                    text.includes(
                        'Failed to send logs: TypeError: Failed to fetch',
                    )
                )
                    return; // Laravel Boost logger
                if (text.includes('the server responded with a status of 422'))
                    return; // Expected validation error
                if (text.includes('AxiosError')) return; // Expected validation error
                if (text.includes('Download the React DevTools')) return;

                console.error(`Console Error text: "${text}"`);
            }
        });
    }

    const gotoWithRetry = async (url: string): Promise<void> => {
        let lastError: unknown;
        for (let attempt = 0; attempt < 3; attempt++) {
            try {
                await page.goto(url, {
                    waitUntil: 'domcontentloaded',
                    timeout: 60000,
                });
                return;
            } catch (err) {
                lastError = err;
                const message =
                    err instanceof Error ? err.message : String(err);
                const retriable =
                    message.includes('net::ERR_ABORTED') ||
                    message.toLowerCase().includes('frame was detached') ||
                    message.toLowerCase().includes('navigation');
                if (!retriable) throw err;
                // Backoff sebelum retry navigasi; tidak ada elemen UI yang bisa ditunggu saat navigasi gagal.
                await page.waitForTimeout(750);
            }
        }
        throw lastError instanceof Error
            ? lastError
            : new Error(String(lastError));
    };

    const clearStoredAuth = async (): Promise<void> => {
        await page.context().clearCookies();
        await page.evaluate(() => {
            localStorage.removeItem('api_token');
            sessionStorage.clear();
        });
    };

    const hasReusableSession = async (
        expectedEmail: string,
    ): Promise<boolean> => {
        return page
            .evaluate(async (targetEmail) => {
                const token = localStorage.getItem('api_token');
                if (!token) {
                    return false;
                }

                try {
                    const response = await fetch('/api/me', {
                        method: 'GET',
                        headers: {
                            Accept: 'application/json',
                            Authorization: `Bearer ${token}`,
                        },
                    });

                    if (!response.ok) {
                        return false;
                    }

                    const payload = (await response.json()) as {
                        user?: { email?: string };
                    };

                    return payload.user?.email === targetEmail;
                } catch {
                    return false;
                }
            }, expectedEmail)
            .catch(() => false);
    };

    const shouldAttemptSessionReuse =
        email === DEFAULT_E2E_EMAIL && password === DEFAULT_E2E_PASSWORD;

    if (shouldAttemptSessionReuse) {
        if (page.url() === 'about:blank') {
            await gotoWithRetry('/login');
        }

        if (await hasReusableSession(email)) {
            if (requireDashboard) {
                await gotoWithRetry('/dashboard');
                await expect(page).toHaveURL(/\/dashboard/);
            }

            return;
        }
    }

    // Auth in this SPA is driven by a bearer token in localStorage, not cookies.
    // Reset the client auth state before every login so stale tokens do not redirect
    // us away from the login page or keep us logged in as the wrong user.
    await gotoWithRetry('/login');
    await clearStoredAuth();
    await gotoWithRetry('/login');

    const emailInput = page.locator('input[name="email"]');
    await page.evaluate(() => {
        document.querySelector('vite-error-overlay')?.remove();
    });
    await expect(emailInput).toBeVisible({ timeout: 15000 });
    await emailInput.fill(email);
    await page.fill('input[name="password"]', password);

    const loginResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/login') &&
            response.request().method() === 'POST',
        { timeout: 60000 },
    );
    const authStateResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/me') &&
            response.request().method() === 'GET',
        { timeout: 60000 },
    );

    await page
        .locator(
            'button[type="submit"], button[data-test="login-button"], button[data-testid="login-button"]',
        )
        .first()
        .click({ force: true });

    await expectResponseOk(await loginResponse);
    if (requireDashboard) {
        await page.waitForURL('**/dashboard', { timeout: 60000 });
    }
    await expectResponseOk(await authStateResponse);
    await expect
        .poll(async () =>
            page
                .evaluate(() => Boolean(localStorage.getItem('api_token')))
                .catch(() => false),
        )
        .toBe(true);
}

/**
 * Generic function to create an account via the UI.
 */
export async function createAccount(
    page: Page,
    overrides: Partial<{
        coa_version: string;
        code: string;
        name: string;
        type: string;
        normal_balance: string;
        is_active: boolean;
        is_cash_flow: boolean;
        description: string;
    }> = {},
): Promise<string> {
    const timestamp = Date.now();
    const defaultName = `Account ${timestamp}`;
    const defaultCode = `CODE${timestamp.toString().slice(-5)}`;

    // 1️⃣ Login
    await login(page, undefined, undefined, { requireDashboard: false });

    // 2️⃣ Navigate to Accounts page
    await page.goto('/accounts');
    await page.waitForLoadState('networkidle');

    // 3️⃣ Select COA Version if provided
    if (overrides.coa_version) {
        // Try to find the selector trigger by role or text
        const versionTrigger = page
            .getByRole('combobox')
            .or(page.locator('button'))
            .filter({ hasText: /Select COA Version|COA \d{4}/i })
            .first();
        await expect(versionTrigger).toBeVisible({ timeout: 30000 });
        await versionTrigger.click();

        const option = page.getByRole('option', {
            name: overrides.coa_version,
        });
        await expect(option).toBeVisible({ timeout: 15000 });
        await option.first().click();
        await page.waitForLoadState('networkidle');
    }

    // 4️⃣ Open the "Add Account" dialog
    const addButton = page.getByRole('button', { name: /New Root Account/i });
    await expect(addButton).toBeVisible({ timeout: 15000 });
    await addButton.click();

    // Wait for dialog to be visible
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    // 5️⃣ Fill the form fields
    const name = overrides.name ?? defaultName;
    const code = overrides.code ?? defaultCode;

    await dialog.locator('input[name="code"]').fill(code);
    await dialog.locator('input[name="name"]').fill(name);

    // Select type
    if (overrides.type) {
        const typeTrigger = dialog
            .locator('button')
            .filter({ hasText: /Asset|Liability|Equity|Revenue|Expense/i });
        await typeTrigger.click();
        await page
            .getByRole('option', { name: overrides.type, exact: true })
            .click();
    }

    // Select normal balance
    if (overrides.normal_balance) {
        const balanceTrigger = dialog
            .locator('button')
            .filter({ hasText: /Debit|Credit/i })
            .last();
        await balanceTrigger.click();
        await page
            .getByRole('option', {
                name: overrides.normal_balance,
                exact: true,
            })
            .click();
    }

    // Checkboxes
    if (overrides.is_active === false) {
        await dialog.locator('button[id="is_active"]').click();
    }
    if (overrides.is_cash_flow === true) {
        await dialog.locator('button[id="is_cash_flow"]').click();
    }

    if (overrides.description) {
        await dialog
            .locator('textarea[id="description"]')
            .fill(overrides.description);
    }

    // 6️⃣ Submit the form
    const submitButton = dialog
        .getByRole('button', { name: /Create/i })
        .first();
    await submitButton.click();

    // Wait for dialog to be hidden
    await expect(dialog).not.toBeVisible({ timeout: 15000 });

    return code;
}

/**
 * Search for an account by code or name.
 */
export async function searchAccount(page: Page, query: string): Promise<void> {
    const searchInput = page.getByPlaceholder(/Search code or name/i);
    await searchInput.waitFor({ state: 'visible' });
    await searchInput.fill(query);
    await searchInput.press('Enter');
    await page.waitForLoadState('networkidle');
}

/**
 * Edit an existing account.
 */
export async function editAccount(
    page: Page,
    code: string,
    updates: { name?: string; type?: string },
): Promise<void> {
    await searchAccount(page, code);

    const item = page.locator('div', { hasText: code }).first();
    await expect(item).toBeVisible();

    // Hover to reveal buttons
    await item.hover();

    // Aksi baris kini menu "..." standar (W4-09).
    await item.getByRole('button', { name: 'Actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Edit' }).click();

    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    if (updates.name) {
        await dialog.locator('input[name="name"]').fill(updates.name);
    }

    if (updates.type) {
        const typeTrigger = dialog
            .locator('button')
            .filter({ hasText: /Asset|Liability|Equity|Revenue|Expense/i });
        await typeTrigger.click();
        await page
            .getByRole('option', { name: updates.type, exact: true })
            .click();
    }

    const updateBtn = dialog
        .getByRole('button', { name: /Update|Save|Submit/i })
        .first();
    await updateBtn.click();

    await expect(dialog).not.toBeVisible({ timeout: 15000 });
}

/**
 * Delete an account.
 */
export async function deleteAccount(page: Page, code: string): Promise<void> {
    await searchAccount(page, code);

    // Find the row or tree item containing the code
    const item = page.locator('div', { hasText: code }).first();
    await expect(item).toBeVisible();

    // Hover to reveal buttons
    await item.hover();

    // Aksi baris kini menu "..." standar (W4-09).
    await item.getByRole('button', { name: 'Actions' }).first().click();
    await page.getByRole('menuitem', { name: 'Delete' }).click();

    // Confirm deletion in AlertDialog
    const confirmBtn = page.getByRole('button', { name: /Delete/i }).last();
    await confirmBtn.click();

    await page.waitForLoadState('networkidle');
}

// Asset Model helpers
// ---------------------------------------------------
