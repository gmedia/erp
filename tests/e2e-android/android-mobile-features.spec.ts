import { _android as android, expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { buildMinimalApk } from '../e2e/mobile-app-apk';
import {
    ADMIN_EMAIL,
    ADMIN_PASSWORD,
    APP_PKG,
    currentPage,
    launchApp,
    loginInWebView,
    type AppSession,
} from './android-helpers';

/**
 * E2E Android untuk fitur mobile baru (issue #636):
 * - pengingat pembaruan (`useMobileUpdateCheck`, #610) di WebView native sungguhan
 * - halaman Unduh Aplikasi (`/mobile-app`, #609) di WebView ponsel
 *
 * Rilis uji dibuat lewat API admin `/api/mobile-app-releases` dan dibersihkan
 * (dinonaktifkan) di afterAll.
 */

const API_URL = process.env.E2E_ANDROID_API_URL ?? '';
const BUILD_VERSION_CODE = Number.parseInt(
    process.env.E2E_ANDROID_APP_VERSION_CODE ?? '',
    10,
);
const ADB_SERIAL = process.env.ANDROID_SERIAL ?? 'emulator-5554';
const ADB_BIN =
    process.env.ADB_BIN ??
    (process.env.ANDROID_HOME
        ? join(process.env.ANDROID_HOME, 'platform-tools', 'adb')
        : 'adb');
const SHOT_DIR =
    process.env.E2E_ANDROID_SHOT_DIR ??
    join('e2e', 'test-results-android', 'shots');

const APK_BYTES = buildMinimalApk();

interface ReleaseRow {
    id: number;
    version_name: string;
    version_code: number;
    min_supported_version_code: number;
    file_size: number;
    sha256: string;
    is_active: boolean;
}

interface ReleaseDraft {
    versionName: string;
    versionCode: number;
    minSupportedVersionCode: number;
}

type ReleaseKind = 'current' | 'optional' | 'mandatory';

const createdReleaseIds: number[] = [];
const latestStatuses: number[] = [];

// Kode versi harus unik dan lebih besar dari versi build + rilis aktif sebelumnya.
let versionCodeCursor = Math.max(
    BUILD_VERSION_CODE,
    Math.floor(Date.now() / 1000),
);

function nextVersionCode(): number {
    versionCodeCursor += 1;

    return versionCodeCursor;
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
            device_name: 'e2e-android',
        }),
    });

    expect(response.status, 'login API admin gagal').toBe(200);
    const body = (await response.json()) as { token?: string };
    expect(body.token, 'token admin tidak diterima').toBeTruthy();

    return String(body.token);
}

async function listReleases(token: string): Promise<ReleaseRow[]> {
    const response = await fetch(
        `${API_URL}/api/mobile-app-releases?per_page=100`,
        {
            headers: apiHeaders(token),
        },
    );

    expect(response.status, 'daftar rilis tidak bisa dibaca').toBe(200);
    const body = (await response.json()) as { data?: ReleaseRow[] };

    return body.data ?? [];
}

async function deactivateRelease(token: string, id: number): Promise<void> {
    const response = await fetch(
        `${API_URL}/api/mobile-app-releases/${id}/deactivate`,
        {
            method: 'PATCH',
            headers: apiHeaders(token),
        },
    );

    expect(response.status, `deaktivasi rilis ${id} gagal`).toBe(200);
}

async function deactivateAllReleases(token: string): Promise<void> {
    const releases = await listReleases(token);

    for (const release of releases.filter((row) => row.is_active)) {
        await deactivateRelease(token, release.id);
    }
}

async function createRelease(
    token: string,
    draft: ReleaseDraft,
): Promise<ReleaseRow> {
    const form = new FormData();
    form.set('version_name', draft.versionName);
    form.set('version_code', String(draft.versionCode));
    form.set(
        'min_supported_version_code',
        String(draft.minSupportedVersionCode),
    );
    form.set('notes', 'Rilis uji E2E Android (issue #636).');
    form.set(
        'file',
        new Blob([APK_BYTES], {
            type: 'application/vnd.android.package-archive',
        }),
        'e2e-android.apk',
    );

    const response = await fetch(`${API_URL}/api/mobile-app-releases`, {
        method: 'POST',
        headers: apiHeaders(token),
        body: form,
    });

    if (!response.ok) {
        throw new Error(
            `unggah rilis uji gagal (${response.status}): ${await response.text()}`,
        );
    }

    const body = (await response.json()) as { data: ReleaseRow };
    createdReleaseIds.push(body.data.id);

    return body.data;
}

