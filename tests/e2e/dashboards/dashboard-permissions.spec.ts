import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

const RESTRICTED_EMAIL = 'dashboard-restricted-cs@example.com';
const NO_PERMISSIONS_EMAIL = 'dashboard-no-perms@example.com';
const FIXTURE_PASSWORD = 'password';

function runTinker(php: string): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        {
            stdio: 'inherit',
        },
    );
}

function ensureDashboardPermissionFixtures(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${FIXTURE_PASSWORD}');`,
        `$companyId = \\App\\Models\\Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');`,
        `$make = function (string $email, string $name, string $code, array $perms) use ($hash, $companyId) {`,
        `    $user = \\App\\Models\\User::updateOrCreate(['email' => $email], [`,
        `        'name' => $name, 'password' => $hash, 'email_verified_at' => now(),`,
        `    ]);`,
        `    $emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `        'employee_id' => $code, 'name' => $name, 'email' => $email,`,
        `    ]);`,
        `    \\App\\Models\\Employment::query()->where('employee_id', $emp->id)->delete();`,
        `    \\App\\Models\\Employment::factory()->create([`,
        `        'employee_id' => $emp->id, 'company_id' => $companyId, 'branch_id' => null,`,
        `    ]);`,
        `    $ids = \\App\\Models\\Permission::query()->whereIn('name', $perms)->pluck('id')->all();`,
        `    $emp->permissions()->sync($ids);`,
        `};`,
        `$make('${RESTRICTED_EMAIL}', 'Dashboard Restricted Viewer', 'EMP-D2134-CS', ['customer', 'stock_monitor']);`,
        `$make('${NO_PERMISSIONS_EMAIL}', 'Dashboard Minimal Viewer', 'EMP-D2134-NONE', []);`,
    ].join('\n');

    runTinker(php);
}

function removeDashboardPermissionFixtures(): void {
    const php = [
        `$emails = ${JSON.stringify([RESTRICTED_EMAIL, NO_PERMISSIONS_EMAIL])};`,
        `$users = \\App\\Models\\User::query()->whereIn('email', $emails)->get();`,
        `$userIds = $users->pluck('id')->all();`,
        `$empIds = \\App\\Models\\Employee::query()->whereIn('user_id', $userIds)->pluck('id')->all();`,
        `\\Illuminate\\Support\\Facades\\DB::table('employee_permission')->whereIn('employee_id', $empIds)->delete();`,
        `\\App\\Models\\Employment::query()->whereIn('employee_id', $empIds)->delete();`,
        `\\App\\Models\\Employee::query()->whereIn('id', $empIds)->delete();`,
        `foreach ($users as $user) { $user->tokens()->delete(); }`,
        `\\App\\Models\\User::query()->whereIn('id', $userIds)->delete();`,
    ].join('\n');

    runTinker(php);
}

async function openDashboardAndCapture(page: Page) {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await page.goto('/dashboard');
    await expect(page.getByTestId('dashboard-shortcuts')).toBeVisible();

    // Baca ulang lewat fetch setelah navigasi settle agar tidak terkena body
    // respons navigasi yang dibatalkan oleh redirect login/SPA.
    return page.evaluate(async () => {
        const token = localStorage.getItem('api_token');
        const companyId = localStorage.getItem('active_company_id');
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'X-Locale': 'en',
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
            ...(companyId ? { 'X-Company-Id': companyId } : {}),
        };
        const response = await fetch('/api/dashboard', { headers });
        if (!response.ok) {
            throw new Error(`GET /api/dashboard failed: ${response.status}`);
        }
        return (await response.json()) as {
            data: {
                widgets: Record<string, unknown>;
                shortcuts: Array<{ key: string; href: string }>;
            };
        };
    });
}

test.describe('Dashboard permission-based differentiation', () => {
    test.beforeAll(() => {
        ensureDashboardPermissionFixtures();
    });

    test.afterAll(() => {
        removeDashboardPermissionFixtures();
    });

    test('admin sees all master cards, master mix, original shortcuts and operational widgets', async ({
        page,
    }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        const payload = await openDashboardAndCapture(page);

        await expect(
            page.getByTestId('dashboard-master-customers'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-master-employees'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-master-suppliers'),
        ).toBeVisible();
        await expect(page.getByTestId('dashboard-master-assets')).toBeVisible();
        await expect(page.getByTestId('dashboard-mix')).toBeVisible();

        const shortcuts = page.getByTestId('dashboard-shortcuts');
        await expect(
            shortcuts.getByRole('link', { name: 'My Approvals' }),
        ).toBeVisible();
        await expect(
            shortcuts.getByRole('link', { name: 'Purchase Orders' }),
        ).toBeVisible();
        await expect(
            shortcuts.getByRole('link', { name: 'Stock Monitor' }),
        ).toBeVisible();

        await expect(
            page.getByTestId('dashboard-widget-pending-approvals'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-widget-ar-overview'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-widget-ap-overview'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-widget-finance-overview'),
        ).toBeVisible();

        expect(Object.keys(payload.data.widgets)).toContain('ar_overview');
        expect(Object.keys(payload.data.widgets)).toContain('finance_overview');
    });

    test('user with only customer and stock_monitor sees only permitted cards, widgets and shortcuts', async ({
        page,
    }) => {
        await login(page, RESTRICTED_EMAIL, FIXTURE_PASSWORD, {
            requireDashboard: false,
        });
        const payload = await openDashboardAndCapture(page);

        expect(Object.keys(payload.data.widgets).sort()).toEqual([
            'inventory_overview',
            'pending_approvals',
        ]);
        expect(payload.data.shortcuts.map((s) => s.key)).toEqual([
            'my-approvals',
            'stock-monitor',
            'customers',
        ]);

        await expect(
            page.getByTestId('dashboard-master-customers'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-master-employees'),
        ).toHaveCount(0);
        await expect(
            page.getByTestId('dashboard-master-suppliers'),
        ).toHaveCount(0);
        await expect(page.getByTestId('dashboard-master-assets')).toHaveCount(
            0,
        );
        await expect(page.getByTestId('dashboard-mix')).toHaveCount(0);

        await expect(
            page.getByTestId('dashboard-widget-pending-approvals'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-widget-inventory-overview'),
        ).toBeVisible();
        await expect(
            page.getByTestId('dashboard-widget-ar-overview'),
        ).toHaveCount(0);
        await expect(
            page.getByTestId('dashboard-widget-finance-overview'),
        ).toHaveCount(0);
        await expect(
            page.getByTestId('dashboard-widget-purchasing-overview'),
        ).toHaveCount(0);

        const shortcuts = page.getByTestId('dashboard-shortcuts');
        await expect(
            shortcuts.getByRole('link', { name: 'My Approvals' }),
        ).toBeVisible();
        await expect(
            shortcuts.getByRole('link', { name: 'Stock Monitor' }),
        ).toBeVisible();
        await expect(
            shortcuts.getByRole('link', { name: 'Customers' }),
        ).toBeVisible();
        await expect(
            shortcuts.getByRole('link', { name: 'Purchase Orders' }),
        ).toHaveCount(0);
        await expect(
            shortcuts.getByRole('link', { name: 'Journal Entries' }),
        ).toHaveCount(0);
        await expect(
            shortcuts.locator('a[href="/purchase-orders"]'),
        ).toHaveCount(0);
        await expect(
            shortcuts.locator('a[href="/journal-entries"]'),
        ).toHaveCount(0);
    });

    test('user without module permissions still gets clean pending approvals and shortcut fallback', async ({
        page,
    }) => {
        await login(page, NO_PERMISSIONS_EMAIL, FIXTURE_PASSWORD, {
            requireDashboard: false,
        });
        const payload = await openDashboardAndCapture(page);

        expect(Object.keys(payload.data.widgets)).toEqual([
            'pending_approvals',
        ]);
        expect(payload.data.shortcuts.map((s) => s.key)).toEqual([
            'my-approvals',
        ]);

        await expect(
            page.getByTestId('dashboard-master-customers'),
        ).toHaveCount(0);
        await expect(
            page.getByTestId('dashboard-master-employees'),
        ).toHaveCount(0);
        await expect(
            page.getByTestId('dashboard-master-suppliers'),
        ).toHaveCount(0);
        await expect(page.getByTestId('dashboard-master-assets')).toHaveCount(
            0,
        );
        await expect(page.getByTestId('dashboard-mix')).toHaveCount(0);

        await expect(
            page.getByTestId('dashboard-widget-pending-approvals'),
        ).toBeVisible();
        const shortcuts = page.getByTestId('dashboard-shortcuts');
        await expect(
            shortcuts.getByRole('link', { name: 'My Approvals' }),
        ).toBeVisible();
        await expect(shortcuts.locator('a')).toHaveCount(1);
    });
});
