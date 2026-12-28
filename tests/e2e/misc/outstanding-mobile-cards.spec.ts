import { expect, test } from '@playwright/test';
import { login } from '../helpers';

const MOBILE_VIEWPORT = { width: 390, height: 844 };

type CardCase = {
    name: string;
    route: string;
    apiPath: string;
    title: string;
    subtitle: string;
    badgeLabel: string;
    detailLabel: string;
    body: () => Record<string, unknown>;
};

function paginatedMeta(path: string) {
    return {
        links: { first: null, last: null, prev: null, next: null },
        meta: {
            current_page: 1,
            from: 1,
            last_page: 1,
            links: [],
            path,
            per_page: 15,
            to: 2,
            total: 2,
        },
    };
}

const CARD_CASES: CardCase[] = [
    {
        name: 'Piutang Belum Lunas',
        route: '/reports/ar-outstanding',
        apiPath: '/api/reports/ar-outstanding',
        title: 'INV-E2E-OUT-0001',
        subtitle: 'PT Pelanggan Uji Kartu',
        badgeLabel: 'Jatuh Tempo',
        detailLabel: 'Hari Lewat Jatuh Tempo',
        body: () => {
            const row = (idx: number, inv: string, days: number) => ({
                customer_invoice: {
                    id: idx,
                    invoice_number: inv,
                    invoice_date: '2026-07-01',
                    due_date: '2026-07-20',
                    status: 'overdue',
                },
                customer: { id: idx, name: 'PT Pelanggan Uji Kartu' },
                branch: { id: 1, name: 'Kantor Pusat' },
                amounts: {
                    grand_total: '12500000.00',
                    amount_received: '2500000.00',
                    credit_note_amount: '0.00',
                    down_payment_applied: '0.00',
                    amount_due: '10000000.00',
                },
                days_overdue: days,
            });
            return {
                data: [
                    row(1, 'INV-E2E-OUT-0001', 124),
                    row(2, 'INV-E2E-OUT-0002', 86),
                ],
                ...paginatedMeta('/api/reports/ar-outstanding'),
                summary: {
                    as_of_date: '2026-12-28',
                    totals: {
                        grand_total: '25000000.00',
                        amount_received: '5000000.00',
                        credit_note_amount: '0.00',
                        down_payment_applied: '0.00',
                        amount_due: '20000000.00',
                    },
                },
            };
        },
    },
    {
        name: 'Utang Belum Lunas',
        route: '/reports/ap-outstanding',
        apiPath: '/api/reports/ap-outstanding',
        title: 'BILL-E2E-OUT-0001',
        subtitle: 'PT Pemasok Uji Kartu',
        badgeLabel: 'Jatuh Tempo',
        detailLabel: 'Tanggal Jatuh Tempo',
        body: () => {
            const row = (idx: number, num: string, days: number) => ({
                id: idx,
                bill: {
                    number: num,
                    bill_date: '2026-07-01',
                    due_date: '2026-08-24',
                    status: 'overdue',
                    currency: 'IDR',
                },
                supplier: { id: idx, name: 'PT Pemasok Uji Kartu' },
                branch: { id: 1, name: 'Kantor Pusat' },
                amounts: {
                    grand_total: '10000000.00',
                    amount_paid: '0.00',
                    amount_due: '10000000.00',
                },
                days_overdue: days,
            });
            return {
                data: [
                    row(1, 'BILL-E2E-OUT-0001', 126),
                    row(2, 'BILL-E2E-OUT-0002', 106),
                ],
                ...paginatedMeta('/api/reports/ap-outstanding'),
                summary: {
                    as_of_date: '2026-12-28',
                    totals: {
                        grand_total: '20000000.00',
                        amount_paid: '0.00',
                        amount_due: '20000000.00',
                    },
                },
            };
        },
    },
    {
        name: 'Mutasi Pelanggan',
        route: '/reports/customer-statement',
        apiPath: '/api/reports/customer-statement',
        title: 'INV-E2E-MUT-0001',
        subtitle: 'PT Pelanggan Uji Kartu',
        badgeLabel: 'Terkirim',
        detailLabel: 'Saldo Berjalan',
        body: () => {
            const row = (idx: number, inv: string, bal: string) => ({
                customer_invoice: {
                    id: idx,
                    invoice_number: inv,
                    invoice_date: '2026-12-03',
                    due_date: '2026-12-25',
                    status: 'sent',
                },
                customer: { id: idx, name: 'PT Pelanggan Uji Kartu' },
                branch: { id: 1, name: 'Kantor Pusat' },
                amounts: {
                    grand_total: '10000000.00',
                    amount_received: '0.00',
                    credit_note_amount: '0.00',
                    down_payment_applied: '0.00',
                    amount_due: '10000000.00',
                },
                running_balance: bal,
            });
            return {
                data: [
                    row(1, 'INV-E2E-MUT-0001', '38750000.00'),
                    row(2, 'INV-E2E-MUT-0002', '28750000.00'),
                ],
                ...paginatedMeta('/api/reports/customer-statement'),
            };
        },
    },
];

test.describe('Kartu laporan outstanding dan mutasi di mobile 390px locale id', () => {
    test.use({ viewport: MOBILE_VIEWPORT, hasTouch: true });

    test.beforeEach(async ({ page }) => {
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    for (const item of CARD_CASES) {
        test(`${item.name}: kartu lengkap tanpa tabel lebar dan tanpa overflow`, async ({
            page,
        }) => {
            await page.route(
                (url) => url.pathname.replace(/\/+$/, '') === item.apiPath,
                async (route) => {
                    await route.fulfill({
                        status: 200,
                        contentType: 'application/json',
                        body: JSON.stringify(item.body()),
                    });
                },
            );

            await page.goto(item.route);
            await expect(page.getByTestId('mobile-card-list')).toBeVisible();
            await expect(page.getByTestId('mobile-card')).toHaveCount(2);

            const firstCard = page.getByTestId('mobile-card').first();
            await expect(
                firstCard.getByTestId('mobile-card-title'),
            ).toContainText(item.title);
            await expect(
                firstCard.getByTestId('mobile-card-subtitle'),
            ).toContainText(item.subtitle);
            await expect(
                firstCard.locator('[data-slot="badge"]').first(),
            ).toContainText(item.badgeLabel);
            await expect(
                firstCard.getByTestId('mobile-card-amount'),
            ).toContainText('10.000.000');
            await expect(
                firstCard.locator('dt', { hasText: item.detailLabel }).first(),
            ).toBeVisible();
            await expect(page.locator('table:visible')).toHaveCount(0);

            const overflow = await page.evaluate(() => ({
                scroll: document.documentElement.scrollWidth,
                client: document.documentElement.clientWidth,
            }));
            expect(overflow.scroll).toBeLessThanOrEqual(overflow.client);
        });
    }
});
