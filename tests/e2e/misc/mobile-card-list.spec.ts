import {
    expect,
    test,
    type Page,
    type Request,
    type TestInfo,
} from '@playwright/test';
import { login, searchAndWaitForApi } from '../helpers';

const MIN_TOUCH_TARGET = 44;

interface PilotPage {
    route: string;
    apiPath: string;
    opensProfile?: boolean;
}

const PILOT_PAGES: PilotPage[] = [
    { route: '/employees', apiPath: '/api/employees' },
    { route: '/products', apiPath: '/api/products' },
    { route: '/purchase-orders', apiPath: '/api/purchase-orders' },
    { route: '/customer-invoices', apiPath: '/api/customer-invoices' },
    { route: '/journal-entries', apiPath: '/api/journal-entries' },
    { route: '/assets', apiPath: '/api/assets', opensProfile: true },
];

function trackLastListRequest(page: Page, apiPath: string): () => string {
    let lastUrl = '';
    page.on('request', (request) => {
        const url = new URL(request.url());
        if (
            request.method() === 'GET' &&
            url.pathname.replace(/\/+$/, '') === apiPath
        ) {
            lastUrl = request.url();
        }
    });
    return () => lastUrl;
}

function searchParamOf(url: string): string | null {
    if (!url) return null;
    return new URL(url).searchParams.get('search');
}

function traceApiRequests(
    page: Page,
    apiPath: string,
    startedAt: number,
): void {
    const sentAt = new Map<Request, number>();
    const elapsed = () => `t=${Date.now() - startedAt}ms`;
    const isListRequest = (request: Request) => {
        const url = new URL(request.url());
        return (
            request.method() === 'GET' &&
            url.pathname.replace(/\/+$/, '') === apiPath
        );
    };
    console.log(`[833] listener-installed ${elapsed()} route=${apiPath}`);
    page.on('request', (request) => {
        if (!isListRequest(request)) return;
        sentAt.set(request, Date.now());
        const url = new URL(request.url());
        console.log(
            `[833] req ${elapsed()} search=${JSON.stringify(url.searchParams.get('search'))} page=${url.searchParams.get('page')} per_page=${url.searchParams.get('per_page')} url=${request.url()}`,
        );
    });
    page.on('response', (response) => {
        const request = response.request();
        if (!isListRequest(request)) return;
        const took = Date.now() - (sentAt.get(request) ?? Date.now());
        console.log(
            `[833] res ${elapsed()} status=${response.status()} took=${took}ms url=${response.url()}`,
        );
    });
    page.on('requestfailed', (request) => {
        if (!isListRequest(request)) return;
        console.log(
            `[833] reqfailed ${elapsed()} reason=${request.failure()?.errorText} url=${request.url()}`,
        );
    });
}

async function logSearchInput(
    label: string,
    searchInput: ReturnType<Page['getByTestId']>,
    startedAt: number,
): Promise<void> {
    const value = await searchInput.inputValue().catch(() => '<unavailable>');
    console.log(
        `[833] input ${label} t=${Date.now() - startedAt}ms value=${JSON.stringify(value)}`,
    );
}

async function attachSearchDiagnostics(
    testInfo: TestInfo,
    lastRequestUrl: string,
    detail: { activeSearch: string | null; searchTerm: string },
) {
    await testInfo.attach('search-diagnostics', {
        body: JSON.stringify(
            {
                lastListRequestUrl: lastRequestUrl || null,
                activeSearch: detail.activeSearch,
                searchTerm: detail.searchTerm,
            },
            null,
            2,
        ),
        contentType: 'application/json',
    });
}

async function openCards(page: Page, route: string, apiPath: string) {
    const responsePromise = page.waitForResponse(
        (response) =>
            response.request().method() === 'GET' &&
            new URL(response.url()).pathname.replace(/\/+$/, '') === apiPath,
        { timeout: 20000 },
    );
    await page.goto(route);
    await responsePromise;
    await expect(page.getByTestId('mobile-card').first()).toBeVisible({
        timeout: 20000,
    });
}

async function expectNoHorizontalScroll(page: Page) {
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

async function expectCardActionTouchTarget(page: Page) {
    const action = page
        .getByTestId('mobile-card-actions')
        .first()
        .locator('button');
    await expect(action).toBeVisible();
    const box = await action.boundingBox();
    expect(box).not.toBeNull();
    if (!box) return;
    expect(box.width).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
    expect(box.height).toBeGreaterThanOrEqual(MIN_TOUCH_TARGET);
}

async function closeDialog(page: Page) {
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog).not.toBeVisible();
}

