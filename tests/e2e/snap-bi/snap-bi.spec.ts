import { expect, test, type Page } from '@playwright/test';
import { createHash, createHmac, generateKeyPairSync } from 'node:crypto';
import { expectResponseOk, openModule } from '../helpers';

/**
 * E2E SNAP BI (T7B2-PR3, #1622).
 *
 * Setiap test menyiapkan koneksi sendiri lewat UI dan memicu event webhook
 * bertanda tangan HMAC ke endpoint publik; tidak bergantung pada data demo.
 */

const RUN_ID = Date.now().toString(36);
const DESKTOP = { width: 1280, height: 800 };
const MOBILE = { width: 390, height: 844 };

const { privateKey, publicKey } = generateKeyPairSync('rsa', {
    modulusLength: 2048,
    publicKeyEncoding: { type: 'spki', format: 'pem' },
    privateKeyEncoding: { type: 'pkcs8', format: 'pem' },
});

let sequence = 0;

function pathOf(url: string): string {
    return new URL(url).pathname;
}

function uniqueName(prefix: string): string {
    sequence += 1;

    return `${prefix} ${RUN_ID} ${sequence}`;
}

async function forceEnglishLocale(page: Page): Promise<void> {
    await page.addInitScript(() => {
        localStorage.setItem('app_locale', 'en');
    });
}

async function apiGet<T>(page: Page, path: string): Promise<T> {
    const token = await page.evaluate(() => localStorage.getItem('api_token'));
    const response = await page.context().request.get(path, {
        headers: {
            Accept: 'application/json',
            Authorization: `Bearer ${token}`,
        },
    });
    const text = await response.text();

    expect(
        response.ok(),
        `GET ${path} -> ${response.status()} ${text}`,
    ).toBeTruthy();

    return JSON.parse(text) as T;
}

interface AccountOption {
    id: number;
    code: string;
    name: string;
}

async function getBankAccount(page: Page): Promise<AccountOption> {
    const payload = await apiGet<{ data: AccountOption[] }>(
        page,
        '/api/accounts?is_active=1&has_children=0&per_page=100',
    );
    const account = payload.data?.[0];

    expect(account, 'minimal satu akun bank aktif tersedia').toBeDefined();

    return account as AccountOption;
}

async function selectOption(
    page: Page,
    dialog: ReturnType<Page['getByRole']>,
    label: string,
    optionName: string,
): Promise<void> {
    await dialog.getByRole('combobox', { name: label }).click();
    await page.getByRole('option', { name: optionName, exact: true }).click();
}

interface CreatedConnection {
    ulid: string;
    name: string;
    has_client_secret: boolean;
    has_private_key: boolean;
    has_webhook_secret: boolean;
    has_bank_public_key: boolean;
}

async function createConnectionViaUi(
    page: Page,
    name: string,
    webhookSecret: string,
    accountLabel: string,
): Promise<CreatedConnection> {
    await page.getByTestId('add-button').click();
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();

    await dialog.getByTestId('snap-bi-name').fill(name);
    await selectOption(page, dialog, 'Bank Account', accountLabel);
    await dialog.getByTestId('snap-bi-base-url').fill('https://example.com');
    await dialog.getByTestId('snap-bi-account-no').fill('1234567890');
    await dialog.getByTestId('snap-bi-partner-id').fill('PARTNER-001');
    await dialog.getByTestId('snap-bi-client-id').fill(`client-${RUN_ID}`);
    await dialog.getByTestId('snap-bi-client-secret').fill(`secret-${RUN_ID}`);
    await dialog.getByTestId('snap-bi-private-key').fill(privateKey);
    await dialog.getByTestId('snap-bi-bank-public-key').fill(publicKey);
    await dialog.getByTestId('snap-bi-webhook-secret').fill(webhookSecret);

    const created = page.waitForResponse(
        (response) =>
            pathOf(response.url()) === '/api/snap-bi/connections' &&
            response.request().method() === 'POST',
    );
    await dialog.getByTestId('snap-bi-save').click();
    const response = await created;

    expect(response.status(), await response.text()).toBe(201);
    const body = (await response.json()) as { data: CreatedConnection };
    await expect(dialog).toBeHidden();

    return body.data;
}

