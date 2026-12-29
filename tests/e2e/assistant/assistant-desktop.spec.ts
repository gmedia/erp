import { expect, test, type Page, type Route } from '@playwright/test';
import { login } from '../helpers';

/**
 * E2E tampilan desktop /assistant (#2228): judul panjang tidak boleh mendorong
 * tombol hapus keluar panel, dan kolom isian harus terlihat tanpa menggulir.
 */

const LONG_TITLE =
    'Berapa total piutang pelanggan yang sudah lewat jatuh tempo bulan ini?';

const CONVERSATIONS = Array.from({ length: 20 }, (_, index) => ({
    id: index + 1,
    ulid: `01JDESKTOP000000000000${String(index).padStart(4, '0')}`,
    title: index % 2 === 0 ? `${LONG_TITLE} ${index + 1}` : `Stok ${index + 1}`,
    locale: 'id',
    page_context: null,
    last_message_at: '2026-12-20T09:00:00Z',
    content_purged_at: null,
    created_at: '2026-12-20T09:00:00Z',
}));

async function fulfillJson(route: Route, body: unknown): Promise<void> {
    await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify(body),
    });
}

async function mockAssistantApi(page: Page): Promise<void> {
    await page.route('**/api/assistant/status', (route) =>
        fulfillJson(route, {
            enabled: true,
            mode: 'llm',
            supports_tools: true,
            quota: {
                daily_budget_units: 10000,
                used_today: 100,
                remaining: 9900,
                exceeded: false,
                installation_used_today: 100,
                budget_warning: false,
                budget_utilization_percent: 1,
            },
            suggested_prompts: [],
        }),
    );
    await page.route('**/api/assistant/conversations**', async (route) => {
        if (route.request().method() !== 'GET') {
            await route.fallback();

            return;
        }

        const ulid = new URL(route.request().url()).pathname.split('/').pop();
        const conversation = CONVERSATIONS.find((item) => item.ulid === ulid);

        await fulfillJson(
            route,
            conversation
                ? { conversation, messages: [] }
                : { data: CONVERSATIONS },
        );
    });
}

for (const viewport of [
    { width: 1440, height: 900 },
    { width: 1024, height: 768 },
]) {
    test(`riwayat dan kolom isian muat di layar ${viewport.width}x${viewport.height}`, async ({
        page,
    }) => {
        await page.setViewportSize(viewport);
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
        await mockAssistantApi(page);
        await page.goto('/assistant');

        const list = page.getByTestId('assistant-conversation-list');
        const panel = page.locator('[data-slot="card"]').filter({ has: list });
        await expect(list.getByRole('listitem')).toHaveCount(
            CONVERSATIONS.length,
        );

        const panelBox = (await panel.boundingBox())!;
        const deleteBox = (await list
            .getByRole('listitem')
            .first()
            .getByRole('button', { name: 'Hapus' })
            .boundingBox())!;

        expect(
            deleteBox.x + deleteBox.width,
            'tombol hapus berada di dalam panel riwayat',
        ).toBeLessThanOrEqual(panelBox.x + panelBox.width);
        expect(
            panelBox.y + panelBox.height,
            'panel riwayat tidak melewati bawah layar',
        ).toBeLessThanOrEqual(viewport.height);

        await expect(page.getByRole('textbox')).toBeInViewport({ ratio: 1 });

        const lastRow = list.getByRole('listitem').last();
        await expect(lastRow).not.toBeInViewport();
        await lastRow.scrollIntoViewIfNeeded();
        await expect(lastRow).toBeInViewport();
        await expect(page.getByRole('textbox')).toBeInViewport({ ratio: 1 });

        const selected = list.getByRole('button', {
            name: `${LONG_TITLE} 1`,
            exact: false,
        });
        await selected.first().click();
        await expect(list.locator('[aria-current="true"]')).toHaveCount(1);
    });
}
