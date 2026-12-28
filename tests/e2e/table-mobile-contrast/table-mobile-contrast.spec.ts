import { expect, test } from '@playwright/test';
import { expectResponseOk, login } from '../helpers';

function luminance(rgb: [number, number, number]): number {
    const [r, g, b] = rgb.map((c) => {
        const v = c / 255;
        return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(
    a: [number, number, number],
    b: [number, number, number],
): number {
    const la = luminance(a);
    const lb = luminance(b);

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

function parseRgb(value: string): [number, number, number] {
    const match = value.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)/);
    if (!match) {
        throw new Error(`Tidak bisa membaca warna: ${value}`);
    }

    return [Number(match[1]), Number(match[2]), Number(match[3])];
}

test.describe('Issue #460: checkbox mode terang', () => {
    test.use({ viewport: { width: 1440, height: 900 }, colorScheme: 'light' });

    test('border checkbox kontras >= 3:1 terhadap latar', async ({ page }) => {
        await login(page);
        await page.goto('/budgets');
        await page.waitForLoadState('networkidle');

        const checkbox = page.locator('[data-slot="checkbox"]:visible').first();
        await expect(checkbox).toBeVisible();

        const colors = await checkbox.evaluate((el) => {
            const toRgb = (value: string): string => {
                const canvas = document.createElement('canvas');
                canvas.width = 1;
                canvas.height = 1;
                const ctx = canvas.getContext('2d');
                if (!ctx) {
                    return value;
                }
                ctx.fillStyle = value;
                ctx.fillRect(0, 0, 1, 1);
                const [r, g, b] = ctx.getImageData(0, 0, 1, 1).data;

                return `rgb(${r}, ${g}, ${b})`;
            };

            const bg = (node: Element | null): string => {
                let current: Element | null = node;
                while (current) {
                    const value = getComputedStyle(current).backgroundColor;
                    if (!/rgba\(0,\s*0,\s*0,\s*0\)|transparent/.test(value)) {
                        return value;
                    }
                    current = current.parentElement;
                }
                return 'rgb(255, 255, 255)';
            };

            return {
                border: toRgb(getComputedStyle(el).borderTopColor),
                bg: toRgb(bg(el.parentElement)),
            };
        });

        const ratio = contrastRatio(
            parseRgb(colors.border),
            parseRgb(colors.bg),
        );
        expect(ratio).toBeGreaterThanOrEqual(3);
    });
});

test.describe('Issue #460: petunjuk scroll kolom identitas di 390', () => {
    test.use({ viewport: { width: 390, height: 844 }, colorScheme: 'light' });

    // Issue #703: halaman CRUD dan laporan umur piutang kini memakai kartu di
    // ponsel, jadi mekanika tabel divalidasi pada laporan yang sengaja tetap
    // berupa tabel (`mobileLayout="table"`, yaitu Register Aset). Laporan tidak
    // punya kolom aksi, jadi maksud yang sama (bayangan tepi kolom sticky
    // yang mengikuti posisi scroll) diuji lewat kolom identitas sticky.
    // Butir 1 (#713): strip gradient diganti garis pemisah halus (::after
    // berlebar 1px + box-shadow blur). Isyarat tetap hanya muncul saat
    // tergeser, jadi yang diperiksa kini `boxShadow`, bukan `backgroundImage`.
    test('shadow kolom identitas ada di th dan td saat digeser, lalu hilang di awal', async ({
        page,
    }) => {
        await login(page);
        const listResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    '/api/reports/assets/register' &&
                response.request().method() === 'GET',
            { timeout: 15000 },
        );
        await page.goto('/reports/assets/register');
        await expectResponseOk(await listResponse);
        await page.waitForLoadState('networkidle');

        const identityHead = page
            .locator('th[data-sticky-column="identity"]')
            .first();
        const identityCell = page
            .locator('tbody tr td[data-sticky-column="identity"]')
            .first();
        await expect(identityHead).toBeVisible();
        await expect(identityCell).toBeVisible();

        const shadowOf = (locator: typeof identityCell) =>
            locator.evaluate((el) => {
                const style = getComputedStyle(el, '::after');
                return {
                    shadow: style.boxShadow,
                    width: parseFloat(style.width),
                };
            });

        const scrollerOf = () =>
            identityHead.evaluate((el) => {
                const scroller = el.closest('.overflow-x-auto');
                return scroller ? scroller.scrollLeft : -1;
            });

        expect(await scrollerOf()).toBe(0);
        expect((await shadowOf(identityHead)).shadow).toBe('none');
        expect((await shadowOf(identityCell)).shadow).toBe('none');

        await identityHead.evaluate((el) => {
            const scroller = el.closest('.overflow-x-auto');
            if (scroller) scroller.scrollLeft = scroller.scrollWidth;
        });

        await expect
            .poll(async () => (await shadowOf(identityHead)).shadow)
            .not.toBe('none');
        await expect
            .poll(async () => (await shadowOf(identityCell)).shadow)
            .not.toBe('none');
        expect((await shadowOf(identityHead)).width).toBeGreaterThanOrEqual(1);
        expect((await shadowOf(identityCell)).width).toBeGreaterThanOrEqual(1);

        await identityHead.evaluate((el) => {
            const scroller = el.closest('.overflow-x-auto');
            if (scroller) scroller.scrollLeft = 0;
        });

        await expect
            .poll(async () => (await shadowOf(identityHead)).shadow)
            .toBe('none');
        await expect
            .poll(async () => (await shadowOf(identityCell)).shadow)
            .toBe('none');
    });

    test('garis bawah sel identitas sejajar dengan baris', async ({ page }) => {
        await login(page);
        const listResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname ===
                    '/api/reports/assets/register' &&
                response.request().method() === 'GET',
            { timeout: 15000 },
        );
        await page.goto('/reports/assets/register');
        await expectResponseOk(await listResponse);
        await page.evaluate(() => document.fonts.ready);

        const row = page.locator('tbody tr').first();
        await expect(row).toBeVisible();

        await expect
            .poll(
                () =>
                    row.evaluate((tr) => {
                        const identity = tr.querySelector(
                            'td[data-sticky-column="identity"]',
                        );
                        // Kolom yang disembunyikan di ponsel tidak punya
                        // getClientRects, jadi patokannya sel terakhir yang
                        // tampak pada baris yang sama.
                        const cells = Array.from(
                            tr.querySelectorAll('td'),
                        ).filter((cell) => cell.getClientRects().length > 0);
                        const last = cells[cells.length - 1];
                        if (!identity || !last) {
                            throw new Error(
                                'Sel identitas atau sel terakhir tidak ditemukan',
                            );
                        }

                        return Math.abs(
                            identity.getBoundingClientRect().bottom -
                                last.getBoundingClientRect().bottom,
                        );
                    }),
                { timeout: 10000 },
            )
            .toBeLessThanOrEqual(1);
    });
});

