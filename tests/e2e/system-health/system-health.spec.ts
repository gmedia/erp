import { expect, test, type Page, type Response } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { expectResponseOk, login } from '../helpers';

const HEALTH_VIEWER_EMAIL = 'system-health-viewer@example.com';
const NO_HEALTH_EMAIL = 'system-health-none@example.com';
const HEALTH_FIXTURE_PASSWORD = 'password';
const BACKUP_ARCHIVE_NAME = '2026-01-01-00-00-00.zip';
const READINESS_CHECK_COUNT = 13;

function runTinker(php: string): void {
    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        {
            stdio: 'inherit',
        },
    );
}

function ensureBackupArchiveFixture(): void {
    runTinker(
        [
            `$name = (string) config('backup.backup.name');`,
            `\\Illuminate\\Support\\Facades\\Storage::disk('backups')->put($name . '/${BACKUP_ARCHIVE_NAME}', str_repeat('x', 2048));`,
        ].join('\n'),
    );
}

function removeBackupArchiveFixture(): void {
    runTinker(
        [
            `$name = (string) config('backup.backup.name');`,
            `\\Illuminate\\Support\\Facades\\Storage::disk('backups')->delete($name . '/${BACKUP_ARCHIVE_NAME}');`,
        ].join('\n'),
    );
}

function waitForBackupListResponse(page: Page): Promise<Response> {
    return page.waitForResponse(
        (response: Response) =>
            response.url().endsWith('/api/system-health/backups') &&
            response.request().method() === 'GET',
    );
}

