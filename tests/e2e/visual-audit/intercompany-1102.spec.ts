import { expect, type Page, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { DEFAULT_E2E_PASSWORD, E2E_DELEGATE_EMAIL } from '../helpers';

/**
 * Bukti visual #1102 (bukan test regresi; direktori visual-audit dikecualikan dari CI).
 * HANYA jalankan lewat `bash scripts/e2e-full.sh` (DB di-reset): spec ini membuat data demo dan
 * sengaja mengubah satu baris jurnal cermin agar rekonsiliasi menampilkan "Tidak Cocok".
 */
const OUT = '/tmp/shots-1102';
const bearer = (token: string) => ({
    Accept: 'application/json',
    Authorization: `Bearer ${token}`,
});

async function api<T>(
    page: Page,
    token: string,
    method: 'post' | 'put' | 'get',
    url: string,
    data?: unknown,
): Promise<T> {
    const response = await page.request[method](url, {
        headers: bearer(token),
        data,
    });
    expect(
        response.status(),
        `${method} ${url}: ${await response.text()}`,
    ).toBeLessThan(300);
    return ((await response.json()) as { data: T }).data;
}

test('bukti visual halaman antar perusahaan', async ({ page, browser }) => {
    test.setTimeout(240_000);
    const errors: string[] = [];
    page.on('pageerror', (error) => errors.push(`pageerror: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error')
            errors.push(`console: ${message.text()}`);
    });

    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await page.goto('/accounting/intercompany');
    const token = (await page.evaluate(() =>
        localStorage.getItem('api_token'),
    )) as string;
    const managerLogin = await page.request.post('/api/login', {
        headers: { Accept: 'application/json' },
        data: {
            email: E2E_DELEGATE_EMAIL,
            password: DEFAULT_E2E_PASSWORD,
            device_name: 'visual-1102',
        },
    });
    const managerToken = ((await managerLogin.json()) as { token: string })
        .token;

    const idr = (
        await api<Array<{ id: number; code: string }>>(
            page,
            token,
            'get',
            '/api/currencies?search=IDR&per_page=5',
        )
    ).find((c) => c.code === 'IDR')!;
    const parent = (
        await api<Array<{ id: number; is_default: boolean }>>(
            page,
            token,
            'get',
            '/api/companies?per_page=100',
        )
    ).find((c) => c.is_default)!;

    const make = (code: string, name: string) =>
        api<{ id: number; ulid: string }>(
            page,
            token,
            'post',
            '/api/companies',
            { code, name, base_currency_id: idr.id, is_active: true },
        );
    const run = Date.now().toString(36).toUpperCase();
    const logistik = await make(`SML-${run}`, 'PT Sinar Mandiri Logistik');
    const retail = await make(`NRT-${run}`, 'PT Nusantara Retail Prima');

    const create = (
        target: number,
        type: string,
        amount: string,
        date: string,
        extra: Record<string, unknown> = {},
    ) =>
        api<{ ulid: string; id: number }>(
            page,
            token,
            'post',
            '/api/intercompany-transactions',
            {
                source_company_id: parent.id,
                target_company_id: target,
                transaction_type: type,
                transaction_date: date,
                currency_id: idr.id,
                amount,
                reference: 'Jasa manajemen grup',
                ...extra,
            },
        );
    const step = (
        ulid: string,
        tk: string,
        action: string,
        body: unknown = {},
    ) =>
        api(
            page,
            tk,
            'post',
            `/api/intercompany-transactions/${ulid}/${action}`,
            body,
        );

    // Terposting (cocok) ke Logistik, dibalik, menunggu persetujuan, draf; satu terposting ke Retail yang sengaja dibuat tidak cocok.
    const posted = await create(
        logistik.id,
        'sale',
        '125000000.00',
        '2026-06-10',
    );
    for (const [tk, a] of [
        [token, 'submit'],
        [managerToken, 'approve'],
        [token, 'post'],
    ] as const)
        await step(posted.ulid, tk, a);
    const reversed = await create(
        logistik.id,
        'recharge',
        '18500000.00',
        '2026-06-12',
    );
    for (const [tk, a] of [
        [token, 'submit'],
        [managerToken, 'approve'],
        [token, 'post'],
    ] as const)
        await step(reversed.ulid, tk, a);
    await step(reversed.ulid, token, 'reverse', {
        reversal_date: '2026-06-18',
        reason: 'Koreksi nominal penagihan jasa',
    });
    const pending = await create(
        retail.id,
        'sale',
        '42750000.00',
        '2026-06-20',
    );
    await step(pending.ulid, token, 'submit');
    await create(retail.id, 'recharge', '9800000.00', '2026-06-22');
    const mismatched = await create(
        retail.id,
        'sale',
        '60000000.00',
        '2026-06-05',
    );
    for (const [tk, a] of [
        [token, 'submit'],
        [managerToken, 'approve'],
        [token, 'post'],
    ] as const)
        await step(mismatched.ulid, tk, a);
    execFileSync(
        'scripts/sail-php',
        [
            'artisan',
            'tinker',
            `--execute=\\DB::table('journal_entry_lines')->whereIn('journal_entry_id', [\\App\\Models\\IntercompanyTransaction::find(${mismatched.id})->target_journal_entry_id])->where('credit', '>', 0)->update(['credit' => '55000000.00']);`,
        ],
        { encoding: 'utf8' },
    );

    const settle = async () => {
        await expect(page.getByTestId('intercompany-kpis')).toBeVisible();
        await expect(
            page.getByRole('row').filter({ hasText: 'Terposting' }).first(),
        ).toBeVisible();
        await page.waitForLoadState('networkidle');
    };
    const shoot = (name: string) =>
        page.screenshot({ path: `${OUT}/${name}.png` });

    try {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto('/accounting/intercompany');
        await settle();
        await shoot('intercompany-index-desktop-light');

        await page.evaluate(() => localStorage.setItem('appearance', 'dark'));
        await page.reload();
        await settle();
        await expect(page.locator('html')).toHaveClass(/dark/);
        await shoot('intercompany-index-desktop-dark');

        await page.evaluate(() => localStorage.setItem('appearance', 'light'));
        await page.goto('/accounting/intercompany');
        await settle();
        await page.getByRole('tab', { name: 'Rekonsiliasi' }).click();
        await expect(
            page.getByRole('tab', { name: 'Rekonsiliasi' }),
        ).toHaveAttribute('aria-selected', 'true');
        await expect(
            page.getByRole('tab', { name: 'Transaksi', exact: true }),
        ).toHaveAttribute('aria-selected', 'false');
        await expect(
            page
                .getByTestId('reconciliation-pair')
                .filter({ hasText: 'PT Sinar Mandiri Logistik' }),
        ).toBeVisible();
        await expect(
            page
                .getByTestId('reconciliation-pair')
                .filter({ hasText: 'PT Nusantara Retail Prima' }),
        ).toBeVisible();
        await expect(page.getByText('Tidak Cocok').first()).toBeVisible();
        await expect(
            page.getByText('Cocok', { exact: true }).first(),
        ).toBeVisible();
        await shoot('intercompany-reconciliation-desktop-light');

        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/accounting/intercompany');
        await expect(page.getByTestId('mobile-card').first()).toBeVisible();
        await page.waitForLoadState('networkidle');
        const overflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);
        await shoot('intercompany-index-mobile-light');
    } finally {
        for (const company of [logistik, retail]) {
            await page.request.put(`/api/companies/${company.ulid}`, {
                headers: bearer(token),
                data: { is_active: false },
            });
        }
        void browser;
    }

    expect(errors, errors.join('\n')).toEqual([]);
});
