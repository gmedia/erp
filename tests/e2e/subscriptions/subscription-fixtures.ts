import { expect, type Page } from '@playwright/test';

/**
 * Fixture bersama E2E Langganan: token admin, produk/pelanggan/cabang dari API (tanpa nama statis),
 * serta pembuat paket & langganan dengan kode unik per pemanggilan. URL API memakai `ulid` (Rule 10).
 */

const TOKEN_KEY = 'api_token';

export interface PlanItem {
    id: number;
    ulid: string;
    code: string | null;
    name: string;
}

export interface SubscriptionItem {
    id: number;
    ulid: string;
    subscription_number: string;
    status: string;
    subscription_plan_id: number;
    unit_price: string | null;
    plan: { id: number; name: string } | null;
}

export interface Fixtures {
    token: string;
    productId: number;
    productName: string;
    customerId: number;
    customerName: string;
    branchId: number;
    branchName: string;
}

/** Tanggal lokal `YYYY-MM-DD` (bukan UTC): sama dengan default tanggal UI. */
export function localDateString(date: Date = new Date()): string {
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${date.getFullYear()}-${month}-${day}`;
}

export function bearer(token: string) {
    return { Accept: 'application/json', Authorization: `Bearer ${token}` };
}

export function uniqueSuffix(): string {
    return `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`.toUpperCase();
}

export async function adminToken(
    page: Page,
    path = '/subscriptions',
): Promise<string> {
    await page.goto(path);
    const token = await page.evaluate(
        (key) => localStorage.getItem(key),
        TOKEN_KEY,
    );
    expect(token, 'api_token admin harus ada di localStorage').toBeTruthy();
    return token as string;
}

async function firstRef(
    page: Page,
    headers: ReturnType<typeof bearer>,
    path: string,
): Promise<{ id: number }> {
    const response = await page.request.get(`${path}?per_page=1`, { headers });
    expect(response.ok(), await response.text()).toBeTruthy();
    const row = ((await response.json()) as { data: { id: number }[] }).data[0];
    expect(row, `${path} harus punya data seed`).toBeTruthy();
    return row;
}

export async function loadFixtures(
    page: Page,
    path = '/subscriptions',
): Promise<Fixtures> {
    const token = await adminToken(page, path);
    const headers = bearer(token);

    // Produk khusus per pemanggilan tanpa `ProductPrice`: resolver harga langganan memprioritaskan daftar harga
    // produk di atas `price` paket, sehingga produk seed (yang bisa berisi harga demo) membuat nominal tidak deterministik.
    const suffix = uniqueSuffix();
    const category = await firstRef(page, headers, '/api/product-categories');
    const unit = await firstRef(page, headers, '/api/units');
    const created = await page.request.post('/api/products', {
        headers,
        data: {
            code: `E2E-SUB-${suffix}`,
            name: `Produk Langganan E2E ${suffix}`,
            type: 'service',
            product_category_id: category.id,
            unit_id: unit.id,
            cost: '0',
            selling_price: '0',
            billing_model: 'subscription',
            status: 'active',
        },
    });
    expect(created.status(), await created.text()).toBe(201);
    const product = (
        (await created.json()) as {
            data: { id: number; name: string };
        }
    ).data;

    // Resource pelanggan tidak mengekspos cabang: telusuri cabang, pakai filter `branch_id` backend.
    const branches = await page.request.get('/api/branches?per_page=100', {
        headers,
    });
    expect(branches.ok()).toBeTruthy();
    const branchRows = (
        (await branches.json()) as { data: { id: number; name: string }[] }
    ).data;

    let branch: { id: number; name: string } | undefined;
    let customer: { id: number; name: string } | undefined;
    for (const candidate of branchRows) {
        const response = await page.request.get(
            `/api/customers?per_page=1&branch_id=${candidate.id}`,
            { headers },
        );
        expect(response.ok()).toBeTruthy();
        const found = (
            (await response.json()) as { data: { id: number; name: string }[] }
        ).data[0];
        if (found) {
            branch = candidate;
            customer = found;
            break;
        }
    }
    expect(customer, 'pelanggan ber-cabang harus ada').toBeTruthy();

    return {
        token,
        productId: product.id,
        productName: product.name,
        customerId: customer!.id,
        customerName: customer!.name,
        branchId: branch!.id,
        branchName: branch!.name,
    };
}

export async function createPlan(
    page: Page,
    fx: Fixtures,
    overrides: Partial<{ name: string; price: string; code: string }> = {},
): Promise<PlanItem> {
    const suffix = uniqueSuffix();
    const response = await page.request.post('/api/subscription-plans', {
        headers: bearer(fx.token),
        data: {
            product_id: fx.productId,
            name: overrides.name ?? `Paket E2E ${suffix}`,
            code: overrides.code ?? `E2E-${suffix}`,
            billing_interval: 'monthly',
            price: overrides.price ?? '100000.00',
            trial_days: 0,
            is_proratable: true,
            is_active: true,
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: PlanItem }).data;
}

export async function createSubscription(
    page: Page,
    fx: Fixtures,
    plan: PlanItem,
    startDate: string = localDateString(),
): Promise<SubscriptionItem> {
    const response = await page.request.post('/api/subscriptions', {
        headers: bearer(fx.token),
        data: {
            branch_id: fx.branchId,
            customer_id: fx.customerId,
            subscription_plan_id: plan.id,
            quantity: '1',
            start_date: startDate,
            status: 'draft',
        },
    });
    expect(response.status(), await response.text()).toBe(201);
    return ((await response.json()) as { data: SubscriptionItem }).data;
}