function visibleRow(page: Page, name: string) {
    return page
        .locator('tbody tr:visible, [data-testid="mobile-card"]:visible')
        .filter({ hasText: name })
        .first();
}

async function openRowAction(
    page: Page,
    name: string,
    actionLabel: string,
): Promise<void> {
    const row = visibleRow(page, name);
    await expect(row).toBeVisible({ timeout: 15000 });
    await row.getByRole('button', { name: 'Actions' }).click();
    await page
        .getByRole('menuitem', { name: actionLabel, exact: true })
        .click();
}

async function openEditDialog(
    page: Page,
    name: string,
): Promise<ReturnType<Page['getByRole']>> {
    await openRowAction(page, name, 'Edit');
    const dialog = page.getByRole('dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.getByTestId('snap-bi-has-client-secret')).toContainText(
        'Client secret saved',
    );
    await expect(dialog.getByTestId('snap-bi-has-private-key')).toContainText(
        'Private key saved',
    );
    await expect(
        dialog.getByTestId('snap-bi-has-webhook-secret'),
    ).toContainText('Webhook secret saved');
    await expect(
        dialog.getByTestId('snap-bi-has-bank-public-key'),
    ).toContainText('Bank public key saved');
    await expect(dialog.getByTestId('snap-bi-client-secret')).toHaveValue('');
    await expect(dialog.getByTestId('snap-bi-private-key')).toHaveValue('');
    await expect(dialog.getByTestId('snap-bi-webhook-secret')).toHaveValue('');

    return dialog;
}

interface SignedWebhook {
    externalId: string;
    virtualAccountNo: string;
}

async function postSignedWebhook(
    page: Page,
    ulid: string,
    secret: string,
): Promise<SignedWebhook> {
    const suffix = `${Date.now()}${Math.floor(Math.random() * 100)}`.slice(-12);
    const virtualAccountNo = `8808${suffix.slice(-10)}`;
    const payload = {
        originalPartnerReferenceNo: `PI-E2E-${suffix}`,
        originalReferenceNo: `BANK-REF-${suffix}`,
        virtualAccountNo,
        virtualAccountName: 'PT Sinar Kencana Abadi',
        paymentRequestId: `PR-${suffix}`,
        trxDateTime: new Date().toISOString(),
        amount: { value: '1000000.00', currency: 'IDR' },
    };
    const rawBody = JSON.stringify(payload);
    const timestamp = new Date().toISOString();
    const externalId = `${Date.now()}${Math.floor(Math.random() * 1000)}`;
    const path = `/api/webhooks/snap-bi/${ulid}/va-payment`;
    const digest = createHash('sha256').update(rawBody).digest('hex');
    const stringToSign = `POST:${path}::${digest}:${timestamp}`;
    const signature = createHmac('sha512', secret)
        .update(stringToSign)
        .digest('base64');

    const response = await page.context().request.post(path, {
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-TIMESTAMP': timestamp,
            'X-EXTERNAL-ID': externalId,
            'X-SIGNATURE': signature,
        },
        data: rawBody,
    });
    const text = await response.text();

    expect(response.status(), text).toBe(200);
    expect((JSON.parse(text) as { responseCode?: string }).responseCode).toBe(
        '2005500',
    );

    return { externalId, virtualAccountNo };
}

async function expectNoHorizontalOverflow(page: Page): Promise<void> {
    const sizes = await page.evaluate(() => ({
        scroll: document.documentElement.scrollWidth,
        client: document.documentElement.clientWidth,
    }));

    expect(
        sizes.scroll,
        `scrollWidth ${sizes.scroll} > clientWidth ${sizes.client}`,
    ).toBeLessThanOrEqual(sizes.client);
}

