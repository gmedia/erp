import { expect, test } from '@playwright/test';

test('pelepasan tanpa hasil penjualan tidak menampilkan akun penerimaan dan tersimpan', async ({
    page,
}) => {
    await page.goto('/asset-movements');
    await page.getByRole('button', { name: /Add/i }).click();

    const dialog = page.getByRole('dialog', { name: /movement/i });
    await expect(dialog).toBeVisible();

    await dialog.getByRole('combobox', { name: 'Asset' }).click();
    const picker = page
        .getByRole('dialog')
        .filter({ has: page.getByPlaceholder('Search...') });
    await expect(picker).toBeVisible({ timeout: 10000 });
    await picker.getByRole('button').nth(0).click();

    await dialog.getByRole('combobox', { name: 'Movement Type' }).click();
    await page
        .getByRole('option', { name: /^Dispose/i })
        .first()
        .click();

    await expect(dialog.locator('input[name="sale_amount"]')).toBeVisible();
    await expect(dialog.locator('input[name="sale_amount"]')).toHaveValue('');
    await expect(
        dialog.getByRole('combobox', { name: /Receipt Account/i }),
    ).toHaveCount(0);

    const disposeResponse = page.waitForResponse(
        (response) =>
            response.url().includes('/api/asset-movements') &&
            response.request().method() === 'POST',
    );
    await dialog.getByRole('button', { name: /Record Movement/i }).click();
    expect((await disposeResponse).status()).toBeLessThan(400);
});

test('profil aset disposed tanpa jurnal menampilkan teks tanpa jurnal dan tanpa tautan', async ({
    page,
}) => {
    await page.goto('/assets');
    const adminToken = await page.evaluate(() =>
        localStorage.getItem('api_token'),
    );
    expect(adminToken, 'api_token harus ada di localStorage').toBeTruthy();

    const listResponse = await page.request.get(
        '/api/assets?search=FA-000007',
        {
            headers: {
                Accept: 'application/json',
                Authorization: `Bearer ${adminToken}`,
            },
        },
    );
    expect(listResponse.status()).toBeLessThan(400);
    const list = (await listResponse.json()) as {
        data: { ulid: string; asset_code: string }[];
    };
    const asset = list.data.find((a) => a.asset_code === 'FA-000007');
    expect(asset, 'aset FA-000007 hasil seed harus ada').toBeTruthy();

    const profileResponse = page.waitForResponse(
        (response) =>
            response.url().includes(`/api/assets/${asset!.ulid}/profile`) &&
            response.request().method() === 'GET',
    );
    await page.goto(`/assets/${asset!.ulid}`);
    expect((await profileResponse).status()).toBeLessThan(400);

    await page.getByRole('tab', { name: /Movements/ }).click();
    await expect(page.getByText('No sale proceeds').first()).toBeVisible();
    await expect(page.getByTestId('disposal-no-journal').first()).toHaveText(
        /no journal/i,
    );
    await expect(page.getByTestId('disposal-journal-link')).toHaveCount(0);
});

test('tautan jurnal pelepasan di profil aset menyaring daftar jurnal ke jurnal itu', async ({
    page,
}) => {
    await page.goto('/assets');
    const adminToken = await page.evaluate(() =>
        localStorage.getItem('api_token'),
    );
    expect(adminToken, 'api_token harus ada di localStorage').toBeTruthy();

    const headers = {
        Accept: 'application/json',
        Authorization: `Bearer ${adminToken}`,
    };

    // Test ini menyiapkan datanya sendiri. Seed demo sengaja tidak membuat
    // jurnal DISP- untuk aset yang dilepas sebelum fiscal year terbuka
    // (invariant #442), sehingga test tidak boleh bergantung pada test lain
    // yang membuat jurnal pelepasan. Buat aset lalu lepas lewat API.
    const sampleResponse = await page.request.get('/api/assets?per_page=1', {
        headers,
    });
    expect(sampleResponse.status()).toBeLessThan(400);
    const sample = (await sampleResponse.json()) as {
        data: { asset_category_id: number; branch_id: number }[];
    };
    const template = sample.data[0];
    expect(
        template,
        'aset contoh untuk kategori/cabang harus ada',
    ).toBeTruthy();

    const assetCode = `E2E-DISP-${Date.now()}-${Math.random()
        .toString(36)
        .slice(2, 8)}`;

    const createResponse = await page.request.post('/api/assets', {
        headers,
        data: {
            asset_code: assetCode,
            name: 'Aset Uji Tautan Jurnal',
            asset_category_id: template.asset_category_id,
            branch_id: template.branch_id,
            purchase_date: new Date().toISOString().slice(0, 10),
            purchase_cost: 1500000,
            currency: 'IDR',
            status: 'active',
            depreciation_method: 'straight_line',
            useful_life_months: 12,
            salvage_value: 0,
        },
    });
    expect(createResponse.status()).toBeLessThan(400);
    const created = (await createResponse.json()) as {
        data: { id: number; ulid: string; asset_code: string };
    };
    expect(created.data.asset_code).toBe(assetCode);

    const disposeResponse = await page.request.post('/api/asset-movements', {
        headers,
        data: {
            asset_id: created.data.id,
            movement_type: 'dispose',
            moved_at: new Date().toISOString().slice(0, 10),
            notes: 'Pelepasan untuk uji tautan jurnal',
        },
    });
    expect(disposeResponse.status()).toBeLessThan(400);

    const journalsResponse = await page.request.get(
        `/api/journal-entries?search=${encodeURIComponent(
            `DISP-${assetCode}`,
        )}&per_page=5`,
        { headers },
    );
    expect(journalsResponse.status()).toBeLessThan(400);
    const journals = (await journalsResponse.json()) as {
        data: { entry_number: string; reference: string }[];
    };
    const disposalJournal = journals.data.find(
        (j) => j.reference === `DISP-${assetCode}`,
    );
    expect(
        disposalJournal,
        'jurnal DISP- untuk aset yang dilepas harus ada',
    ).toBeTruthy();

    const profileResponse = page.waitForResponse(
        (response) =>
            response
                .url()
                .includes(`/api/assets/${created.data.ulid}/profile`) &&
            response.request().method() === 'GET',
    );
    await page.goto(`/assets/${created.data.ulid}`);
    expect((await profileResponse).status()).toBeLessThan(400);

    await page.getByRole('tab', { name: /Movements/ }).click();
    const link = page.getByTestId('disposal-journal-link').first();
    await expect(link).toHaveAttribute(
        'href',
        `/journal-entries?search=${encodeURIComponent(disposalJournal!.entry_number)}`,
    );

    await link.click();
    await expect(page).toHaveURL(
        new RegExp(
            `/journal-entries\\?search=${encodeURIComponent(disposalJournal!.entry_number)}`,
        ),
    );
    await expect(
        page
            .getByRole('searchbox')
            .or(page.getByPlaceholder(/Search/i))
            .first(),
    ).toHaveValue(disposalJournal!.entry_number);
});
