import { expect, test, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';

import { apiGet, authHeaders, sendJson } from '../business-flows/helpers';
import {
    DEFAULT_E2E_EMAIL,
    expectResponseOk,
    login,
    selectAsyncOption,
} from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * T6C-CRM-PR4 (#1455): UI kotak masuk omnichannel dan gating izin.
 *
 * Setiap test membuat kanal + percakapan unik sendiri; kanal dihapus di afterEach
 * (cascade menghapus percakapan/pesan) dan lead CRM dihapus lewat API.
 */

const RUN =
    `${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`.toLowerCase();
const VIEWER_EMAIL = 'omnichannel-inbox-viewer@example.com';
const FIXTURE_PASSWORD = 'password';

const createdChannelUlids = new Set<string>();
const createdLeadUlids = new Set<string>();
let adminToken: string | null = null;

function runTinker(php: string): void {
    const runner = resolveArtisanRunner();
    execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8' },
    );
}

function phpString(value: string): string {
    return `'${value.replaceAll('\\', '\\\\').replaceAll("'", "\\'")}'`;
}

function ensureViewerFixture(): void {
    const php = [
        `$perm = \\App\\Models\\Permission::where('name', 'omnichannel_inbox')->firstOrFail();`,
        `$hash = \\Illuminate\\Support\\Facades\\Hash::make('${FIXTURE_PASSWORD}');`,
        `$user = \\App\\Models\\User::updateOrCreate(['email' => '${VIEWER_EMAIL}'], [`,
        `    'name' => 'Omnichannel Viewer', 'password' => $hash, 'email_verified_at' => now(),`,
        `]);`,
        `$code = 'EMP-' . strtoupper(substr(md5('${VIEWER_EMAIL}'), 0, 8));`,
        `$emp = \\App\\Models\\Employee::updateOrCreate(['user_id' => $user->id], [`,
        `    'employee_id' => $code, 'name' => 'Omnichannel Viewer', 'email' => '${VIEWER_EMAIL}',`,
        `]);`,
        `$emp->permissions()->sync([$perm->id]);`,
    ].join('\n');

    runTinker(php);
}

async function cleanupCreated(page: Page): Promise<void> {
    let headers: Record<string, string>;
    try {
        if (adminToken) {
            headers = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                Authorization: `Bearer ${adminToken}`,
            };
        } else {
            headers = await authHeaders(page);
        }
    } catch {
        createdChannelUlids.clear();
        createdLeadUlids.clear();
        return;
    }

    for (const ulid of createdLeadUlids) {
        await page.request
            .delete(`/api/crm-leads/${ulid}`, { headers })
            .catch(() => undefined);
    }
    for (const ulid of createdChannelUlids) {
        await page.request
            .delete(`/api/omnichannel/channels/${ulid}`, { headers })
            .catch(() => undefined);
    }
    createdLeadUlids.clear();
    createdChannelUlids.clear();
}

async function createBranchId(page: Page): Promise<number> {
    const response = await apiGet<{
        data: Array<{ id: number; name: string }>;
    }>(page, '/api/branches?per_page=100');
    const branch =
        response.data.find((item) => item.name === 'Kantor Pusat') ??
        response.data[0];

    if (!branch) {
        throw new Error('At least one branch is required for omnichannel E2E');
    }

    return Number(branch.id);
}

type InboxFixture = {
    channelUlid: string;
    contactName: string;
    contactHandle: string;
    initialMessage: string;
    leadCompanyName: string;
    leadUlid: string;
};

