import { _android as android, expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import {
    ADMIN_EMAIL,
    ADMIN_PASSWORD,
    APP_PKG,
    currentPage,
    launchApp,
    loginInWebView,
} from './android-helpers';

/**
 * Uji notifikasi pada APK terinstal di emulator API 34:
 * - kontrak API /api/device-tokens (ULID, dedup, isolasi user, token tidak bocor di JSON)
 * - lonceng notifikasi in-app di WebView (badge, klik Open mark-read + target_url, read-all)
 * - native Capacitor PushNotifications di OS Android (izin POST_NOTIFICATIONS, channel default,
 *   kegagalan tanpa google-services.json ditangani tanpa crash).
 * Push remote lewat server FCM Google membutuhkan google-services.json dan service account
 * milik proyek Firebase perusahaan — tidak tersedia dan memang tidak boleh ada di CI publik.
 */

const API_URL = process.env.E2E_ANDROID_API_URL ?? '';
const ADB_SERIAL = process.env.ANDROID_SERIAL ?? 'emulator-5554';
const ADB_BIN =
    process.env.ADB_BIN ??
    (process.env.ADMIN_HOME_OVERRIDE || process.env.ANDROID_HOME
        ? join(
              (process.env.ADMIN_HOME_OVERRIDE ||
                  process.env.ANDROID_HOME) as string,
              'platform-tools',
              'adb',
          )
        : 'adb');

const PUSH_BTN_NAME = /^(Aktifkan notifikasi|Enable notifications)$/;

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
        `$u->notifications()->create(['id' => (string) Illuminate\\Support\\Str::uuid(), 'type' => App\\Notifications\\GenericAppNotification::class, 'data' => ['title' => 'APK Notif Alpha', 'body' => 'Notifikasi pertama uji APK.', 'target_url' => '/settings/profile'], 'read_at' => null]);`,
        `$u->notifications()->create(['id' => (string) Illuminate\\Support\\Str::uuid(), 'type' => App\\Notifications\\GenericAppNotification::class, 'data' => ['title' => 'APK Notif Beta', 'body' => 'Notifikasi kedua uji APK.', 'target_url' => '/departments'], 'read_at' => null]);`,
        "echo 'SEEDED_NOTIF_OK';",
    ].join(' ');
    const out = runTinker(php);
    expect(out).toContain('SEEDED_NOTIF_OK');
}