async function activateRelease(token: string, id: number): Promise<void> {
    const response = await fetch(
        `${API_URL}/api/mobile-app-releases/${id}/activate`,
        {
            method: 'PATCH',
            headers: apiHeaders(token),
        },
    );

    expect(response.status, `aktivasi rilis ${id} gagal`).toBe(200);
}

/**
 * Aktifkan rilis dengan kode versi sama dengan kode versi build, sehingga
 * halaman unduh bisa diuji tanpa banner/dialog pembaruan menutupinya.
 */
async function activateCurrentRelease(token: string): Promise<ReleaseRow> {
    await deactivateAllReleases(token);
    const created = await createRelease(token, releaseDraft('current'));
    await activateRelease(token, created.id);

    return created;
}

function releaseDraft(kind: ReleaseKind): ReleaseDraft {
    const versionCode =
        kind === 'current' ? BUILD_VERSION_CODE : nextVersionCode();
    const labels: Record<ReleaseKind, string> = {
        current: '0',
        optional: '1',
        mandatory: '2',
    };

    return {
        versionName: `9.${labels[kind]}.${versionCode}`,
        versionCode,
        minSupportedVersionCode: kind === 'mandatory' ? versionCode : 1,
    };
}

/**
 * Emulator lambat sering melukis satu frame di belakang DOM: assertion lolos tapi
 * screencap masih menampilkan frame lama. Tunggu jaringan tenang, dua rAF, lalu beri
 * jeda singkat sebelum mengambil bukti.
 */
async function settleForCapture(page: Page): Promise<void> {
    await page.waitForLoadState('networkidle').catch(() => null);
    await page
        .evaluate(
            () =>
                new Promise<void>((resolve) => {
                    requestAnimationFrame(() =>
                        requestAnimationFrame(() => resolve()),
                    );
                }),
        )
        .catch(() => null);
    await page.waitForTimeout(1500);
}

function captureScreenshot(name: string): void {
    mkdirSync(SHOT_DIR, { recursive: true });
    const png = execFileSync(
        ADB_BIN,
        ['-s', ADB_SERIAL, 'exec-out', 'screencap', '-p'],
        {
            maxBuffer: 64 * 1024 * 1024,
        },
    );
    writeFileSync(join(SHOT_DIR, `${name}.png`), png);
}

/** Pantau panggilan cek pembaruan agar bisa membuktikan pengecekan benar-benar jalan. */
function trackUpdateCheck(page: Page): void {
    page.context().on('response', (response) => {
        if (new URL(response.url()).pathname === '/api/mobile-app/latest') {
            latestStatuses.push(response.status());
        }
    });
}

/**
 * Aplikasi native membaca locale dari localStorage `app_locale` saat setiap
 * request (header X-Locale). Setel sebelum login supaya `/api/me` yang dipicu
 * login mengembalikan terjemahan Indonesia tanpa perlu reload WebView.
 */
async function launchInIndonesian(
    device: Parameters<typeof launchApp>[0],
): Promise<AppSession> {
    const session = await launchApp(device);
    await (
        await currentPage(session)
    ).evaluate(() => localStorage.setItem('app_locale', 'id'));

    return session;
}

async function gotoInApp(
    session: AppSession,
    path: string,
    apiPath: string,
): Promise<void> {
    await expect
        .poll(
            async () => {
                const navPage = await currentPage(session);
                const [response] = await Promise.all([
                    navPage
                        .waitForResponse(
                            (r) =>
                                new URL(r.url()).pathname === apiPath &&
                                r.request().method() === 'GET' &&
                                r.status() === 200,
                            { timeout: 20000 },
                        )
                        .catch(() => null),
                    navPage
                        .evaluate((target) => {
                            window.history.pushState({}, '', target);
                            window.dispatchEvent(new PopStateEvent('popstate'));
                        }, path)
                        .catch(() => null),
                ]);

                return response !== null;
            },
            { timeout: 90000 },
        )
        .toBe(true);
}

test.describe.configure({ mode: 'serial', timeout: 300000 });

test.afterAll(async () => {
    if (createdReleaseIds.length === 0) {
        return;
    }

    try {
        const token = await adminToken();

        for (const id of createdReleaseIds) {
            await deactivateRelease(token, id);
        }
    } catch (error) {
        console.warn(`Pembersihan rilis uji gagal: ${String(error)}`);
    }
});