async function expectToolbarWithinViewport(page: Page) {
    const viewportWidth = await page.evaluate(
        () => document.documentElement.clientWidth,
    );
    const toolbar = page.getByTestId('data-table-toolbar');
    await expect(toolbar).toBeVisible();

    const toolbarOverflow = await toolbar.evaluate(
        (element) => element.scrollWidth - element.clientWidth,
    );
    expect(
        toolbarOverflow,
        'toolbar tidak boleh punya geser horizontal',
    ).toBeLessThanOrEqual(1);

    const toolbarTestIds = [
        'filter-button',
        'add-button',
        'export-button',
        'columns-button',
    ];
    if ((await page.getByTestId('hidden-columns-indicator').count()) > 0) {
        toolbarTestIds.push('hidden-columns-indicator');
    }
    for (const testId of toolbarTestIds) {
        const button = page.getByTestId(testId);
        await expect(button, `tombol ${testId} harus terlihat`).toBeVisible();
        const box = await button.boundingBox();
        expect(box, `tombol ${testId} harus punya kotak`).not.toBeNull();
        if (!box) continue;
        expect(
            box.x,
            `tombol ${testId} tidak keluar kiri`,
        ).toBeGreaterThanOrEqual(0);
        expect(
            box.x + box.width,
            `tombol ${testId} harus di dalam viewport`,
        ).toBeLessThanOrEqual(viewportWidth + 0.5);
    }

    const addButton = page.getByTestId('add-button');
    await expect(addButton).toContainText('Tambah');
    const addMetrics = await addButton.evaluate((element) => ({
        scrollWidth: element.scrollWidth,
        clientWidth: element.clientWidth,
    }));
    expect(
        addMetrics.scrollWidth,
        'label Tambah tidak boleh terpotong',
    ).toBeLessThanOrEqual(addMetrics.clientWidth);

    const sortSelect = page.getByTestId('mobile-sort-select');
    await expect(sortSelect, 'pemilih urutan tetap ada').toBeVisible();
    const sortBox = await sortSelect.boundingBox();
    expect(sortBox).not.toBeNull();
    if (sortBox) {
        expect(sortBox.x + sortBox.width).toBeLessThanOrEqual(
            viewportWidth + 0.5,
        );
    }

    const showMore = page.getByRole('button', { name: 'Selengkapnya' });
    if ((await showMore.count()) > 0) {
        const showMoreBox = await showMore.first().boundingBox();
        if (showMoreBox) {
            const rightGap =
                viewportWidth - (showMoreBox.x + showMoreBox.width);
            expect(
                rightGap,
                'link Selengkapnya tidak menempel tepi kanan',
            ).toBeGreaterThanOrEqual(8);
        }
    }
}

const TOOLBAR_PAGES = [
    { route: '/employees', apiPath: '/api/employees' },
    { route: '/purchase-orders', apiPath: '/api/purchase-orders' },
];

for (const viewport of [
    { width: 390, height: 844 },
    { width: 360, height: 800 },
]) {
    test.describe(`Issue #690: toolbar ponsel ${viewport.width}px locale id`, () => {
        test.use({ viewport, hasTouch: true });

        test.beforeEach(async ({ page }) => {
            await page.addInitScript(() =>
                localStorage.setItem('app_locale', 'id'),
            );
            await login(page, undefined, undefined, {
                requireDashboard: false,
            });
        });

        for (const { route, apiPath } of TOOLBAR_PAGES) {
            test(`${route}: tombol toolbar di dalam viewport dan label Tambah utuh`, async ({
                page,
            }) => {
                await openCards(page, route, apiPath);
                await expectToolbarWithinViewport(page);
            });
        }
    });
}

