import { _android as android, expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import {
    ADMIN_EMAIL,
    ADMIN_PASSWORD,
    APP_PKG,
    currentPage,
    launchApp,
    loginInWebView,
} from './android-helpers';

/**
 * Uji notifikasi in-app dan kontrak token perangkat pada APK terinstal di emulator API 34:
 * - kontrak API /api/device-tokens (ULID, dedup, isolasi user, token tidak bocor di JSON)
 * - lonceng notifikasi in-app di WebView (badge, klik Open mark-read + target_url, read-all).
 */

const API_URL = process.env.E2E_ANDROID_API_URL ?? '';

interface DeviceTokenRow {
    id: number;
    ulid: string;
    platform: string;
    token?: string;
}

function apiHeaders(token?: string): Record<string, string> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }
    return headers;
}

async function adminToken(): Promise<string> {
    const response = await fetch(`${API_URL}/api/login`, {
        method: 'POST',
        headers: { ...apiHeaders(), 'Content-Type': 'application/json' },
        body: JSON.stringify({
            email: ADMIN_EMAIL,
            password: ADMIN_PASSWORD,
            device_name: 'e2e-android-notifications',
        }),
    });
    expect(response.status, 'login API admin gagal').toBe(200);
    const body = (await response.json()) as { token?: string };
    expect(body.token).toBeTruthy();
    return body.token as string;
}

async function getUnreadCount(token: string): Promise<number> {
    const response = await fetch(`${API_URL}/api/notifications/unread-count`, {
        headers: apiHeaders(token),
    });
    expect(response.status).toBe(200);
    const body = (await response.json()) as { count: number };
    return body.count;
}