async function createInboxFixture(
    page: Page,
    suffix: string,
): Promise<InboxFixture> {
    const branchId = await createBranchId(page);

    const channelResult = await sendJson(
        page,
        'POST',
        '/api/omnichannel/channels',
        {
            name: `Kanal Email ${suffix}`,
            channel_type: 'email',
            branch_id: branchId,
            config: {
                provider: 'smtp',
                from_address: `inbox.${suffix}@example.com`,
                from_name: 'Tim Penjualan',
                default_subject: 'Balasan Penawaran',
            },
            credentials: {
                smtp_host: 'smtp.example.com',
                smtp_username: `inbox.${suffix}@example.com`,
                smtp_password: 'rahasia-e2e',
                webhook_secret: 'rahasia-webhook-e2e',
            },
            is_active: true,
        },
    );
    expect(channelResult.status, JSON.stringify(channelResult.json)).toBe(201);
    const channelUlid = String(
        (channelResult.json.data as { ulid: string }).ulid,
    );
    createdChannelUlids.add(channelUlid);

    const leadCompanyName = `PT Mitra Inbox ${suffix}`;
    const leadResult = await sendJson(page, 'POST', '/api/crm-leads', {
        branch_id: branchId,
        source: 'website',
        company_name: leadCompanyName,
        contact_name: `Nadia ${suffix}`,
        email: `nadia.${suffix}@example.com`,
        estimated_value: '7500000',
        currency: 'IDR',
    });
    expect(leadResult.status, JSON.stringify(leadResult.json)).toBe(201);
    const leadUlid = String((leadResult.json.data as { ulid: string }).ulid);
    createdLeadUlids.add(leadUlid);

    const contactName = `Budi Santoso ${suffix}`;
    const contactHandle = `budi.${suffix}@example.com`;
    const initialMessage = `Halo, mohon penawaran untuk pengiriman ${suffix}.`;

    runTinker(
        [
            `$channel = \\App\\Models\\OmnichannelChannel::where('ulid', ${phpString(channelUlid)})->firstOrFail();`,
            `$conv = \\App\\Models\\OmnichannelConversation::create([`,
            `    'company_id' => $channel->company_id,`,
            `    'branch_id' => $channel->branch_id,`,
            `    'omnichannel_channel_id' => $channel->id,`,
            `    'contact_name' => ${phpString(contactName)},`,
            `    'contact_handle' => ${phpString(contactHandle)},`,
            `    'status' => 'open',`,
            `    'unread_count' => 2,`,
            `    'last_message_at' => now(),`,
            `]);`,
            `\\App\\Models\\OmnichannelMessage::create([`,
            `    'omnichannel_conversation_id' => $conv->id,`,
            `    'direction' => 'inbound',`,
            `    'sender_name' => ${phpString(contactName)},`,
            `    'sender_handle' => ${phpString(contactHandle)},`,
            `    'body' => ${phpString(initialMessage)},`,
            `    'external_message_id' => ${phpString(`e2e-in-${suffix}`)},`,
            `    'sent_at' => now()->subMinutes(5),`,
            `]);`,
        ].join('\n'),
    );

    return {
        channelUlid,
        contactName,
        contactHandle,
        initialMessage,
        leadCompanyName,
        leadUlid,
    };
}

async function loginWithLocale(
    page: Page,
    email = DEFAULT_E2E_EMAIL,
    password = 'password',
): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, email, password, { requireDashboard: false });
}

async function captureAdminToken(page: Page): Promise<void> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    if (token) {
        adminToken = token;
    }
}

test.beforeEach(() => {
    createdChannelUlids.clear();
    createdLeadUlids.clear();
    adminToken = null;
});

test.afterEach(async ({ page }) => {
    await cleanupCreated(page);
});