function luminance(rgb: [number, number, number]): number {
    const [r, g, b] = rgb.map((channel) => {
        const value = channel / 255;

        return value <= 0.03928
            ? value / 12.92
            : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(
    a: [number, number, number],
    b: [number, number, number],
): number {
    const [la, lb] = [luminance(a), luminance(b)];

    return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05);
}

async function titleContrast(page: Page): Promise<number> {
    const colors = await page
        .getByRole('heading', { level: 1 })
        .first()
        .evaluate((element) => {
            const toRgb = (value: string): [number, number, number] => {
                const canvas = document.createElement('canvas');
                canvas.width = 1;
                canvas.height = 1;
                const context = canvas.getContext('2d');

                if (!context) {
                    return [0, 0, 0];
                }

                context.fillStyle = value;
                context.fillRect(0, 0, 1, 1);
                const [r, g, b] = context.getImageData(0, 0, 1, 1).data;

                return [r, g, b];
            };
            let node: Element | null = element;
            let background = 'rgb(255, 255, 255)';

            while (node) {
                const value = getComputedStyle(node).backgroundColor;

                if (!/rgba\(0,\s*0,\s*0,\s*0\)|transparent/.test(value)) {
                    background = value;
                    break;
                }

                node = node.parentElement;
            }

            return {
                text: toRgb(getComputedStyle(element).color),
                background: toRgb(background),
            };
        });

    return contrastRatio(colors.text, colors.background);
}

async function verifyEventsLog(
    page: Page,
    name: string,
    ulid: string,
    event: SignedWebhook,
): Promise<void> {
    const eventsResponse = page.waitForResponse(
        (response) =>
            pathOf(response.url()) ===
                `/api/snap-bi/connections/${ulid}/webhook-events` &&
            response.request().method() === 'GET',
    );
    await openRowAction(page, name, 'Webhook Events');
    await expectResponseOk(await eventsResponse);

    const sheet = page.getByTestId('snap-bi-events-sheet');
    await expect(sheet).toBeVisible();
    const eventRow = sheet
        .locator('[data-testid="snap-bi-event-row"]')
        .filter({ hasText: event.externalId })
        .first();
    await expect(eventRow).toBeVisible();
    await expect(eventRow).toHaveAttribute(
        'data-status',
        'processed_unmatched',
    );
    await expect(eventRow).toContainText(event.virtualAccountNo);
    await page.keyboard.press('Escape');
    await expect(sheet).toBeHidden();
}

test.describe('SNAP BI — desktop 1280x800', () => {
    test.use({ viewport: DESKTOP, colorScheme: 'light' });

    test.beforeEach(async ({ page }) => {
        await forceEnglishLocale(page);
    });

    test('creates and edits a connection, redacts secrets, and shows signed webhook events', async ({
        page,
    }) => {
        await openModule(page, '/snap-bi', '/api/snap-bi/connections');
        const account = await getBankAccount(page);
        const name = uniqueName('Desktop Bank');
        const updatedName = `${name} Updated`;
        const webhookSecret = `rahasia-webhook-${RUN_ID}`;

        const created = await createConnectionViaUi(
            page,
            name,
            webhookSecret,
            `${account.code} ${account.name}`.trim(),
        );

        expect(created.has_client_secret).toBe(true);
        expect(created.has_private_key).toBe(true);
        expect(created.has_webhook_secret).toBe(true);
        expect(created.has_bank_public_key).toBe(true);

        const listed = await apiGet<{ data: Array<Record<string, unknown>> }>(
            page,
            '/api/snap-bi/connections',
        );
        const serialized = JSON.stringify(listed);
        expect(serialized).not.toContain(webhookSecret);
        expect(serialized).not.toContain('PRIVATE KEY');
        expect(serialized).not.toContain('client_secret_encrypted');
        expect(serialized).not.toContain('private_key_pem_encrypted');

        const dialog = await openEditDialog(page, name);
        await dialog.getByTestId('snap-bi-name').fill(updatedName);
        const updated = page.waitForResponse(
            (response) =>
                pathOf(response.url()) ===
                    `/api/snap-bi/connections/${created.ulid}` &&
                response.request().method() === 'PUT',
        );
        await dialog.getByTestId('snap-bi-save').click();
        expect((await updated).status()).toBe(200);
        await expect(dialog).toBeHidden();
        await expect(visibleRow(page, updatedName)).toBeVisible({
            timeout: 15000,
        });

        const event = await postSignedWebhook(
            page,
            created.ulid,
            webhookSecret,
        );
        await verifyEventsLog(page, updatedName, created.ulid, event);

        const reconciliations = page.waitForResponse(
            (response) =>
                pathOf(response.url()) === '/api/bank-reconciliations' &&
                response.request().method() === 'GET',
        );
        await openRowAction(page, updatedName, 'Pull Statement');
        await expectResponseOk(await reconciliations);
        const pullDialog = page.getByRole('dialog');
        await expect(
            pullDialog.getByTestId('snap-bi-pull-dialog'),
        ).toBeVisible();
        await pullDialog.getByRole('button', { name: 'Cancel' }).click();
        await expect(pullDialog).toBeHidden();

        await expectNoHorizontalOverflow(page);
        expect(await titleContrast(page)).toBeGreaterThanOrEqual(4.5);

        await page.emulateMedia({ colorScheme: 'dark' });
        const reloaded = page.waitForResponse(
            (response) =>
                pathOf(response.url()) === '/api/snap-bi/connections' &&
                response.request().method() === 'GET',
        );
        await page.reload();
        await expectResponseOk(await reloaded);
        expect(
            await page.evaluate(() =>
                document.documentElement.classList.contains('dark'),
            ),
        ).toBe(true);
        expect(await titleContrast(page)).toBeGreaterThanOrEqual(4.5);
        await expect(visibleRow(page, updatedName)).toBeVisible();
    });
});

for (const scheme of ['light', 'dark'] as const) {
    test.describe(`SNAP BI — mobile 390x844 (${scheme})`, () => {
        test.use({ viewport: MOBILE, colorScheme: scheme });

        test.beforeEach(async ({ page }) => {
            await forceEnglishLocale(page);
        });

        test('creates, redacts secrets, shows webhook events, and has zero horizontal overflow', async ({
            page,
        }) => {
            await openModule(page, '/snap-bi', '/api/snap-bi/connections');
            expect(
                await page.evaluate(() =>
                    document.documentElement.classList.contains('dark'),
                ),
            ).toBe(scheme === 'dark');
            expect(await titleContrast(page)).toBeGreaterThanOrEqual(4.5);
            await expectNoHorizontalOverflow(page);

            const account = await getBankAccount(page);
            const name = uniqueName(`Mobile ${scheme} Bank`);
            const webhookSecret = `rahasia-mobile-${scheme}-${RUN_ID}`;
            const created = await createConnectionViaUi(
                page,
                name,
                webhookSecret,
                `${account.code} ${account.name}`.trim(),
            );
            await expect(visibleRow(page, name)).toBeVisible({
                timeout: 15000,
            });
            await expectNoHorizontalOverflow(page);

            const dialog = await openEditDialog(page, name);
            await expectNoHorizontalOverflow(page);
            await dialog.getByRole('button', { name: 'Cancel' }).click();
            await expect(dialog).toBeHidden();

            const event = await postSignedWebhook(
                page,
                created.ulid,
                webhookSecret,
            );
            await verifyEventsLog(page, name, created.ulid, event);
            await expectNoHorizontalOverflow(page);
        });
    });
}