function phpStr(value: string): string {
    return `'${value.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
}

function runTinker(phpCode: string): string {
    return execFileSync(
        'bash',
        [
            './vendor/bin/sail',
            'exec',
            '-T',
            'laravel.test',
            'php',
            'artisan',
            'tinker',
            '--execute=' + phpCode,
        ],
        { encoding: 'utf-8', timeout: 120000 },
    );
}

function seedTwoNotificationsForAdmin(): void {
    const php = [
        `$u = App\\Models\\User::where('email', ${phpStr(ADMIN_EMAIL)})->firstOrFail();`,
        '$u->notifications()->delete();',
        `$u->notifications()->create(['id' => (string) Illuminate\\Support\\Str::uuid(), 'type' => App\\Notifications\\GenericAppNotification::class, 'dedupe_key' => (string) Illuminate\\Support\\Str::uuid(), 'data' => ['title' => 'APK Notif Alpha', 'body' => 'Notifikasi pertama uji APK.', 'target_url' => '/assistant'], 'read_at' => null]);`,
        `$u->notifications()->create(['id' => (string) Illuminate\\Support\\Str::uuid(), 'type' => App\\Notifications\\GenericAppNotification::class, 'dedupe_key' => (string) Illuminate\\Support\\Str::uuid(), 'data' => ['title' => 'APK Notif Beta', 'body' => 'Notifikasi kedua uji APK.', 'target_url' => '/dashboard'], 'read_at' => null]);`,
        "echo 'SEEDED_NOTIF_OK';",
    ].join(' ');
    const out = runTinker(php);
    expect(out).toContain('SEEDED_NOTIF_OK');
}

test.describe.configure({ timeout: 300000 });

test('API device-tokens: ULID, token disembunyikan, dedup, isolasi pengguna, dan revoke', async () => {
    test.setTimeout(180000);
    const token = await adminToken();
    const pushTokenValue = `fcm-apk-e2e-${Date.now()}-alpha`;

    const createdRes = await fetch(`${API_URL}/api/device-tokens`, {
        method: 'POST',
        headers: { ...apiHeaders(token), 'Content-Type': 'application/json' },
        body: JSON.stringify({ token: pushTokenValue, platform: 'android' }),
    });
    expect(createdRes.status).toBe(201);
    const createdBody = (await createdRes.json()) as { data: DeviceTokenRow };
    const created = createdBody.data;
    expect(typeof created.ulid).toBe('string');
    expect(created.ulid).toHaveLength(26);
    expect(created.platform).toBe('android');
    expect(created.token).toBeUndefined();

    const repeatRes = await fetch(`${API_URL}/api/device-tokens`, {
        method: 'POST',
        headers: { ...apiHeaders(token), 'Content-Type': 'application/json' },
        body: JSON.stringify({ token: pushTokenValue, platform: 'android' }),
    });
    expect(repeatRes.status).toBe(201);
    const repeatRow = ((await repeatRes.json()) as { data: DeviceTokenRow })
        .data;
    expect(repeatRow.ulid).toBe(created.ulid);

    const listRes = await fetch(`${API_URL}/api/device-tokens`, {
        headers: apiHeaders(token),
    });
    expect(listRes.status).toBe(200);
    const listRows = ((await listRes.json()) as { data: DeviceTokenRow[] })
        .data;
    expect(listRows.filter((row) => row.ulid === created.ulid)).toHaveLength(1);

    const otherPhp = [
        `$u2 = App\\Models\\User::firstOrCreate(['email' => 'budi.prakoso.e2e@example.com'], ['name' => 'Budi Prakoso', 'password' => Illuminate\\Support\\Facades\\Hash::make('password'), 'is_active' => true]);`,
        `echo 'OTHER_TOKEN_JSON=' . json_encode(['token' => $u2->createToken('e2e-notif-second')->plainTextToken]);`,
    ].join(' ');
    const otherOut = runTinker(otherPhp);
    const jsonLine = otherOut
        .split('\n')
        .map((l) => l.trim())
        .find((l) => l.startsWith('OTHER_TOKEN_JSON='));
    expect(jsonLine).toBeTruthy();
    const otherToken = (
        JSON.parse(jsonLine!.slice('OTHER_TOKEN_JSON='.length)) as {
            token: string;
        }
    ).token;

    const otherCreate = await fetch(`${API_URL}/api/device-tokens`, {
        method: 'POST',
        headers: {
            ...apiHeaders(otherToken),
            'Content-Type': 'application/json',
        },
        body: JSON.stringify({
            token: `fcm-apk-e2e-other-${Date.now()}`,
            platform: 'android',
        }),
    });
    expect(otherCreate.status).toBe(201);
    const otherRow = ((await otherCreate.json()) as { data: DeviceTokenRow })
        .data;

    const adminListAfterOther = (
        (await (
            await fetch(`${API_URL}/api/device-tokens`, {
                headers: apiHeaders(token),
            })
        ).json()) as { data: DeviceTokenRow[] }
    ).data;
    expect(adminListAfterOther.some((r) => r.ulid === otherRow.ulid)).toBe(
        false,
    );

    const crossDelete = await fetch(
        `${API_URL}/api/device-tokens/${otherRow.ulid}`,
        { method: 'DELETE', headers: apiHeaders(token) },
    );
    expect([403, 404]).toContain(crossDelete.status);

    const ownDelete = await fetch(
        `${API_URL}/api/device-tokens/${created.ulid}`,
        {
            method: 'DELETE',
            headers: apiHeaders(token),
        },
    );
    expect(ownDelete.status).toBe(204);
    const finalList = (
        (await (
            await fetch(`${API_URL}/api/device-tokens`, {
                headers: apiHeaders(token),
            })
        ).json()) as { data: DeviceTokenRow[] }
    ).data;
    expect(finalList.some((r) => r.ulid === created.ulid)).toBe(false);

    console.log(
        'APK_DEVICE_TOKEN_API_METRICS ' +
            JSON.stringify({
                ulidLength: created.ulid.length,
                tokenHiddenInJson: created.token === undefined,
                deduplicatedByUlid: true,
                crossUserDeleteStatus: crossDelete.status,
                ownDeleteStatus: ownDelete.status,
            }),
    );
});

test('APK WebView: lonceng notifikasi badge, klik Open mark-read, dan Mark all read', async () => {
    test.setTimeout(300000);
    const token = await adminToken();
    seedTwoNotificationsForAdmin();
    expect(await getUnreadCount(token)).toBe(2);

    const directInboxRes = await fetch(
        `${API_URL}/api/notifications?unread_only=1&per_page=5`,
        { headers: apiHeaders(token) },
    );
    const directInboxText = await directInboxRes.text();
    let directInboxTitles: unknown[] = [];
    try {
        const parsed = JSON.parse(directInboxText) as {
            data?: Array<{ data?: { title?: string } }>;
        };
        if (Array.isArray(parsed.data)) {
            directInboxTitles = parsed.data.map(
                (item) => item?.data?.title ?? null,
            );
        }
    } catch {
        directInboxTitles = ['<non-json>'];
    }
    console.log(
        'DIRECT_NODE_INBOX_DIAG ' +
            JSON.stringify({
                status: directInboxRes.status,
                titles: directInboxTitles,
                bodySample: directInboxText.slice(0, 500),
            }),
    );

    const [device] = await android.devices();
    expect(device).toBeDefined();

    const session = await launchApp(device);
    try {
        await loginInWebView(session);
        const page = await currentPage(session);
        const bell = page.getByTestId('notification-bell');
        await expect(bell).toBeVisible({ timeout: 60000 });

        await expect
            .poll(async () => (await bell.innerText()).replace(/\s+/g, ''), {
                timeout: 60000,
            })
            .toBe('2');

        const inboxNetLogs: string[] = [];
        const webConsoleErrors: string[] = [];
        page.on('response', async (r) => {
            const pathname = new URL(r.url()).pathname;
            if (pathname === '/api/notifications') {
                try {
                    const txt = await r.text();
                    inboxNetLogs.push(
                        `${r.status()} body=${txt.slice(0, 500)}`,
                    );
                } catch {
                    inboxNetLogs.push(`${r.status()} unreadable`);
                }
            }
        });
        page.on('console', (m) => {
            if (m.type() === 'error') {
                webConsoleErrors.push(m.text().slice(0, 250));
            }
        });
        page.on('pageerror', (e) => {
            webConsoleErrors.push('pageerror:' + String(e).slice(0, 250));
        });

        await bell.click();
        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible({ timeout: 30000 });

        await page.waitForTimeout(5000);
        const menuInner = await menu.innerText().catch(() => 'NO_MENU_TEXT');
        console.log(
            'NOTIF_BELL_DIAG ' +
                JSON.stringify({
                    menuInner,
                    inboxNetLogs,
                    webConsoleErrors,
                    directInboxTitles,
                    directInboxStatus: directInboxRes.status,
                }),
        );
        await expect(
            menu.getByText('APK Notif Alpha', { exact: true }),
        ).toBeVisible();
        await expect(
            menu.getByText('APK Notif Beta', { exact: true }),
        ).toBeVisible();

        const menuBox = await menu.boundingBox();
        expect(menuBox).not.toBeNull();
        expect(menuBox!.x).toBeGreaterThanOrEqual(-1);
        const viewportW = await page.evaluate(() => window.innerWidth);
        expect(menuBox!.x + menuBox!.width).toBeLessThanOrEqual(viewportW + 2);

        const openLink = menu.locator('a[href="/assistant"]');
        await expect(openLink).toBeVisible();
        const [readResp] = await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    /\/api\/notifications\/[^/]+\/read$/.test(
                        new URL(r.url()).pathname,
                    ) &&
                    r.status() === 200,
                { timeout: 30000 },
            ),
            openLink.click(),
        ]);
        expect(readResp.ok()).toBe(true);

        await expect
            .poll(() => new URL(page.url()).pathname, { timeout: 30000 })
            .toBe('/assistant');
        await expect
            .poll(() => getUnreadCount(token), { timeout: 15000 })
            .toBe(1);

        if (!(await bell.isVisible().catch(() => false))) {
            await page.evaluate(() => {
                window.history.pushState({}, '', '/dashboard');
                window.dispatchEvent(new PopStateEvent('popstate'));
            });
            await bell.waitFor({ state: 'visible', timeout: 30000 });
        }

        await bell.click();
        await expect(menu).toBeVisible({ timeout: 30000 });
        await expect(
            menu.getByText('APK Notif Beta', { exact: true }),
        ).toBeVisible({ timeout: 20000 });

        const readAllButton = menu.getByRole('button', {
            name: 'Mark all read',
        });
        await expect(readAllButton).toBeVisible({ timeout: 20000 });
        await Promise.all([
            page.waitForResponse(
                (r) =>
                    r.request().method() === 'POST' &&
                    new URL(r.url()).pathname ===
                        '/api/notifications/read-all' &&
                    r.status() === 200,
                { timeout: 30000 },
            ),
            readAllButton.click(),
        ]);

        await expect(
            page.getByText('No unread notifications', { exact: true }),
        ).toBeVisible({ timeout: 20000 });
        await expect
            .poll(async () => (await bell.innerText()).replace(/\s+/g, ''), {
                timeout: 15000,
            })
            .toBe('');
        expect(await getUnreadCount(token)).toBe(0);

        console.log(
            'APK_INAPP_NOTIF_METRICS ' +
                JSON.stringify({
                    initialBadge: 2,
                    afterOpenOneUnreadApi: 1,
                    navigatedToTargetUrl: '/assistant',
                    dropdownWidth: Math.round(menuBox!.width),
                    afterReadAllUnreadApi: 0,
                    emptyStateShown: true,
                }),
        );
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
        try {
            runTinker(
                `$u = App\\Models\\User::where('email', ${phpStr(ADMIN_EMAIL)})->first(); $u?->notifications()->delete();`,
            );
        } catch {
            console.warn('Pembersihan notifikasi uji dilewati.');
        }
    }
});