test.describe('Issue #460: kontras mode gelap dan sidebar', () => {
    test.use({ viewport: { width: 1440, height: 900 }, colorScheme: 'dark' });

    test('badge netral memiliki kontras teks >= 4.5:1 di mode gelap', async ({
        page,
    }) => {
        await login(page);
        await page.goto('/employees');
        await page.waitForLoadState('networkidle');

        const badge = page.locator('[data-slot="badge"]:visible').first();
        await expect(badge).toBeVisible();

        const styles = await badge.evaluate((el) => {
            const toRgb = (value: string): string => {
                const canvas = document.createElement('canvas');
                canvas.width = 1;
                canvas.height = 1;
                const ctx = canvas.getContext('2d');
                if (!ctx) {
                    return value;
                }
                ctx.fillStyle = value;
                ctx.fillRect(0, 0, 1, 1);
                const [r, g, b] = ctx.getImageData(0, 0, 1, 1).data;

                return `rgb(${r}, ${g}, ${b})`;
            };

            const cs = getComputedStyle(el);
            let bg = cs.backgroundColor;
            let node: HTMLElement | null = el as HTMLElement;
            while (node && /rgba\(0,\s*0,\s*0,\s*0\)|transparent/.test(bg)) {
                node = node.parentElement;
                bg = node ? getComputedStyle(node).backgroundColor : bg;
            }

            return { fg: toRgb(cs.color), bg: toRgb(bg) };
        });

        const ratio = contrastRatio(parseRgb(styles.fg), parseRgb(styles.bg));
        expect(ratio).toBeGreaterThanOrEqual(4.5);
    });

    test('badge Disposed (destructive-soft) memiliki kontras teks >= 4.5:1 di mode gelap', async ({
        page,
    }) => {
        await login(page);
        await page.goto('/assets?status=disposed');
        await page.waitForLoadState('networkidle');

        const badge = page
            .locator('[data-slot="badge"]:visible', { hasText: 'Disposed' })
            .first();
        await expect(badge).toBeVisible();

        const styles = await badge.evaluate((el) => {
            const toRgb = (value: string): string => {
                const canvas = document.createElement('canvas');
                canvas.width = 1;
                canvas.height = 1;
                const ctx = canvas.getContext('2d');
                if (!ctx) {
                    return value;
                }
                ctx.fillStyle = value;
                ctx.fillRect(0, 0, 1, 1);
                const [r, g, b] = ctx.getImageData(0, 0, 1, 1).data;

                return `rgb(${r}, ${g}, ${b})`;
            };

            const cs = getComputedStyle(el);

            return { fg: toRgb(cs.color), bg: toRgb(cs.backgroundColor) };
        });

        const ratio = contrastRatio(parseRgb(styles.fg), parseRgb(styles.bg));
        expect(ratio).toBeGreaterThanOrEqual(4.5);
    });

    test('item terakhir sidebar terlihat utuh di atas footer setelah scroll', async ({
        page,
    }) => {
        await login(page);
        await page.goto('/bank-reconciliations');
        await page.waitForLoadState('networkidle');

        const content = page.locator('[data-slot="sidebar-content"]');
        const footer = page.locator('[data-slot="sidebar-footer"]');
        await expect(content).toBeVisible();
        await expect(footer).toBeVisible();

        await content.evaluate((el) => {
            el.scrollTop = el.scrollHeight;
        });

        const footerBox = await footer.boundingBox();
        const lastFooterItem = footer
            .locator('[data-slot="sidebar-menu-button"]')
            .last();
        const lastBox = await lastFooterItem.boundingBox();
        expect(footerBox).not.toBeNull();
        expect(lastBox).not.toBeNull();
        if (footerBox && lastBox) {
            expect(lastBox.y + lastBox.height).toBeLessThanOrEqual(
                footerBox.y + footerBox.height,
            );
            expect(lastBox.y).toBeGreaterThanOrEqual(footerBox.y);
        }
    });
});
