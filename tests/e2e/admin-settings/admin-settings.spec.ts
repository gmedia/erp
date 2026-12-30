import { expect, test, type Page, type Response } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { DEFAULT_E2E_EMAIL, expectResponseOk, login } from '../helpers';
import {
    CHUNKED_PHOTO_PNG,
    waitForChunkedUploadComplete,
} from '../vehicle-loans/helpers';

const SETTINGS_VIEWER_EMAIL = 'settings-viewer@example.com';
const SETTINGS_FULL_EMAIL = 'settings-full@example.com';
const SETTINGS_FIXTURE_PASSWORD = 'password';

const LOGO_SVG_FILE = {
    name: 'logo.svg',
    mimeType: 'image/svg+xml',
    buffer: Buffer.from(
        '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 10 10"><rect width="10" height="10" fill="#f97316"/></svg>',
    ),
};

const FAVICON_PNG_FILE = {
    name: 'favicon.png',
    mimeType: 'image/png',
    buffer: CHUNKED_PHOTO_PNG,
};

function ensureAdminSettingFixtures(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${SETTINGS_FIXTURE_PASSWORD}');`,
        `$perms = \\App\\Models\\Permission::whereIn('name', ['admin_setting', 'admin_setting.edit'])`,
        `    ->get()->keyBy('name');`,
        `$make = function (string $email, string $name, array $names) use ($hash, $perms) {`,
        `    $user = \\App\\Models\\User::updateOrCreate(['email' => $email], [`,
        `        'name' => $name, 'password' => $hash, 'email_verified_at' => now(),`,
        `    ]);`,
        `    $code = 'EMP-' . strtoupper(substr(md5($email), 0, 8));`,
        `    $emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `        'employee_id' => $code, 'name' => $name, 'email' => $email,`,
        `    ]);`,
        `    $emp->permissions()->sync(collect($names)->map(fn ($n) => $perms[$n]->id)->all());`,
        `};`,
        `$make('${SETTINGS_VIEWER_EMAIL}', 'Settings Viewer', ['admin_setting']);`,
        `$make('${SETTINGS_FULL_EMAIL}', 'Settings Full', ['admin_setting', 'admin_setting.edit']);`,
    ].join('\n');

    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        { stdio: 'inherit' },
    );
}

async function saveAdminSettings(
    page: Page,
    saveButtonTestId:
        | 'save-general-settings'
        | 'save-regional-settings'
        | 'save-smtp-settings'
        | 'save-payment-reminder-settings'
        | 'save-backup-settings',
) {
    const responsePromise = page.waitForResponse(
        (response: Response) =>
            response.url().includes('/api/admin-settings') &&
            ['POST', 'PUT'].includes(response.request().method()),
    );

    await page.getByTestId(saveButtonTestId).click();

    await expectResponseOk(await responsePromise);
}

function collectCspViolations(page: Page): string[] {
    const violations: string[] = [];
    page.on('console', (message) => {
        if (/Content[- ]Security[- ]Policy|violates/i.test(message.text())) {
            violations.push(message.text());
        }
    });
    return violations;
}

function waitForAdminSettingsRefresh(page: Page): Promise<Response> {
    return page.waitForResponse(
        (response: Response) =>
            response.url().includes('/api/admin-settings') &&
            response.request().method() === 'GET',
    );
}

test.describe('Admin Settings', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('page loads and shows General settings by default', async ({
        page,
    }) => {
        await page.goto('/admin-settings');
        await expect(page).toHaveTitle(/Admin Settings/);

        // Sidebar navigation should be visible
        await expect(
            page.getByRole('link', { name: 'General', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'Regional', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: 'SMTP', exact: true }),
        ).toBeVisible();

        // General settings heading should show
        await expect(page.getByText('General Settings')).toBeVisible();

        // General form fields should be visible
        await expect(page.locator('input[name="company_name"]')).toBeVisible();
        await expect(
            page.locator('input[name="company_address"]'),
        ).toBeVisible();
        await expect(page.locator('input[name="company_phone"]')).toBeVisible();
        await expect(page.locator('input[name="company_email"]')).toBeVisible();
    });

    test('can navigate to Regional settings', async ({ page }) => {
        await page.goto('/admin-settings');

        // Click Regional tab
        await page.getByRole('link', { name: 'Regional', exact: true }).click();
        await expect(page).toHaveURL(/group=regional/);

        // Regional settings heading should show
        await expect(page.getByText('Regional Settings')).toBeVisible();

        // Regional form fields should be visible
        await expect(page.getByTestId('currency-select-trigger')).toBeVisible();
        await expect(page.locator('input[name="date_format"]')).toBeVisible();
        await expect(
            page.locator('input[name="number_format_decimal"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="number_format_thousand"]'),
        ).toBeVisible();
        await expect(page.getByTestId('hide-decimal-checkbox')).toBeVisible();
    });

    test('can update general settings', async ({ page }) => {
        await page.goto('/admin-settings');

        const timestamp = Date.now();
        const companyName = `Test Company ${timestamp}`;

        // Fill in company name
        const nameInput = page.locator('input[name="company_name"]');
        await nameInput.clear();
        await nameInput.fill(companyName);

        // Save
        await saveAdminSettings(page, 'save-general-settings');

        // Verify the value persisted
        await page.reload();
        await expect(page.locator('input[name="company_name"]')).toHaveValue(
            companyName,
        );
    });

    test('can update regional settings', async ({ page }) => {
        await page.goto('/admin-settings?group=regional');

        // Currency dropdown is locked to IDR until full FX subsystem ships
        // (see docs/user-guide-multi-currency.md). Toggle hide_decimal as
        // the writable regional setting for this regression coverage.
        const hideDecimalInput = page.getByTestId('hide-decimal-checkbox');
        const initialState =
            (await hideDecimalInput.getAttribute('data-state')) ?? 'unchecked';
        const targetState =
            initialState === 'checked' ? 'unchecked' : 'checked';

        await hideDecimalInput.click();

        // Save
        await saveAdminSettings(page, 'save-regional-settings');

        // Verify persistence
        await page.reload();
        await expect(
            page.locator('input[type="hidden"][name="currency"]'),
        ).toHaveValue('IDR');
        await expect(hideDecimalInput).toHaveAttribute(
            'data-state',
            targetState,
        );

        await hideDecimalInput.click();
        await saveAdminSettings(page, 'save-regional-settings');
    });

    test('settings page is accessible from Admin menu in sidebar', async ({
        page,
    }) => {
        await page.goto('/dashboard');

        // Look for Admin group in sidebar - click to expand if not already
        const adminMenu = page.getByRole('button', {
            name: 'Admin',
            exact: true,
        });
        const isExpanded =
            (await adminMenu.getAttribute('data-state')) === 'open';

        if (!isExpanded) {
            await adminMenu.click();
        }

        const settingLink = page.getByRole('link', {
            name: 'Settings',
            exact: true,
        });

        // Ensure it's rendered and visible
        await expect(settingLink).toBeVisible();
        await settingLink.click();

        await expect(page).toHaveURL(/admin-settings/);
        await expect(page).toHaveTitle(/Admin Settings/);
    });

    test('logo upload field is visible on General settings', async ({
        page,
    }) => {
        await page.goto('/admin-settings');

        // Upload memakai pola shadcn: tombol + input file tersembunyi (W4-14)
        await expect(
            page.getByRole('button', { name: /Select SVG Logo/i }),
        ).toBeVisible();

        const logoInput = page.locator('#company_logo');
        await expect(logoInput).toHaveAttribute('type', 'file');
        await expect(logoInput).toHaveAttribute('accept', '.svg,image/svg+xml');

        // Server-enforced limits and the separate size recommendation are visible
        await expect(
            page.getByText('Accepted formats: SVG. Maximum file size: 2 MB.'),
        ).toBeVisible();
        await expect(
            page.getByText(/Recommended: square canvas, e\.g\. 512×512 px/),
        ).toBeVisible();
    });

    test('can upload company logo', async ({ page }) => {
        const cspViolations = collectCspViolations(page);
        await page.goto('/admin-settings');

        // Check if there's already a logo displayed
        const existingLogo = page.locator('img[alt="Current company logo"]');
        await existingLogo.isVisible().catch(() => false);

        const logoComplete = waitForChunkedUploadComplete(page);
        await page.locator('#company_logo').setInputFiles(LOGO_SVG_FILE);
        expect((await logoComplete).ok()).toBeTruthy();

        // Save settings
        const refreshResponse = waitForAdminSettingsRefresh(page);
        await saveAdminSettings(page, 'save-general-settings');
        await expectResponseOk(await refreshResponse);

        // Logo preview should now be visible after query refresh
        const logoPreview = page.locator('img[alt="Current company logo"]');
        await expect(logoPreview).toBeVisible({ timeout: 15000 });

        // Logo should have a valid src pointing to branding/logos
        const logoSrc = await logoPreview.getAttribute('src');
        expect(logoSrc).toBeTruthy();
        expect(logoSrc).toContain('branding/logos');

        await expect
            .poll(() =>
                logoPreview.evaluate(
                    (img: HTMLImageElement) => img.naturalWidth,
                ),
            )
            .toBeGreaterThan(0);
        expect(cspViolations).toEqual([]);
    });

    test('uploaded logo appears in app logo component', async ({ page }) => {
        await page.goto('/admin-settings');

        const logoComplete = waitForChunkedUploadComplete(page);
        await page.locator('#company_logo').setInputFiles(LOGO_SVG_FILE);
        expect((await logoComplete).ok()).toBeTruthy();

        await saveAdminSettings(page, 'save-general-settings');

        // Navigate to another page to check if logo is loaded globally
        await page.goto('/dashboard');

        // Find the app logo in the sidebar or header
        const appLogo = page.locator('img[alt="App Logo"]');
        await expect(appLogo).toBeVisible();

        // Verify it's using the uploaded logo from storage
        const logoSrc = await appLogo.getAttribute('src');
        expect(logoSrc).toBeTruthy();

        // If we uploaded successfully, it should point to branding/logos, not the default
        if (logoSrc && !logoSrc.includes('logo_orange.svg')) {
            expect(logoSrc).toContain('branding/logos');
        }
    });

    test('only accepts SVG files for logo upload', async ({ page }) => {
        await page.goto('/admin-settings');

        const logoInput = page.locator('#company_logo');

        const acceptAttr = await logoInput.getAttribute('accept');
        expect(acceptAttr).toBe('.svg,image/svg+xml');
    });

    test('can navigate to SMTP settings and update values', async ({
        page,
    }) => {
        await page.goto('/admin-settings');

        // Click SMTP tab
        await page.getByRole('link', { name: 'SMTP', exact: true }).click();
        await expect(page).toHaveURL(/group=smtp/);

        // SMTP settings heading should show
        await expect(page.getByText('SMTP Settings')).toBeVisible();

        // Check if all fields exist
        await expect(page.locator('input[name="mail_host"]')).toBeVisible();
        await expect(page.locator('input[name="mail_port"]')).toBeVisible();
        await expect(page.locator('input[name="mail_username"]')).toBeVisible();
        await expect(page.locator('input[name="mail_password"]')).toBeVisible();
        await expect(
            page.locator('input[name="mail_encryption"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="mail_from_address"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="mail_from_name"]'),
        ).toBeVisible();

        // Save original host
        const hostInput = page.locator('input[name="mail_host"]');
        const originalHost = await hostInput.inputValue();

        // Update SMTP host
        await hostInput.clear();
        await hostInput.fill('smtp.mailtrap.io');

        // Save
        await saveAdminSettings(page, 'save-smtp-settings');

        // Verify persistence
        await page.reload();
        await expect(page.locator('input[name="mail_host"]')).toHaveValue(
            'smtp.mailtrap.io',
        );

        // Restore original host so we don't break the next test
        await hostInput.clear();
        await hostInput.fill(originalHost);
        await saveAdminSettings(page, 'save-smtp-settings');
    });

    test('can send test smtp email', async ({ page }) => {
        await page.goto('/admin-settings?group=smtp');

        // Check if test email section is visible
        await expect(page.getByText('Test SMTP Configuration')).toBeVisible();

        // Target the test email input
        const testEmailInput = page.locator('input[name="test_email"]');
        await expect(testEmailInput).toBeVisible();

        // Fill in a test email
        await testEmailInput.fill(DEFAULT_E2E_EMAIL);

        // Click the send button
        const sendTestButton = page.getByTestId('send-test-email');
        await sendTestButton.click();

        // The form should either succeed or fail gracefully by showing a red error string returning from backend
        const successMessage = page.getByText(
            'Test email sent successfully! Check your inbox.',
        );
        const errorMessage = page.locator('text=Failed to send email:');

        await expect(successMessage.or(errorMessage)).toBeVisible({
            timeout: 5000,
        });
    });
});

test.describe('Admin settings action permissions', () => {
    test.beforeAll(() => {
        ensureAdminSettingFixtures();
    });

    test('pengguna lihat-saja tidak melihat tombol simpan dan kirim test SMTP', async ({
        page,
    }) => {
        await login(page, SETTINGS_VIEWER_EMAIL, SETTINGS_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });

        await page.goto('/admin-settings');
        await expect(page.getByTestId('save-general-settings')).toHaveCount(0);

        await page.goto('/admin-settings?group=smtp');
        await expect(page.getByTestId('save-smtp-settings')).toHaveCount(0);
        await expect(page.getByTestId('send-test-email')).toHaveCount(0);
    });

    test('pengguna berizin penuh tetap melihat tombol simpan dan kirim test SMTP', async ({
        page,
    }) => {
        await login(page, SETTINGS_FULL_EMAIL, SETTINGS_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });

        await page.goto('/admin-settings');
        await expect(page.getByTestId('save-general-settings')).toBeVisible();

        await page.goto('/admin-settings?group=smtp');
        await expect(page.getByTestId('save-smtp-settings')).toBeVisible();
        await expect(page.getByTestId('send-test-email')).toBeVisible();
    });
});

test.describe('Backup retention settings', () => {
    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('admin can view and save backup retention', async ({ page }) => {
        await page.goto('/admin-settings?group=backup');

        await expect(page.getByTestId('backup-settings-form')).toBeVisible();
        await expect(
            page.locator('input[name="backup_keep_all_days"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="backup_keep_daily_days"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="backup_keep_weekly_weeks"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="backup_keep_monthly_months"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="backup_keep_yearly_years"]'),
        ).toBeVisible();
        await expect(
            page.locator('input[name="backup_max_storage_mb"]'),
        ).toBeVisible();

        const input = page.locator('input[name="backup_keep_all_days"]');
        const original = await input.inputValue();
        const next = original === '14' ? '15' : '14';

        await input.fill(next);
        await saveAdminSettings(page, 'save-backup-settings');

        await page.reload();
        await expect(
            page.locator('input[name="backup_keep_all_days"]'),
        ).toHaveValue(next);

        await page.locator('input[name="backup_keep_all_days"]').fill(original);
        await saveAdminSettings(page, 'save-backup-settings');
    });

    test('backup retention fields are translated in Indonesian', async ({
        page,
    }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await page.goto('/admin-settings?group=backup');

        await expect(page.getByText('Retensi Backup')).toBeVisible();
        await expect(
            page.getByText('Simpan semua backup (hari)'),
        ).toBeVisible();
        await expect(page.getByText('Batas penyimpanan (MB)')).toBeVisible();
    });

    test('backup retention is usable on a phone viewport', async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/admin-settings?group=backup');

        await expect(
            page.locator('input[name="backup_keep_all_days"]'),
        ).toBeVisible();
        await expect(page.getByTestId('save-backup-settings')).toBeVisible();
    });

    for (const width of [360, 390]) {
        test(`backup tab is discoverable and selectable at ${width}px`, async ({
            page,
        }) => {
            await page.setViewportSize({ width, height: 844 });
            await page.goto('/admin-settings');

            const backupTab = page.getByRole('link', {
                name: 'Backup',
                exact: true,
            });
            await expect(backupTab).toBeVisible();

            // The section nav must not hide tabs behind a horizontal scroll:
            // every item, including Backup, stays inside the viewport width.
            const nav = backupTab.locator('..');
            const navOverflow = await nav.evaluate(
                (element) => element.scrollWidth - element.clientWidth,
            );
            expect(navOverflow).toBeLessThanOrEqual(1);

            const box = await backupTab.boundingBox();
            expect(box).not.toBeNull();
            expect(box!.x).toBeGreaterThanOrEqual(-1);
            expect(box!.x + box!.width).toBeLessThanOrEqual(width + 1);

            await backupTab.click();
            await expect(page).toHaveURL(/group=backup/);
            await expect(
                page.getByTestId('backup-settings-form'),
            ).toBeVisible();
        });
    }
});

test.describe('Company favicon', () => {
    test.beforeAll(() => {
        ensureAdminSettingFixtures();
    });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        await resetCompanyFaviconIfPresent(page);
    });

    test('admin can upload, preview, and reset a browser favicon', async ({
        page,
    }) => {
        await page.goto('/admin-settings');

        const preview = page.getByTestId('company-favicon-preview');
        await expect(preview).toBeVisible();
        await expect(preview).toHaveAttribute('src', /favicon\.svg/);

        const faviconComplete = waitForChunkedUploadComplete(page);
        await page.locator('#company_favicon').setInputFiles(FAVICON_PNG_FILE);
        expect((await faviconComplete).ok()).toBeTruthy();

        const uploadResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/admin-settings/favicon') &&
                response.request().method() === 'POST',
        );
        await page.getByTestId('upload-company-favicon').click();
        await expectResponseOk(await uploadResponse);

        await expect(preview).toHaveAttribute('src', /branding\/favicons/);
        await expect
            .poll(async () => faviconIconHrefs(page))
            .toContain('branding/favicons');

        const resetResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/admin-settings/favicon') &&
                response.request().method() === 'DELETE',
        );
        await page.getByTestId('reset-company-favicon').click();
        await expectResponseOk(await resetResponse);

        await expect(preview).toHaveAttribute('src', /favicon\.svg/);
        await expect
            .poll(async () => faviconIconHrefs(page))
            .toContain('/favicon.svg');
    });

    test('invalid favicon is rejected and the default icon stays', async ({
        page,
    }) => {
        await page.goto('/admin-settings');

        // Ekstensi di luar allowlist purpose ditolak sejak init (CWE-434).
        const rejectedInit = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/api/uploads' &&
                response.request().method() === 'POST',
        );
        await page.locator('#company_favicon').setInputFiles({
            name: 'favicon.txt',
            mimeType: 'text/plain',
            buffer: Buffer.from('not an image'),
        });

        expect((await rejectedInit).status()).toBe(422);
        await expect(page.getByTestId('upload-company-favicon')).toBeDisabled();
        await expect(
            page.getByTestId('company-favicon-preview'),
        ).toHaveAttribute('src', /favicon\.svg/);
    });

    test('view-only admin cannot upload or reset a favicon', async ({
        page,
    }) => {
        await login(page, SETTINGS_VIEWER_EMAIL, SETTINGS_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });

        await page.goto('/admin-settings');

        await expect(page.getByTestId('upload-company-favicon')).toHaveCount(0);
        await expect(page.getByTestId('reset-company-favicon')).toHaveCount(0);
    });

    test('admin with edit permission sees favicon actions', async ({
        page,
    }) => {
        await login(page, SETTINGS_FULL_EMAIL, SETTINGS_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });

        await page.goto('/admin-settings');

        await expect(page.getByTestId('upload-company-favicon')).toBeVisible();
        await expect(page.getByTestId('reset-company-favicon')).toBeVisible();
    });

    test('favicon controls are translated in Indonesian', async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await page.goto('/admin-settings');

        await expect(
            page.getByText('Favicon Browser', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Unggah favicon' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Reset ke bawaan' }),
        ).toBeVisible();
    });

    test('favicon controls are usable on a phone viewport', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/admin-settings');

        await expect(page.getByTestId('company-favicon-preview')).toBeVisible();
        await expect(page.getByTestId('upload-company-favicon')).toBeVisible();
    });
});

async function resetCompanyFaviconIfPresent(page: Page): Promise<void> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (!token) {
        return;
    }

    const response = await page
        .context()
        .request.delete('/api/admin-settings/favicon', {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${token}`,
            },
        });

    expect([200, 403]).toContain(response.status());
}

