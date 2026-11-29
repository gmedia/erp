import { expect, test, type Locator, type Page } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { login } from '../helpers';

const EVIDENCE_DIR = 'e2e/e2e-full/mobile-sidebar';
const MOBILE_SHEET = '[data-slot="sidebar"][data-mobile="true"]';

test.use({ viewport: { width: 390, height: 844 }, hasTouch: true });

async function openSidebar(page: Page): Promise<Locator> {
    await page.locator('[data-slot="sidebar-trigger"]').click();
    const sheet = page.locator(MOBILE_SHEET);
    await expect(sheet).toBeVisible();
    return sheet;
}

async function waitForSheetSettled(sheet: Locator): Promise<void> {
    await expect
        .poll(async () => (await sheet.boundingBox())?.x ?? -1)
        .toBeGreaterThanOrEqual(-0.5);
}

async function openActiveAccountingGroup(sheet: Locator): Promise<void> {
    // Halaman aktif (/journal-entries) berada di grup Akuntansi, jadi grup itu
    // otomatis terbuka saat sheet dibuka (#679 butir 5).
    await expect(
        sheet.getByRole('link', { name: 'Jurnal Posting' }),
    ).toBeVisible({ timeout: 15000 });
}

test.describe('Mobile sidebar usability (#679)', () => {
    test.beforeEach(async ({ page }) => {
        // Seed the Indonesian locale once per browser context. The guard keeps
        // `app_locale` from being reset after the reload triggered by switching
        // language inside the user menu (see the language test below).
        await page.addInitScript(() => {
            if (!localStorage.getItem('e2e_locale_seeded')) {
                localStorage.setItem('app_locale', 'id');
                localStorage.setItem('e2e_locale_seeded', '1');
            }
        });
        await login(page, undefined, undefined, { requireDashboard: false });
        await page.goto('/journal-entries');
        await expect(page).toHaveURL(/\/journal-entries/, { timeout: 15000 });
    });

    test('tutup otomatis setelah mengetuk sub-menu', async ({ page }) => {
        const sheet = await openSidebar(page);
        await openActiveAccountingGroup(sheet);

        const subLink = sheet.getByRole('link', { name: 'Jurnal Posting' });
        await subLink.click();

        await expect(page).toHaveURL(/\/posting-journals/, { timeout: 15000 });
        await expect(sheet).toBeHidden();

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/mobile-after-tap-closed.png`,
        });
    });

    test('target sentuh item ponsel minimal 44 px', async ({ page }) => {
        const triggerBox = await page
            .locator('[data-slot="sidebar-trigger"]')
            .boundingBox();
        expect(triggerBox).not.toBeNull();
        expect(triggerBox!.height).toBeGreaterThanOrEqual(44);
        expect(triggerBox!.width).toBeGreaterThanOrEqual(44);

        const sheet = await openSidebar(page);
        await openActiveAccountingGroup(sheet);
        await waitForSheetSettled(sheet);

        mkdirSync(EVIDENCE_DIR, { recursive: true });
        await page.screenshot({
            path: `${EVIDENCE_DIR}/mobile-open-close-button.png`,
        });

        const parent = sheet.getByRole('button', { name: 'Akuntansi' });
        const sub = sheet.getByRole('link', { name: 'Jurnal Posting' });
        const userMenu = sheet.getByRole('button', { name: /Admin User/ });

        for (const [label, locator] of [
            ['parent', parent],
            ['sub', sub],
            ['user', userMenu],
        ] as const) {
            await locator.scrollIntoViewIfNeeded();
            const box = await locator.boundingBox();
            expect(box, `${label} tidak terlihat`).not.toBeNull();
            expect(box!.height, `${label} height`).toBeGreaterThanOrEqual(44);
        }
    });

    test('tooltip sub-menu tidak muncul di ponsel', async ({ page }) => {
        const sheet = await openSidebar(page);
        await openActiveAccountingGroup(sheet);

        await sheet.getByRole('button', { name: 'Akuntansi' }).focus();
        await sheet.getByRole('link', { name: 'Jurnal Posting' }).focus();

        await expect(
            page.locator('[data-slot="tooltip-content"]'),
        ).toBeHidden();
    });

    test('akordeon satu-buka di ponsel', async ({ page }) => {
        const sheet = await openSidebar(page);
        await openActiveAccountingGroup(sheet);

        const openContents = sheet.locator(
            '[data-slot="collapsible-content"][data-state="open"]',
        );
        await expect(openContents).toHaveCount(1);

        await sheet.getByRole('button', { name: 'Aset' }).click();

        await expect(openContents).toHaveCount(1);
        await expect(
            sheet.getByRole('link', { name: 'Jurnal Posting' }),
        ).toBeHidden();
    });

    test('tombol tutup menutup sheet', async ({ page }) => {
        const sheet = await openSidebar(page);
        await openActiveAccountingGroup(sheet);

        const closeButton = sheet.getByRole('button', { name: 'Tutup menu' });
        await expect(closeButton).toBeVisible();
        await closeButton.click();

        await expect(sheet).toBeHidden();
    });

    test('cari menu menemukan sub-menu dan bernavigasi', async ({ page }) => {
        const sheet = await openSidebar(page);
        const search = sheet.getByPlaceholder('Cari menu…');
        await expect(search).toBeVisible();
        await expect(search).not.toBeFocused();

        await search.fill('neraca');

        const result = sheet.locator('a[href="/reports/balance-sheet"]');
        await expect(result).toBeVisible();
        await expect(result).toContainText('Laporan Neraca');
        await result.click();

        await expect(page).toHaveURL(/\/reports\/balance-sheet/, {
            timeout: 15000,
        });
        await expect(sheet).toBeHidden();
    });

    test('kata kunci tanpa hasil menampilkan keadaan kosong', async ({
        page,
    }) => {
        const sheet = await openSidebar(page);
        const search = sheet.getByPlaceholder('Cari menu…');
        await search.fill('zzzz-menu-tidak-ada');

        await expect(sheet.getByText('Menu tidak ditemukan')).toBeVisible();
        await expect(
            sheet.getByRole('link', { name: /Laporan Neraca/ }),
        ).toHaveCount(0);
    });

    test('footer ponsel ringkas maksimal 72 px', async ({ page }) => {
        const sheet = await openSidebar(page);
        await waitForSheetSettled(sheet);

        const footer = sheet.locator('[data-slot="sidebar-footer"]');
        const box = await footer.boundingBox();
        expect(box, 'footer tidak terlihat').not.toBeNull();
        expect(box!.height).toBeLessThanOrEqual(72);
    });

    test('label grup hasil pencarian', async ({ page }) => {
        const sheet = await openSidebar(page);
        await sheet.getByPlaceholder('Cari menu…').fill('neraca');

        await expect(sheet.getByText('Hasil pencarian')).toBeVisible();
        await expect(
            sheet.getByText('Platform', { exact: true }),
        ).toHaveCount(0);
    });

    test('pemilih bahasa dapat mengganti bahasa dari menu pengguna', async ({
        page,
    }) => {
        const sheet = await openSidebar(page);
        await sheet.getByRole('button', { name: /Admin User/ }).click();

        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible();
        const english = menu.getByRole('menuitemradio', { name: 'English' });
        await expect(english).toBeVisible();

        const reloaded = page.waitForEvent('load');
        await english.click();
        await reloaded;

        const storedLocale = await page.evaluate(() =>
            localStorage.getItem('app_locale'),
        );
        expect(storedLocale).toBe('en');
    });

    test('Panduan Pengguna dapat dibuka dari menu pengguna', async ({
        page,
    }) => {
        const sheet = await openSidebar(page);
        await sheet.getByRole('button', { name: /Admin User/ }).click();

        const menu = page.getByRole('menu');
        const guide = menu.getByRole('menuitem', {
            name: /Panduan Pengguna/,
        });
        await expect(guide).toBeVisible();
        await guide.click();

        await expect(page).toHaveURL(/\/user-guide/, { timeout: 15000 });
        await expect(sheet).toBeHidden();
    });

    test('menu pengguna: baris bahasa ≥44 px dan label Indonesia', async ({
        page,
    }) => {
        const sheet = await openSidebar(page);
        await sheet.getByRole('button', { name: /Admin User/ }).click();

        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible();

        // Terjemahan berlaku di semua ukuran: Settings -> Pengaturan,
        // Log out -> Keluar (kunci nav.settings / nav.logout).
        const settings = menu.getByRole('menuitem', { name: 'Pengaturan' });
        const guide = menu.getByRole('menuitem', {
            name: 'Panduan Pengguna',
        });
        const logout = menu.getByRole('menuitem', { name: 'Keluar' });
        await expect(settings).toBeVisible();
        await expect(guide).toBeVisible();
        await expect(logout).toBeVisible();

        // Bendera SVG tampil di samping nama bahasa.
        await expect(menu.getByTestId('locale-flag-id')).toBeVisible();
        await expect(menu.getByTestId('locale-flag-en')).toBeVisible();

        // Di ponsel, baris bahasa dan item menu minimal 44 px.
        const languageRows = menu.getByRole('menuitemradio');
        const languageCount = await languageRows.count();
        expect(languageCount).toBeGreaterThan(0);

        const targets = [settings, guide, logout];
        for (let i = 0; i < languageCount; i += 1) {
            targets.push(languageRows.nth(i));
        }

        for (const target of targets) {
            // Menu terbuka memakai animasi zoom-in-95; tunggu sampai skala
            // kembali 1 agar tinggi terukur adalah tinggi diam (≥44 px).
            await expect
                .poll(async () => (await target.boundingBox())?.height ?? 0)
                .toBeGreaterThanOrEqual(44);
        }
    });
});
