import { expect, test, type Page } from '@playwright/test';

import { login } from '../helpers';

type CreatedLocations = {
    zoneCode: string;
    rackCode: string;
    binCode: string;
};

type DemoContext = {
    warehouseId: number;
    waveUlid: string;
    waveNumber: string;
};

async function loadDemoContext(page: Page): Promise<DemoContext> {
    return page.evaluate(async () => {
        const token = localStorage.getItem('api_token') ?? '';
        const activeCompany = localStorage.getItem('active_company_id');
        const headers: Record<string, string> = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            Authorization: `Bearer ${token}`,
        };

        if (activeCompany) {
            headers['X-Company-Id'] = activeCompany;
        }

        const warehouseResponse = await fetch('/api/warehouses?per_page=100', {
            headers,
        });
        const warehouses = await warehouseResponse.json();

        if (!warehouseResponse.ok || !Array.isArray(warehouses.data)) {
            throw new Error(
                `warehouses ${warehouseResponse.status}: ${JSON.stringify(warehouses).slice(0, 300)}`,
            );
        }

        const warehouse =
            warehouses.data.find(
                (row: { code: string | null }) => row.code === 'GD-BDG',
            ) ?? warehouses.data[0];

        if (!warehouse) {
            throw new Error(
                `warehouse context missing: ${JSON.stringify(warehouses).slice(0, 300)}`,
            );
        }

        const waveResponse = await fetch(
            '/api/warehouse-pick-waves?per_page=50',
            { headers },
        );
        const waves = await waveResponse.json();

        if (
            !waveResponse.ok ||
            !Array.isArray(waves.data) ||
            waves.data.length === 0
        ) {
            throw new Error(
                `waves ${waveResponse.status}: ${JSON.stringify(waves).slice(0, 300)}`,
            );
        }

        const wave =
            waves.data.find((row: { wave_number: string }) =>
                row.wave_number.endsWith('000101'),
            ) ?? waves.data[0];

        return {
            warehouseId: Number(warehouse.id),
            waveUlid: String(wave.ulid),
            waveNumber: String(wave.wave_number),
        };
    });
}

async function createLocations(
    page: Page,
    warehouseId: number,
    suffix: string,
): Promise<CreatedLocations> {
    return page.evaluate(
        async ({ warehouseId, suffix }) => {
            const token = localStorage.getItem('api_token') ?? '';
            const activeCompany = localStorage.getItem('active_company_id');
            const headers: Record<string, string> = {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                Authorization: `Bearer ${token}`,
            };

            if (activeCompany) {
                headers['X-Company-Id'] = activeCompany;
            }

            const zoneCode = `Z-E2E-${suffix}`;
            const rackCode = `R-E2E-${suffix}`;
            const binCode = `B-E2E-${suffix}`;

            const zoneResponse = await fetch('/api/warehouse-zones', {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    warehouse_id: warehouseId,
                    code: zoneCode,
                    name: `Zona Uji ${suffix}`,
                    zone_type: 'storage',
                    temperature_class: 'ambient',
                    is_active: true,
                }),
            });

            if (!zoneResponse.ok) {
                throw new Error(
                    `zone ${zoneResponse.status}: ${(await zoneResponse.text()).slice(0, 300)}`,
                );
            }

            const zone = await zoneResponse.json();

            const rackResponse = await fetch('/api/warehouse-racks', {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    warehouse_id: warehouseId,
                    warehouse_zone_id: zone.data.id,
                    code: rackCode,
                    name: `Rak Uji ${suffix}`,
                    aisle: 'E2E',
                    is_active: true,
                }),
            });

            if (!rackResponse.ok) {
                throw new Error(
                    `rack ${rackResponse.status}: ${(await rackResponse.text()).slice(0, 300)}`,
                );
            }

            const rack = await rackResponse.json();

            const binResponse = await fetch('/api/warehouse-bins', {
                method: 'POST',
                headers,
                body: JSON.stringify({
                    warehouse_id: warehouseId,
                    warehouse_zone_id: zone.data.id,
                    warehouse_rack_id: rack.data.id,
                    code: binCode,
                    barcode: `BC-${binCode}`,
                    bin_type: 'storage',
                    pick_sequence: 150,
                    max_units: '100.0000',
                    is_pickable: true,
                    is_putaway_allowed: true,
                    is_active: true,
                }),
            });

            if (!binResponse.ok) {
                throw new Error(
                    `bin ${binResponse.status}: ${(await binResponse.text()).slice(0, 300)}`,
                );
            }

            return { zoneCode, rackCode, binCode };
        },
        { warehouseId, suffix },
    );
}