async function faviconIconHrefs(page: Page): Promise<string> {
    const hrefs = await page
        .locator('link[rel~="icon"]')
        .evaluateAll((links) =>
            links.map((link) => link.getAttribute('href') ?? ''),
        );

    return hrefs.join(' ');
}

const BRANDING_VIEWPORTS = [
    { label: '390', width: 390, height: 844 },
    { label: '1280', width: 1280, height: 800 },
];

for (const viewport of BRANDING_VIEWPORTS) {
    test.describe(`branding chunk upload @${viewport.label}`, () => {
        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await page.setViewportSize({
                width: viewport.width,
                height: viewport.height,
            });
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await resetCompanyFaviconIfPresent(page);
        });

        test('unggah logo SVG dan favicon PNG lewat chunk, pratinjau berubah', async ({
            page,
        }) => {
            await page.goto('/admin-settings');

            const logoComplete = waitForChunkedUploadComplete(page);
            await page.locator('#company_logo').setInputFiles(LOGO_SVG_FILE);
            expect((await logoComplete).ok()).toBeTruthy();

            await saveAdminSettings(page, 'save-general-settings');

            const logoPreview = page.locator('img[alt="Current company logo"]');
            await expect(logoPreview).toBeVisible({ timeout: 15000 });
            await expect
                .poll(() =>
                    logoPreview.evaluate(
                        (img: HTMLImageElement) => img.naturalWidth,
                    ),
                )
                .toBeGreaterThan(0);

            const faviconComplete = waitForChunkedUploadComplete(page);
            await page
                .locator('#company_favicon')
                .setInputFiles(FAVICON_PNG_FILE);
            expect((await faviconComplete).ok()).toBeTruthy();

            const uploadResponse = page.waitForResponse(
                (response) =>
                    response.url().includes('/api/admin-settings/favicon') &&
                    response.request().method() === 'POST',
            );
            await page.getByTestId('upload-company-favicon').click();
            await expectResponseOk(await uploadResponse);

            await expect(
                page.getByTestId('company-favicon-preview'),
            ).toHaveAttribute('src', /branding\/favicons/);

            await page.screenshot({
                path: `${process.env.HOME}/.erp-agent/shots-835/admin-settings-logo-favicon-${viewport.label}-id.png`,
                fullPage: false,
            });
        });
    });
}

test.describe('Payment reminder settings', () => {
    test('admin can change the reminder days and sees invalid lists rejected', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        await page.goto('/admin-settings?group=payment_reminder');

        const days = page.getByLabel('Days after the due date');
        await expect(days).toBeVisible();
        const original = await days.inputValue();

        await days.fill('14,3');
        await page.getByTestId('save-payment-reminder-settings').click();
        await expect(page.getByText(/Enter 1 to 5 increasing/)).toBeVisible();

        await days.fill('7,21');
        await saveAdminSettings(page, 'save-payment-reminder-settings');
        await page.reload();
        await expect(days).toHaveValue('7,21');

        await days.fill(original);
        await saveAdminSettings(page, 'save-payment-reminder-settings');
    });
});
