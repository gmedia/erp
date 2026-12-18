import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

/**
 * E2E smoke Bukti Audit ITGC 5-kontrol (/itgc-audit, T9C-PR6, #1689).
 *
 * Memverifikasi halaman pada desktop 1440x900 dan mobile 390x844: endpoint
 * daftar mengembalikan 200, heading, grid lima kontrol, tabel paket, tanpa
 * overflow horizontal di mobile, dialog generate dapat dibuka dan ditutup,
 * serta tidak ada console/page error.
 */

const PAGE_URL = '/itgc-audit';
const DESKTOP = { width: 1440, height: 900 };
const MOBILE = { width: 390, height: 844 };
const CONTROL_CODES = ['AC-01', 'AC-02', 'CM-01', 'OP-01', 'BC-01'] as const;

function trackErrors(page: Page): string[] {
    const errors: string[] = [];

    page.on('pageerror', (error) => {
        errors.push(`pageerror: ${String(error)}`);
    });
    page.on('console', (message) => {
        if (message.type() !== 'error') return;
        const text = message.text();
        if (text.includes('Failed to send logs')) return;
        if (text.includes('Download the React DevTools')) return;
        errors.push(`console: ${text}`);
    });

    return errors;
}

async function preparePage(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'en'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function openItgcAudit(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/itgc-audit' &&
            response.request().method() === 'GET',
    );
    await page.goto(PAGE_URL);
    expect((await listResponse).status()).toBe(200);
    await expect(
        page.getByRole('heading', { level: 1, name: 'ITGC Audit Evidence' }),
    ).toBeVisible();
    await expect(page.getByTestId('itgc-audit-controls-grid')).toBeVisible();
    await expect(page.getByTestId('itgc-audit-packages-table')).toBeVisible();
}

async function openAndCloseGenerateDialog(page: Page): Promise<void> {
    const fiscalYearsResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/fiscal-years' &&
            response.request().method() === 'GET',
    );
    await page.getByTestId('itgc-audit-generate-button').click();
    const dialog = page.getByTestId('itgc-audit-generate-dialog');
    await expect(dialog).toBeVisible();
    expect((await fiscalYearsResponse).status()).toBe(200);
    await expect(
        dialog.getByTestId('itgc-audit-generate-submit'),
    ).toBeVisible();
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(dialog).toBeHidden();
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const fits = await page.evaluate(
        () => document.documentElement.scrollWidth <= window.innerWidth + 1,
    );
    expect(
        fits,
        'document.documentElement.scrollWidth <= window.innerWidth + 1',
    ).toBe(true);

    const mobileList = page.getByTestId('mobile-card-list');
    if ((await mobileList.count()) > 0) {
        const overflow = await mobileList.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(overflow, 'mobile card list fits viewport').toBeLessThanOrEqual(
            1,
        );
    }
}

test.describe('ITGC audit evidence desktop 1440x900', () => {
    test.use({ viewport: DESKTOP, colorScheme: 'light' });

    test('renders five-control overview, packages table, and generate dialog', async ({
        page,
    }) => {
        const errors = trackErrors(page);
        await preparePage(page);
        await openItgcAudit(page);

        for (const code of CONTROL_CODES) {
            await expect(
                page.getByTestId(`itgc-audit-control-${code}`),
            ).toBeVisible();
        }

        await expect(
            page.getByTestId('itgc-audit-packages-table'),
        ).toContainText('ITGC-');

        await openAndCloseGenerateDialog(page);

        expect(errors, errors.join('\n')).toEqual([]);
    });
});

test.describe('ITGC audit evidence mobile 390x844', () => {
    test.use({ viewport: MOBILE, colorScheme: 'light' });

    test('fits mobile viewport without horizontal overflow and opens generate dialog', async ({
        page,
    }) => {
        const errors = trackErrors(page);
        await preparePage(page);
        await openItgcAudit(page);

        await expectNoHorizontalOverflow(page);

        for (const code of CONTROL_CODES) {
            await expect(
                page.getByTestId(`itgc-audit-control-${code}`),
            ).toBeVisible();
        }

        await openAndCloseGenerateDialog(page);
        await expectNoHorizontalOverflow(page);

        expect(errors, errors.join('\n')).toEqual([]);
    });
});