test('tanpa rilis aktif tidak ada banner pembaruan', async () => {
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const token = await adminToken();
    await deactivateAllReleases(token);

    const session = await launchInIndonesian(device);
    trackUpdateCheck(await currentPage(session));

    try {
        await loginInWebView(session);
        await expect
            .poll(() => latestStatuses.length, { timeout: 90000 })
            .toBeGreaterThan(0);
        expect(latestStatuses[0], 'tanpa rilis aktif endpoint harus 404').toBe(
            404,
        );

        const page = await currentPage(session);
        await expect(page.getByTestId('mobile-update-banner')).toHaveCount(0);
        await expect(
            page.getByTestId('mobile-update-mandatory-dialog'),
        ).toHaveCount(0);
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});

test('rilis opsional menampilkan banner yang bisa ditutup', async () => {
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const token = await adminToken();
    const draft = releaseDraft('optional');
    const created = await createRelease(token, draft);
    await activateRelease(token, created.id);

    const session = await launchInIndonesian(device);

    try {
        await loginInWebView(session);

        const page = await currentPage(session);
        const banner = page.getByTestId('mobile-update-banner');
        await expect(banner).toBeVisible({ timeout: 90000 });
        await expect(
            banner.getByText(`Versi baru ${draft.versionName} tersedia`),
        ).toBeVisible();
        await expect(
            page.getByTestId('mobile-update-mandatory-dialog'),
        ).toHaveCount(0);

        await settleForCapture(page);
        captureScreenshot('android-update-banner');

        await banner.getByTestId('mobile-update-banner-dismiss').click();
        await expect(banner).toHaveCount(0);
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});

test('versi minimum lebih tinggi memunculkan dialog pembaruan wajib tanpa tombol tutup', async () => {
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const token = await adminToken();
    const draft = releaseDraft('mandatory');
    const created = await createRelease(token, draft);
    await activateRelease(token, created.id);

    const session = await launchInIndonesian(device);

    try {
        await loginInWebView(session);

        const page = await currentPage(session);
        const dialog = page.getByTestId('mobile-update-mandatory-dialog');
        await expect(dialog).toBeVisible({ timeout: 90000 });
        await expect(dialog.getByText('Pembaruan wajib')).toBeVisible();
        await expect(
            dialog.getByText(
                `Perbarui ke ${draft.versionName} untuk melanjutkan.`,
            ),
        ).toBeVisible();
        await expect(page.getByTestId('mobile-update-banner')).toHaveCount(0);
        // Hanya tombol aksi; tidak ada tombol tutup pada dialog wajib.
        await expect(dialog.getByRole('button')).toHaveCount(1);

        await settleForCapture(page);
        captureScreenshot('android-update-mandatory-dialog');

        await page.keyboard.press('Escape');
        await expect(dialog).toBeVisible();
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});

test('halaman Unduh Aplikasi tampil lengkap tanpa kartu QR di layar ponsel', async () => {
    const [device] = await android.devices();
    expect(device, 'emulator/device tidak terdeteksi').toBeDefined();

    const token = await adminToken();
    const release = await activateCurrentRelease(token);

    const session = await launchInIndonesian(device);

    try {
        await loginInWebView(session);
        await gotoInApp(session, '/mobile-app', '/api/mobile-app');

        const page = await currentPage(session);
        await expect(
            page.getByRole('heading', { name: 'Unduh Aplikasi' }),
        ).toBeVisible({
            timeout: 60000,
        });
        await expect(
            page.getByText(release.version_name, { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByText(`${release.file_size} B`).first(),
        ).toBeVisible();
        await expect(page.getByTestId('download-sha256-value')).toHaveText(
            release.sha256,
        );
        await expect(
            page.getByTestId('mobile-app-download-button'),
        ).toBeVisible();
        await expect(page.getByTestId('mobile-app-download-button')).toHaveText(
            /Unduh APK/,
        );
        // Kartu QR hanya untuk layar lebar (`hidden md:block`) — di ponsel tidak tampil.
        await expect(page.getByTestId('mobile-app-qr-card')).toBeHidden();
        await expect(page.getByTestId('mobile-app-qr')).toBeHidden();

        await settleForCapture(page);
        captureScreenshot('android-mobile-app-download');
    } finally {
        await device.shell(`am force-stop ${APP_PKG}`);
    }
});
