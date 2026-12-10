import { expect, test, type Page } from '@playwright/test';
import { login } from '../helpers';

interface MockRun {
    id: number;
    ulid: string;
    fiscal_year_id: number;
    fiscal_year: { id: number; name: string };
    period_start: string;
    period_end: string;
    status: 'calculated' | 'posted';
    journal_entry_id: number | null;
    journal_entry: { id: number; entry_number: string } | null;
    created_by: number;
    created_by_user: { id: number; name: string };
    posted_by: number | null;
    posted_by_user: { id: number; name: string } | null;
    posted_at: string | null;
    lines_count: number;
}

const MOCK_RUNS: MockRun[] = [
    {
        id: 701,
        ulid: '01j2m3n4p5q6r7s8t9v0w1x2y5',
        fiscal_year_id: 1,
        fiscal_year: { id: 1, name: 'FY 2024' },
        period_start: '2024-01-01',
        period_end: '2024-01-31',
        status: 'calculated',
        journal_entry_id: null,
        journal_entry: null,
        created_by: 1,
        created_by_user: { id: 1, name: 'Budi Santoso' },
        posted_by: null,
        posted_by_user: null,
        posted_at: null,
        lines_count: 12,
    },
    {
        id: 702,
        ulid: '01j2m3n4p5q6r7s8t9v0w1x2y6',
        fiscal_year_id: 2,
        fiscal_year: { id: 2, name: 'FY 2025' },
        period_start: '2025-02-01',
        period_end: '2025-02-28',
        status: 'posted',
        journal_entry_id: 55,
        journal_entry: { id: 55, entry_number: 'JE-2025-0055' },
        created_by: 1,
        created_by_user: { id: 1, name: 'Siti Rahayu' },
        posted_by: 1,
        posted_by_user: { id: 1, name: 'Siti Rahayu' },
        posted_at: '2025-03-01T00:00:00Z',
        lines_count: 8,
    },
];

async function mockRunsApi(page: Page): Promise<void> {
    await page.route(
        /\/api\/asset-depreciation-runs(\?.*)?$/,
        async (route) => {
            if (route.request().method() !== 'GET') {
                await route.fallback();
                return;
            }

            await route.fulfill({
                status: 200,
                contentType: 'application/json',
                body: JSON.stringify({
                    data: MOCK_RUNS,
                    meta: {
                        current_page: 1,
                        per_page: 15,
                        total: MOCK_RUNS.length,
                        last_page: 1,
                        from: 1,
                        to: MOCK_RUNS.length,
                    },
                }),
            });
        },
    );
}

async function openList(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') ===
                '/api/asset-depreciation-runs',
        { timeout: 20000 },
    );
    await page.goto('/asset-depreciation-runs');
    await listResponse;
}

async function expectNoHorizontalScroll(page: Page): Promise<void> {
    const viewport = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const documentOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth,
    );
    expect(documentOverflow).toBeLessThanOrEqual(viewport + 1);

    const listOverflow = await page
        .getByTestId('mobile-card-list')
        .evaluate((element) => element.scrollWidth - element.clientWidth);
    expect(listOverflow).toBeLessThanOrEqual(1);
}

for (const width of [390, 360] as const) {
    test.describe(`Asset Depreciation Runs cards at ${width}px`, () => {
        test.use({ viewport: { width, height: 844 }, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
            await mockRunsApi(page);
        });

        test('shows fiscal year, period, lines, status and actions without a table', async ({
            page,
        }) => {
            await openList(page);

            await expect(page.getByTestId('mobile-card')).toHaveCount(
                MOCK_RUNS.length,
            );
            await expect(page.locator('table')).toHaveCount(0);

            const firstCard = page.getByTestId('mobile-card').first();
            await expect(firstCard).toBeVisible();
            await expect(firstCard.getByTestId('mobile-card-title')).toHaveText(
                'FY 2024',
            );
            await expect(
                firstCard.getByTestId('mobile-card-subtitle'),
            ).not.toBeEmpty();
            await expect(firstCard).toContainText(/Dihitung|calculated/);
            await expect(firstCard).toContainText(/12 Aset|12 Assets/);

            await expectNoHorizontalScroll(page);

            await firstCard
                .getByTestId('mobile-card-actions')
                .getByRole('button')
                .click();
            await expect(
                page.getByRole('menuitem', { name: /Posting|Post/ }),
            ).toBeVisible();
            await expect(
                page.getByRole('menuitem', { name: /Batalkan|Void/ }),
            ).toBeVisible();
            await page.keyboard.press('Escape');
        });
    });
}

test.describe('Asset Depreciation Runs desktop table', () => {
    test.use({ viewport: { width: 1280, height: 900 } });

    test.beforeEach(async ({ page }) => {
        await login(page, undefined, undefined, { requireDashboard: false });
        await mockRunsApi(page);
    });

    test('keeps the table on desktop and hides mobile cards', async ({
        page,
    }) => {
        await openList(page);

        await expect(page.getByTestId('mobile-card')).toHaveCount(0);
        await expect(page.locator('table')).toBeVisible();
        await expect(
            page.locator('thead th', { hasText: 'Fiscal Year' }).first(),
        ).toBeVisible();
        await expect(
            page.locator('tbody tr').first().getByText('FY 2024'),
        ).toBeVisible();
        await expect(
            page
                .locator('tbody tr')
                .first()
                .getByRole('button', { name: 'Actions' }),
        ).toBeVisible();
    });
});