test.describe('Issue #690: daftar kartu di ponsel 390px locale id', () => {
    test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const { route, apiPath, opensProfile } of PILOT_PAGES) {
        test(`${route}: kartu tampil, tanpa geser horizontal, dan tanpa tabel`, async ({
            page,
        }) => {
            await openCards(page, route, apiPath);

            await expect(page.getByTestId('mobile-card').first()).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
            await expect(page.getByTestId('select-row')).toHaveCount(0);
            await expect(page.getByTestId('select-all')).toHaveCount(0);
            await expectNoHorizontalScroll(page);
            await expectCardActionTouchTarget(page);
        });

        test(`${route}: ketuk kartu membuka detail`, async ({ page }) => {
            await openCards(page, route, apiPath);

            await page.getByTestId('mobile-card').first().click();
            if (opensProfile) {
                await expect(page).toHaveURL(/\/assets\/[^/]+$/, {
                    timeout: 20000,
                });
            } else {
                await closeDialog(page);
            }
        });

        test(`${route}: menu aksi >=44px dan tidak membuka detail`, async ({
            page,
        }) => {
            await openCards(page, route, apiPath);

            await expectCardActionTouchTarget(page);
            await page
                .getByTestId('mobile-card-actions')
                .first()
                .locator('button')
                .click();

            await expect(page.getByRole('menu')).toBeVisible();
            await expect(page.getByRole('dialog')).toHaveCount(0);

            await page.keyboard.press('Escape');
            await expect(page.getByRole('menu')).not.toBeVisible();
        });

        test(`${route}: cari dan paginasi bekerja`, async ({
            page,
        }, testInfo) => {
            const startedAt = Date.now();
            const lastListUrl = trackLastListRequest(page, apiPath);
            traceApiRequests(page, apiPath, startedAt);
            await openCards(page, route, apiPath);
            console.log(`[833] opened ${route} t=${Date.now() - startedAt}ms`);

            // #781: baca judul dari daftar stabil sebelum paginasi; judul dari
            // render transisi bisa kosong sehingga query tidak berubah dan
            // TanStack Query tidak mengirim request pencarian baru.
            const title = await page
                .getByTestId('mobile-card-title')
                .first()
                .innerText();
            const searchTerm = title.trim().split(/\s+/)[0] ?? '';
            expect(
                searchTerm.length,
                'kata kunci pencarian tidak boleh kosong',
            ).toBeGreaterThan(0);

            const next = page.getByLabel('Go to next page');
            if ((await next.getAttribute('aria-disabled')) !== 'true') {
                const nextResponse = page.waitForResponse((response) => {
                    if (response.request().method() !== 'GET') return false;
                    const url = new URL(response.url());
                    return (
                        url.pathname.replace(/\/+$/, '') === apiPath &&
                        url.searchParams.get('page') === '2'
                    );
                });
                await next.click();
                await nextResponse;
                await expect(
                    page.getByTestId('mobile-card').first(),
                ).toBeVisible();
            }

            const currentPerPage = (
                await page.getByTestId('page-size-select').innerText()
            ).trim();
            const targetPerPage = currentPerPage === '10' ? '25' : '10';
            const pageSizeResponse = page.waitForResponse((response) => {
                if (response.request().method() !== 'GET') return false;
                const url = new URL(response.url());
                return (
                    url.pathname.replace(/\/+$/, '') === apiPath &&
                    url.searchParams.get('per_page') === targetPerPage
                );
            });
            await page.getByTestId('page-size-select').click();
            await page
                .getByRole('option', { name: targetPerPage, exact: true })
                .click();
            await pageSizeResponse;
            await expect(page.getByTestId('mobile-card').first()).toBeVisible();

            // Nilai perantara memastikan query key berubah sebelum kata kunci target.
            const searchInput = page.getByTestId('search-input');
            await logSearchInput('before-intermediate', searchInput, startedAt);
            const searchMatches = (value: string) => (url: string) => {
                const parsed = new URL(url);
                return (
                    parsed.pathname.replace(/\/+$/, '') === apiPath &&
                    parsed.searchParams.get('search') === value
                );
            };
            // Nilai identik dengan search aktif tidak memicu request baru, jadi waitForResponse timeout.
            const intermediate = `${searchTerm}x`;
            await searchAndWaitForApi(
                page,
                searchInput,
                intermediate,
                searchMatches(intermediate),
            ).catch(async (error) => {
                await attachSearchDiagnostics(testInfo, lastListUrl(), {
                    activeSearch: searchParamOf(lastListUrl()),
                    searchTerm: intermediate,
                });
                throw error;
            });
            const activeBeforeTarget = searchParamOf(lastListUrl());
            console.log(
                `[833] intermediate-done t=${Date.now() - startedAt}ms activeSearch=${JSON.stringify(activeBeforeTarget)} input=${JSON.stringify(await searchInput.inputValue())}`,
            );
            expect(activeBeforeTarget).toBe(intermediate);
            await logSearchInput('before-target', searchInput, startedAt);
            await searchAndWaitForApi(
                page,
                searchInput,
                searchTerm,
                searchMatches(searchTerm),
            ).catch(async (error) => {
                await attachSearchDiagnostics(testInfo, lastListUrl(), {
                    activeSearch: searchParamOf(lastListUrl()),
                    searchTerm,
                });
                throw error;
            });
            await expect(page.getByTestId('mobile-card').first()).toBeVisible();
            await expect(page.locator('table')).toHaveCount(0);
        });
    }

    test('/journal-entries: kartu menampilkan total debit sebagai angka utama', async ({
        page,
    }) => {
        await openCards(page, '/journal-entries', '/api/journal-entries');

        const amount = page
            .getByTestId('mobile-card')
            .first()
            .getByTestId('mobile-card-amount');
        await expect(amount).toBeVisible();
        await expect(amount).toContainText(/Rp/);
    });

    test('/employees: badge kolom tersembunyi menempel di tombol Kolom', async ({
        page,
    }) => {
        await openCards(page, '/employees', '/api/employees');

        const columnsButton = page.getByTestId('columns-button');
        const indicator = columnsButton.getByTestId('hidden-columns-indicator');
        await expect(indicator).toBeVisible();
        await expect(indicator).toHaveAttribute(
            'aria-label',
            /kolom disembunyikan/,
        );
    });
});