test.describe('Omnichannel Inbox', () => {
    test('melihat daftar, membuka utas, membalas, mengubah status, dan menautkan prospek', async ({
        page,
    }) => {
        const suffix = `${RUN}${Math.floor(Math.random() * 1000)}`;
        await loginWithLocale(page);
        await captureAdminToken(page);
        const fixture = await createInboxFixture(page, suffix);

        const listResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/conversations') &&
                !response.url().includes('/messages') &&
                response.request().method() === 'GET',
        );
        await page.goto('/crm/inbox');
        await expectResponseOk(await listResponse);

        await expect(
            page.getByRole('heading', { name: 'Kotak Masuk Omnichannel' }),
        ).toBeVisible();
        await expect(page.getByText(fixture.contactName).first()).toBeVisible();

        const conversationButton = page
            .getByRole('button')
            .filter({ hasText: fixture.contactName })
            .first();
        const messagesResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/messages') &&
                response.request().method() === 'GET',
        );
        await conversationButton.click();
        await expectResponseOk(await messagesResponse);

        await expect(
            page.getByText(fixture.initialMessage, { exact: true }),
        ).toBeVisible();

        const replyBody = `Terima kasih, penawaran kami kirimkan ${suffix}.`;
        await page.getByPlaceholder('Tulis balasan...').fill(replyBody);
        const sendResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/messages') &&
                response.request().method() === 'POST',
        );
        await page.getByRole('button', { name: 'Kirim Balasan' }).click();
        const sent = await sendResponse;
        await expectResponseOk(sent);
        expect(sent.status()).toBe(201);
        await expect(page.getByText('Balasan terkirim.')).toBeVisible();
        await expect(page.getByText(replyBody, { exact: true })).toBeVisible();

        const statusResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/conversations/') &&
                response.request().method() === 'PATCH',
        );
        await page.locator('#omnichannel-status').click();
        await page.getByRole('option', { name: 'Menunggu' }).click();
        await expectResponseOk(await statusResponse);
        await expect(page.getByText('Percakapan diperbarui.')).toBeVisible();

        await page.getByRole('button', { name: 'Tautkan Data CRM' }).click();
        const dialog = page.getByRole('dialog', {
            name: 'Tautkan Data CRM',
        });
        await expect(dialog).toBeVisible();

        await selectAsyncOption(
            page,
            dialog.getByRole('combobox', { name: 'Prospek' }),
            fixture.leadCompanyName,
        );

        const linkResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/conversations/') &&
                response.request().method() === 'PATCH',
        );
        await dialog.getByRole('button', { name: 'Simpan Tautan' }).click();
        await expectResponseOk(await linkResponse);
        await expect(
            page.getByText('Tautan percakapan diperbarui.'),
        ).toBeVisible();
        await expect(dialog).toBeHidden();
        await expect(
            page.getByText(fixture.leadCompanyName, { exact: false }).first(),
        ).toBeVisible();
    });

    test('pengguna lihat-saja tidak melihat aksi balas, ubah, tautkan, atau kelola kanal', async ({
        page,
    }) => {
        const suffix = `${RUN}v${Math.floor(Math.random() * 1000)}`;
        ensureViewerFixture();
        await loginWithLocale(page);
        await captureAdminToken(page);
        const fixture = await createInboxFixture(page, suffix);
        await page.context().clearCookies();

        await loginWithLocale(page, VIEWER_EMAIL, FIXTURE_PASSWORD);
        const listResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/conversations') &&
                !response.url().includes('/messages') &&
                response.request().method() === 'GET',
        );
        await page.goto('/crm/inbox');
        await expectResponseOk(await listResponse);

        const conversationButton = page
            .getByRole('button')
            .filter({ hasText: fixture.contactName })
            .first();
        const messagesResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/messages') &&
                response.request().method() === 'GET',
        );
        await conversationButton.click();
        await expectResponseOk(await messagesResponse);

        await expect(
            page.getByText(fixture.initialMessage, { exact: true }),
        ).toBeVisible();
        await expect(page.getByPlaceholder('Tulis balasan...')).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Kirim Balasan' }),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: 'Tautkan Data CRM' }),
        ).toHaveCount(0);
        await expect(page.locator('#omnichannel-status')).toHaveCount(0);

        const channelsResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/omnichannel/channels') &&
                response.request().method() === 'GET',
        );
        await page.goto('/settings/omnichannel-channels');
        await expectResponseOk(await channelsResponse);
        await expect(
            page.getByRole('heading', { name: 'Kanal Omnichannel' }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Tambah Kanal' }),
        ).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Aksi' })).toHaveCount(0);
    });
});
