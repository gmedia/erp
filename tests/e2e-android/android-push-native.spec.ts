import { _android as android, expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import {
    APP_PKG,
    currentPage,
    launchApp,
    loginInWebView,
} from './android-helpers';

/**
 * Regresi crash native saat mengaktifkan push notifikasi tanpa google-services.json (issue #2150).
 * Pada rilis tanpa Firebase terinisialisasi, tombol Aktifkan notifikasi harus gagal secara ramah
 * (toast error, tombol kembali aktif, proses tetap hidup) — bukan FATAL EXCEPTION yang membunuh aplikasi.
 * Push remote FCM asli sendiri tetap membutuhkan google-services.json + kredensial proyek perusahaan.
 */

const ADB_SERIAL = process.env.ANDROID_SERIAL ?? 'emulator-5554';
const ADB_BIN =
    process.env.ADB_BIN ??
    (process.env.ANDROID_HOME
        ? join(process.env.ANDROID_HOME, 'platform-tools', 'adb')
        : 'adb');

const PUSH_BTN_NAME = /^(Aktifkan notifikasi|Enable notifications)$/;

function adb(args: string[]): string {
    return execFileSync(ADB_BIN, ['-s', ADB_SERIAL, ...args], {
        encoding: 'utf-8',
        maxBuffer: 32 * 1024 * 1024,
        timeout: 30000,
    });
}

test('APK native push tanpa Firebase: izin dan channel OS normal, aktivasi tidak crash dan menampilkan pesan gagal', async () => {
    test.setTimeout(300000);
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const session = await launchApp(device);
    try {
        await loginInWebView(session);

        const pkgDump = adb(['shell', 'dumpsys', 'package', APP_PKG]);
        expect(pkgDump).toContain('android.permission.POST_NOTIFICATIONS');

        adb([
            'shell',
            'pm',
            'revoke',
            APP_PKG,
            'android.permission.POST_NOTIFICATIONS',
        ]);
        const pageAfterRevoke = await currentPage(session);
        const permAfterRevoke = await pageAfterRevoke.evaluate(async () => {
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

        const pageForChannel = await currentPage(session);
        const channelResult = await pageForChannel.evaluate(async () => {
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
            .split('\n')
            .find((ln) => ln.includes("mId='default'"));
        expect(
            matchedChannelLine,
            'channel id default tidak ditemukan di dumpsys notification OS',
        ).toBeTruthy();
        expect(dumpNotification).toContain(APP_PKG);
        expect(matchedChannelLine).toContain("mId='default'");
        expect(matchedChannelLine).toContain('mImportance=5');
        expect(matchedChannelLine).toContain('General');

        adb([
            'shell',
            'pm',
            'grant',
            APP_PKG,
            'android.permission.POST_NOTIFICATIONS',
        ]);
        const pageAfterGrant = await currentPage(session);
        const permAfterGrant = await pageAfterGrant.evaluate(async () => {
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
                        .first()
                        .isVisible()
                        .catch(() => false);
                },
                { timeout: 90000 },
            )
            .toBe(true);

        const clickPage = await currentPage(session);
        await clickPage
            .getByRole('button', { name: PUSH_BTN_NAME })
            .first()
            .click();

        let matchedToast = '';
        await expect
            .poll(
                async () => {
                    try {
                        const p = await currentPage(session);
                        const bodyText = await p.evaluate(
                            () => document.body.innerText,
                        );
                        const hints = [
                            'Gagal mengaktifkan notifikasi. Periksa konfigurasi Firebase.',
                            'Failed to enable notifications. Check the Firebase configuration.',
                            'Gagal mengaktifkan notifikasi.',
                            'Failed to enable notifications.',
                        ];
                        for (const hint of hints) {
                            if (bodyText.includes(hint)) {
                                matchedToast = hint;
                                return true;
                            }
                        }
                        return false;
                    } catch {
                        return false;
                    }
                },
                { timeout: 60000 },
            )
            .toBe(true);

        const afterPage = await currentPage(session);
        const pushButtonAfter = afterPage
            .getByRole('button', { name: PUSH_BTN_NAME })
            .first();
        await expect(pushButtonAfter).toBeEnabled({ timeout: 30000 });
        await expect(pushButtonAfter).toHaveText(
            /^(Aktifkan notifikasi|Enable notifications)$/,
        );

        const pid = adb(['shell', 'pidof', APP_PKG]).trim();
        expect(pid.length).toBeGreaterThan(0);

        const crashLog = adb(['logcat', '-d', '-s', 'AndroidRuntime:E']);
        expect(crashLog).not.toContain('FATAL EXCEPTION');

        console.log(
            'APK_NATIVE_PUSH_FIX_METRICS ' +
                JSON.stringify({
                    postNotificationsPermissionDeclared: true,
                    permissionAfterRevoke: permAfterRevoke.receive,
                    permissionAfterGrant: permAfterGrant,
                    channelCreatedInOs: true,
                    matchedChannelSample: matchedChannelLine!
                        .trim()
                        .slice(0, 160),
                    failureToastMatched: matchedToast,
                    appProcessAlive: true,
                    fatalExceptionInLogcat: false,
                }),
        );
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`).catch(() => null);
    }
});