function adb(args: string[]): string {
    return execFileSync(ADB_BIN, ['-s', ADB_SERIAL, ...args], {
        encoding: 'utf-8',
        maxBuffer: 32 * 1024 * 1024,
        timeout: 30000,
    });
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
        .splitlines()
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

        await bell.click();
        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible({ timeout: 30000 });
        await expect(
            menu.getByText('APK Notif Alpha', { exact: true }),
        ).toBeVisible();
        await expect(
            menu.getByText('APK Notif Beta', { exact: true }),
        ).toBeVisible();

        const menuBox = await menu.boundingBox();
        expect(menuBox).not.toBeNull();
        expect(menuBox!.x).toBeGreaterThanOrEqual(-1);
        expect(menuBox!.x + menuBox!.width).toBeLessThanOrEqual(394 + 2);

        const openLink = menu.locator('a[href="/settings/profile"]');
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
            .toBe('/settings/profile');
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
                    navigatedToTargetUrl: '/settings/profile',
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

test('APK native push: izin POST_NOTIFICATIONS, channel OS default, dan penanganan tanpa Firebase', async () => {
    test.setTimeout(300000);
    const [device] = await android.devices();
    expect(device).toBeDefined();

    const session = await launchApp(device);
    try {
        await loginInWebView(session);
        const page = await currentPage(session);

        const pkgDump = adb(['shell', 'dumpsys', 'package', APP_PKG]);
        expect(pkgDump).toContain('android.permission.POST_NOTIFICATIONS');

        adb([
            'shell',
            'pm',
            'revoke',
            APP_PKG,
            'android.permission.POST_NOTIFICATIONS',
        ]);
        const permAfterRevoke = await page.evaluate(async () => {
            const w = window as unknown as {
                Capacitor?: {
                    isNativePlatform?: () => boolean;
                    getPlatform?: () => string;
                    Plugins?: {
                        PushNotifications?: {
                            checkPermissions: () => Promise<{
                                receive: string;
                            }>;
                        };
                    };
                };
            };
            const cap = w.Capacitor;
            return {
                isNative: cap?.isNativePlatform?.() ?? false,
                platform: cap?.getPlatform?.(),
                hasPlugin: Boolean(cap?.Plugins?.PushNotifications),
                receive:
                    (await cap?.Plugins?.PushNotifications?.checkPermissions())
                        ?.receive ?? 'missing',
            };
        });
        expect(permAfterRevoke.isNative).toBe(true);
        expect(permAfterRevoke.platform).toBe('android');
        expect(permAfterRevoke.hasPlugin).toBe(true);
        expect(permAfterRevoke.receive).not.toBe('granted');

        const channelResult = await page.evaluate(async () => {
            const w = window as unknown as {
                Capacitor?: {
                    Plugins?: {
                        PushNotifications?: {
                            createChannel: (c: {
                                id: string;
                                name: string;
                                description: string;
                                importance: number;
                                visibility: number;
                                vibration: boolean;
                            }) => Promise<void>;
                        };
                    };
                };
            };
            await w.Capacitor!.Plugins!.PushNotifications!.createChannel({
                id: 'default',
                name: 'General',
                description: 'General notifications',
                importance: 5,
                visibility: 1,
                vibration: true,
            });
            return 'created';
        });
        expect(channelResult).toBe('created');

        const dumpNotification = adb([
            'shell',
            'dumpsys',
            'notification',
            '--noredact',
        ]);
        const matchedChannelLine = dumpNotification
            .splitlines()
            .find(
                (ln) =>
                    ln.includes('default') &&
                    (ln.includes('General') || ln.includes('mId')),
            );
        expect(
            matchedChannelLine,
            'channel id default tidak ditemukan di dumpsys notification OS',
        ).toBeTruthy();
        expect(dumpNotification).toContain(APP_PKG);

        adb([
            'shell',
            'pm',
            'grant',
            APP_PKG,
            'android.permission.POST_NOTIFICATIONS',
        ]);
        const permAfterGrant = await page.evaluate(async () => {
            const w = window as unknown as {
                Capacitor?: {
                    Plugins?: {
                        PushNotifications?: {
                            checkPermissions: () => Promise<{
                                receive: string;
                            }>;
                        };
                    };
                };
            };
            return (
                (
                    await w.Capacitor?.Plugins?.PushNotifications?.checkPermissions()
                )?.receive ?? 'missing'
            );
        });
        expect(permAfterGrant).toBe('granted');

        adb(['logcat', '-c']);

        await expect
            .poll(
                async () => {
                    const navPage = await currentPage(session);
                    await navPage
                        .evaluate(() => {
                            window.history.pushState(
                                {},
                                '',
                                '/settings/profile',
                            );
                            window.dispatchEvent(new PopStateEvent('popstate'));
                        })
                        .catch(() => null);
                    return navPage
                        .getByRole('button', { name: PUSH_BTN_NAME })
                        .isVisible()
                        .catch(() => false);
                },
                { timeout: 90000 },
            )
            .toBe(true);

        const profilePage = await currentPage(session);
        const pushButton = profilePage.getByRole('button', {
            name: PUSH_BTN_NAME,
        });
        await pushButton.click();

        const errorHints = [
            'Check the Firebase configuration',
            'Periksa konfigurasi Firebase',
            'Failed to enable notifications',
            'Gagal mengaktifkan notifikasi',
        ];
        let matchedToast = '';
        await expect
            .poll(
                async () => {
                    const bodyText = await profilePage.evaluate(
                        () => document.body.innerText,
                    );
                    for (const hint of errorHints) {
                        if (bodyText.includes(hint)) {
                            matchedToast = hint;
                            return true;
                        }
                    }
                    return false;
                },
                { timeout: 60000 },
            )
            .toBe(true);

        await expect(pushButton).toBeEnabled({ timeout: 30000 });
        await expect(
            profilePage.getByRole('button', { name: PUSH_BTN_NAME }),
        ).toHaveText(/^(Aktifkan notifikasi|Enable notifications)$/);

        const pid = adb(['shell', 'pidof', APP_PKG]).trim();
        expect(pid.length).toBeGreaterThan(0);

        const crashLog = adb(['logcat', '-d', '-s', 'AndroidRuntime:E']);
        expect(crashLog).not.toContain('FATAL EXCEPTION');

        console.log(
            'APK_NATIVE_PUSH_METRICS ' +
                JSON.stringify({
                    postNotificationsPermissionDeclared: true,
                    permissionAfterRevoke: permAfterRevoke.receive,
                    permissionAfterGrant: permAfterGrant,
                    channelCreatedInOs: true,
                    matchedChannelSample: matchedChannelLine
                        .trim()
                        .slice(0, 160),
                    firebaseMissingToastMatched: matchedToast,
                    appProcessPid: pid,
                    fatalExceptionInLogcat: false,
                }),
        );
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});