function ensureSystemHealthFixtures(): void {
    const php = [
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${HEALTH_FIXTURE_PASSWORD}');`,
        `$perm = \\App\\Models\\Permission::updateOrCreate(`,
        `    ['name' => 'system_health'],`,
        `    ['display_name' => 'System Health', 'parent_id' => null],`,
        `);`,
        `$make = function (string $email, string $name, array $permIds) use ($hash) {`,
        `    $user = \\App\\Models\\User::updateOrCreate(['email' => $email], [`,
        `        'name' => $name, 'password' => $hash, 'email_verified_at' => now(),`,
        `    ]);`,
        `    $code = 'EMP-' . strtoupper(substr(md5($email), 0, 8));`,
        `    $emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `        'employee_id' => $code, 'name' => $name, 'email' => $email,`,
        `    ]);`,
        `    $emp->permissions()->sync($permIds);`,
        `};`,
        `$make('${HEALTH_VIEWER_EMAIL}', 'System Health Viewer', [$perm->id]);`,
        `$make('${NO_HEALTH_EMAIL}', 'No Health Access', []);`,
        `app(\\App\\Health\\SystemHealthRunner::class)->run();`,
    ].join('\n');

    execFileSync(
        './vendor/bin/sail',
        ['artisan', 'tinker', `--execute=${php}`],
        {
            stdio: 'inherit',
        },
    );
}

function waitForSystemHealthResponse(
    page: Page,
    method: 'GET' | 'POST',
): Promise<Response> {
    return page.waitForResponse(
        (response: Response) =>
            response.url().includes('/api/system-health') &&
            response.request().method() === method,
    );
}

function waitForReadinessResponse(page: Page): Promise<Response> {
    return page.waitForResponse(
        (response: Response) =>
            response.url().endsWith('/api/system-health/readiness') &&
            response.request().method() === 'GET',
    );
}

test.describe('System Health', () => {
    test.beforeAll(() => {
        ensureSystemHealthFixtures();
    });

    test.afterAll(() => {
        removeBackupArchiveFixture();
    });

    test('halaman tampil dengan kartu status dan info versi', async ({
        page,
    }) => {
        await login(page);

        const responsePromise = waitForSystemHealthResponse(page, 'GET');
        await page.goto('/system-health');
        await expectResponseOk(await responsePromise);

        await expect(
            page.getByRole('heading', { name: 'System Health', exact: true }),
        ).toBeVisible();
        await expect(page.getByTestId('system-health-overall')).toBeVisible();
        await expect(
            page.getByTestId('system-health-card').first(),
        ).toBeVisible();
        await expect(
            page.getByText('Version', { exact: true }).last(),
        ).toBeVisible();
        await expect(page.getByText('Laravel', { exact: true })).toBeVisible();
    });

    test('kartu kesiapan go-live tampil dengan semua pemeriksaan dan tautan aksi', async ({
        page,
    }) => {
        await login(page);

        const healthPromise = waitForSystemHealthResponse(page, 'GET');
        const readinessPromise = waitForReadinessResponse(page);
        await page.goto('/system-health');
        await expectResponseOk(await healthPromise);
        await expectResponseOk(await readinessPromise);

        const card = page.getByTestId('system-health-readiness');
        await expect(card).toBeVisible();
        await expect(
            card.getByText('Go-Live Readiness', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByTestId('system-health-readiness-score'),
        ).toBeVisible();
        await expect(
            page.getByTestId('system-health-readiness-check'),
        ).toHaveCount(READINESS_CHECK_COUNT);
        await expect(
            page.getByTestId('system-health-readiness-action'),
        ).toHaveCount(READINESS_CHECK_COUNT);
    });

    test('kartu kesiapan go-live tampil rapi pada viewport mobile', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await login(page);

        const healthPromise = waitForSystemHealthResponse(page, 'GET');
        const readinessPromise = waitForReadinessResponse(page);
        await page.goto('/system-health');
        await expectResponseOk(await healthPromise);
        await expectResponseOk(await readinessPromise);

        const card = page.getByTestId('system-health-readiness');
        await expect(card).toBeVisible();
        await expect(
            page.getByTestId('system-health-readiness-check'),
        ).toHaveCount(READINESS_CHECK_COUNT);

        const overflow = await card.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(1);
    });

    test('kartu backup tampil dalam bahasa Indonesia pada locale id', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page);

        const responsePromise = waitForSystemHealthResponse(page, 'GET');
        await page.goto('/system-health');
        await expectResponseOk(await responsePromise);

        await expect(
            page.getByRole('heading', {
                name: 'Kesehatan Sistem',
                exact: true,
            }),
        ).toBeVisible();

        const backupCard = page
            .getByTestId('system-health-card')
            .filter({ hasText: 'Backup terakhir' });
        await expect(backupCard).toBeVisible();
        await expect(
            backupCard.getByText(/Latest backup|No backup archive yet\./),
        ).toHaveCount(0);
        const backupMessage = new RegExp(
            [
                'Belum ada arsip backup\\.',
                'Backup terakhir (berhasil dibuat|lebih dari)',
                'Arsip backup terakhir',
            ].join('|'),
        );

        await expect(backupCard.getByText(backupMessage)).toBeVisible();

        const readinessCard = page.getByTestId('system-health-readiness');
        await expect(readinessCard).toBeVisible();
        await expect(
            readinessCard.getByText('Kesiapan Go-Live', { exact: true }),
        ).toBeVisible();
    });

    test('kartu kesiapan go-live menerjemahkan token field dan komponen pada locale id', async ({
        page,
    }) => {
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });

        await page.route('**/api/system-health/readiness', async (route) => {
            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    overall_status: 'blocked',
                    score: 1,
                    max_score: 8,
                    company_id: 1,
                    checks: [
                        {
                            code: 'company_profile',
                            scope: 'company',
                            status: 'failed',
                            title_key:
                                'system_health.readiness.checks.company_profile.title',
                            detail_key:
                                'system_health.readiness.details.company_profile_incomplete',
                            detail_params: {
                                fields: 'name, tax_id, base_currency, logo',
                            },
                            action_url: '/companies',
                        },
                        {
                            code: 'operational_health',
                            scope: 'installation',
                            status: 'warning',
                            title_key:
                                'system_health.readiness.checks.operational_health.title',
                            detail_key:
                                'system_health.readiness.details.operational_health_missing',
                            detail_params: {
                                checks: 'backup, queue, scheduler, production_config',
                            },
                            action_url: '/system-health',
                        },
                    ],
                }),
            });
        });

        await login(page);

        const healthPromise = waitForSystemHealthResponse(page, 'GET');
        const readinessPromise = waitForReadinessResponse(page);
        await page.goto('/system-health');
        await expectResponseOk(await healthPromise);
        await expectResponseOk(await readinessPromise);

        const card = page.getByTestId('system-health-readiness');
        await expect(card).toBeVisible();
        await expect(
            card.getByText(
                'Lengkapi kolom profil perusahaan yang wajib: nama perusahaan, NPWP, mata uang dasar, logo perusahaan.',
            ),
        ).toBeVisible();
        await expect(
            card.getByText(
                'Pemeriksaan kesehatan tersimpan tidak lengkap untuk: Backup terakhir, Antrean, Penjadwal, Konfigurasi produksi',
            ),
        ).toBeVisible();
    });

    test('periksa sekarang memperbarui waktu pemeriksaan', async ({ page }) => {
        await login(page);

        const loadPromise = waitForSystemHealthResponse(page, 'GET');
        await page.goto('/system-health');
        await expectResponseOk(await loadPromise);

        const runPromise = waitForSystemHealthResponse(page, 'POST');
        await page.getByTestId('system-health-run-check').click();
        await expectResponseOk(await runPromise);

        await expect(page.getByTestId('system-health-overall')).toContainText(
            'Checked at',
        );
    });

    test('user tanpa permission system_health ditolak', async ({ page }) => {
        await login(page, NO_HEALTH_EMAIL, HEALTH_FIXTURE_PASSWORD, {
            requireDashboard: false,
        });

        const responsePromise = page.waitForResponse(
            (response: Response) =>
                response.url().includes('/api/system-health') &&
                response.request().method() === 'GET',
        );
        await page.goto('/system-health');
        const response = await responsePromise;

        expect(response.status()).toBe(403);
        await expect(page.getByTestId('system-health-card')).toHaveCount(0);
        await expect(page.getByTestId('system-health-readiness')).toHaveCount(
            0,
        );
    });

    test('arsip backup tampil dan dapat diunduh dengan izin', async ({
        page,
    }) => {
        ensureBackupArchiveFixture();
        await login(page);

        const listPromise = waitForBackupListResponse(page);
        await page.goto('/system-health');
        await expectResponseOk(await listPromise);

        const section = page.getByTestId('system-health-backups');
        await expect(section).toBeVisible();
        await expect(
            section.getByText('Backup archives', { exact: true }),
        ).toBeVisible();
        await expect(
            page.getByTestId('system-health-backup-row').first(),
        ).toBeVisible();

        const downloadPromise = page.waitForResponse(
            (response: Response) =>
                response.url().includes('/api/system-health/backups/') &&
                response.url().endsWith('/download') &&
                response.request().method() === 'GET',
        );
        await page.getByTestId('system-health-backup-download').first().click();

        expect((await downloadPromise).status()).toBe(200);
    });

    test('tombol unduh tidak tampil tanpa izin backup download', async ({
        page,
    }) => {
        ensureBackupArchiveFixture();
        await login(page, HEALTH_VIEWER_EMAIL, HEALTH_FIXTURE_PASSWORD);

        const listPromise = waitForBackupListResponse(page);
        await page.goto('/system-health');
        await expectResponseOk(await listPromise);

        await expect(
            page.getByTestId('system-health-backup-row').first(),
        ).toBeVisible();
        await expect(
            page.getByTestId('system-health-backup-download'),
        ).toHaveCount(0);
        await expect(
            page.getByText(
                'You need the backup download permission to download archives.',
            ),
        ).toBeVisible();
    });

    test('metrics panel loads metrics and stays within 390px viewport', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addInitScript(() => {
            localStorage.setItem('app_locale', 'id');
        });
        await login(page, HEALTH_VIEWER_EMAIL, HEALTH_FIXTURE_PASSWORD);

        const healthPromise = waitForSystemHealthResponse(page, 'GET');
        const metricsPromise = page.waitForResponse(
            (response) =>
                response.url().endsWith('/api/system-health/metrics') &&
                response.request().method() === 'GET',
            { timeout: 30000 },
        );
        await page.goto('/system-health');
        await expectResponseOk(await healthPromise);
        await expectResponseOk(await metricsPromise);

        const panel = page.getByTestId('system-health-metrics-panel');
        await expect(panel).toBeVisible();
        await expect(
            panel.getByTestId('system-health-metric-card').first(),
        ).toBeVisible();

        const docOverflow = await page.evaluate(
            () => document.documentElement.scrollWidth - window.innerWidth,
        );
        expect(docOverflow).toBeLessThanOrEqual(1);
        const panelOverflow = await panel.evaluate(
            (el) => el.scrollWidth - el.clientWidth,
        );
        expect(panelOverflow).toBeLessThanOrEqual(1);
    });
});