async function searchTable(page: Page, term: string): Promise<void> {
    const search = page.getByPlaceholder(/^Search/).first();
    await search.fill(term);
    await search.press('Enter');
}

test.describe('WMS locations, waves, scanner, and bin occupancy', () => {
    test.beforeEach(async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await login(page, undefined, undefined, { requireDashboard: false });
    });

    test('mengelola zona/rak/bin dan menampilkannya di tab lokasi', async ({
        page,
    }) => {
        const context = await loadDemoContext(page);
        const suffix = String(Date.now()).slice(-6);
        const created = await createLocations(
            page,
            context.warehouseId,
            suffix,
        );

        // The page prefetches zones, racks, and bins on mount, so register all
        // response listeners before navigation instead of after clicking a tab.
        const zonesResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/warehouse-zones') &&
                response.request().method() === 'GET',
        );
        const racksResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/warehouse-racks') &&
                response.request().method() === 'GET',
        );
        const binsResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/warehouse-bins') &&
                response.request().method() === 'GET',
        );
        await page.goto('/wms/locations');
        await zonesResponse;
        await racksResponse;
        await binsResponse;

        await expect(
            page.getByRole('heading', { name: 'WMS Locations' }),
        ).toBeVisible();

        await page.getByRole('tab', { name: 'Zones' }).click();
        await searchTable(page, created.zoneCode);
        await expect(page.getByText(created.zoneCode).first()).toBeVisible();

        await page.getByRole('tab', { name: 'Racks' }).click();
        await searchTable(page, created.rackCode);
        await expect(page.getByText(created.rackCode).first()).toBeVisible();

        await page.getByRole('tab', { name: 'Bins' }).click();
        await searchTable(page, created.binCode);
        await expect(page.getByText(created.binCode).first()).toBeVisible();
    });

    test('menampilkan pick-list dan pemindai untuk wave demo', async ({
        page,
    }) => {
        const context = await loadDemoContext(page);

        await page.goto('/wms/pick-waves');
        await expect(
            page.getByRole('heading', { name: 'Pick Waves' }),
        ).toBeVisible();
        await expect(page.getByText(context.waveNumber).first()).toBeVisible();

        await page.goto(`/wms/pick-waves/${context.waveUlid}/pick-list`);
        await expect(
            page.getByRole('heading', { name: /Pick List/ }),
        ).toBeVisible();
        await expect(page.getByText(context.waveNumber).first()).toBeVisible();
        await expect(page.locator('table')).toBeVisible();

        await page.goto(`/wms/pick-waves/${context.waveUlid}/scan`);
        await expect(
            page.getByRole('heading', { name: context.waveNumber }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: 'Confirm Pick' }),
        ).toBeVisible();
        await expect(page.getByLabel('Scan bin barcode or code')).toBeVisible();
    });

    test('menampilkan ringkasan dan baris laporan okupansi bin', async ({
        page,
    }) => {
        const context = await loadDemoContext(page);
        const suffix = String(Date.now()).slice(-6);
        const created = await createLocations(
            page,
            context.warehouseId,
            suffix,
        );

        const reportResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/reports/wms-bin-occupancy') &&
                response.request().method() === 'GET',
        );
        await page.goto('/reports/wms-bin-occupancy');
        const response = await reportResponse;
        expect(response.ok()).toBeTruthy();

        await expect(
            page.getByRole('heading', { name: 'Bin Occupancy & Utilization' }),
        ).toBeVisible();
        await expect(page.getByText('Empty active bins')).toBeVisible();

        await searchTable(page, created.binCode);
        await expect(page.getByText(created.binCode).first()).toBeVisible();
        await expect(page.getByText('Empty').first()).toBeVisible();
    });
});
