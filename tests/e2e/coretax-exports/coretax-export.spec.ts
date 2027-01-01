import { expect, Locator, Page, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { apiGet, sendJson } from '../business-flows/helpers';
import { login } from '../helpers';
import { resolveArtisanRunner } from '../php-runner';

/**
 * Ekspor Coretax (T1A-PR8, #986) dan gerbang U6. Setiap test memakai template seed yang
 * BELUM disetujui U6 (`consultant_approved_at = null`), dengan satu template per test
 * approval, sehingga test tidak bergantung pada urutan atau data test lain.
 *
 * Catatan: persetujuan U6 bersifat permanen di DB testing. Itu sebabnya test approval hanya
 * memakai template `CTX-BUPOT-PPH-CSV-2026` dan tidak ada test lain yang memerlukannya
 * dalam keadaan belum disetujui.
 */

const TEMPLATE_GATED = 'CTX-VAT-IN-CSV-2026';
const TEMPLATE_APPROVE = 'CTX-BUPOT-PPH-CSV-2026';
const CURRENT_YEAR = new Date().getFullYear();
const VALIDATION_XML_BATCH = 'CTX-209901-E2EXML01';
const VALIDATION_CSV_BATCH = 'CTX-209902-E2ECSV01';
const VALIDATION_QUEUED_BATCH = 'CTX-209903-E2EQUE01';
const VALIDATION_DIGUNGGUNG_XML_BATCH = 'CTX-209904-E2EDIG01';
const VALIDATION_DIGUNGGUNG_CSV_BATCH = 'CTX-209905-E2EDIC01';
const VALIDATION_DIGUNGGUNG_XML = `<?xml version="1.0" encoding="utf-8"?>
<RetailInvoiceBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="schema.xsd">
    <TIN>0961234567012000</TIN>
    <TaxPeriodMonth>4</TaxPeriodMonth>
    <TaxPeriodYear>2099</TaxPeriodYear>
    <ListOfRetailInvoice>
        <RetailInvoice>
            <TrxCode>Normal</TrxCode>
            <BuyerName>-</BuyerName>
            <BuyerIdOpt>NIK</BuyerIdOpt>
            <BuyerIdNumber>0000000000000000</BuyerIdNumber>
            <GoodServiceOpt>A</GoodServiceOpt>
            <SerialNo>POS-2099-0001</SerialNo>
            <TransactionDate>2099-04-15</TransactionDate>
            <TaxBaseSellingPrice>1000000</TaxBaseSellingPrice>
            <OtherTaxBaseSellingPrice>916667</OtherTaxBaseSellingPrice>
            <VAT>110000</VAT>
            <STLG>0</STLG>
            <Info/>
        </RetailInvoice>
    </ListOfRetailInvoice>
</RetailInvoiceBulk>`;
const VALIDATION_XML = `<?xml version="1.0" encoding="UTF-8"?>
<TaxInvoiceBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="TaxInvoice.xsd">
    <TIN>0961234567012000</TIN>
    <ListOfTaxInvoice>
        <TaxInvoice>
            <TaxInvoiceDate>2099-01-15</TaxInvoiceDate>
            <TaxInvoiceOpt>Normal</TaxInvoiceOpt>
            <TrxCode>04</TrxCode>
            <AddInfo/>
            <CustomDoc/>
            <CustomDocMonthYear/>
            <RefDesc>INV-2099-0001</RefDesc>
            <FacilityStamp/>
            <SellerIDTKU>0961234567012000000000</SellerIDTKU>
            <BuyerTin>0123456789012345</BuyerTin>
            <BuyerDocument>TIN</BuyerDocument>
            <BuyerCountry>IDN</BuyerCountry>
            <BuyerDocumentNumber/>
            <BuyerName>PT Mitra Usaha Sejahtera</BuyerName>
            <BuyerAdress>Jl. Merdeka No. 1, Jakarta</BuyerAdress>
            <BuyerEmail/>
            <BuyerIDTKU>0123456789012345000000</BuyerIDTKU>
            <ListOfGoodService>
                <GoodService>
                    <Opt>A</Opt>
                    <Code>000000</Code>
                    <Name>Meja Kerja</Name>
                    <Unit>UM.0018</Unit>
                    <Price>10000000</Price>
                    <Qty>1</Qty>
                    <TotalDiscount>0</TotalDiscount>
                    <TaxBase>10000000</TaxBase>
                    <OtherTaxBase>9166666.67</OtherTaxBase>
                    <VATRate>12</VATRate>
                    <VAT>1100000</VAT>
                    <STLGRate>0</STLGRate>
                    <STLG>0</STLG>
                </GoodService>
            </ListOfGoodService>
        </TaxInvoice>
    </ListOfTaxInvoice>
</TaxInvoiceBulk>`;

interface ValidationFixture {
    xmlUlid: string;
    xmlBatchNumber: string;
    csvBatchNumber: string;
    queuedBatchNumber: string;
    digunggungXmlUlid: string;
    digunggungXmlBatchNumber: string;
    digunggungCsvBatchNumber: string;
}

function runTinker(php: string): string {
    const runner = resolveArtisanRunner();

    return execFileSync(
        runner.command,
        [...runner.baseArgs, 'tinker', `--execute=${php}`],
        { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 },
    );
}

function parseLastJsonLine<T>(output: string): T {
    const line = output
        .split('\n')
        .map((entry) => entry.trim())
        .filter((entry) => entry.startsWith('{'))
        .pop();

    if (!line) {
        throw new Error(
            `Tinker fixture did not print JSON. Output: ${output.slice(0, 500)}`,
        );
    }

    return JSON.parse(line) as T;
}

function createValidationFixture(): ValidationFixture {
    const xmlBase64 = Buffer.from(VALIDATION_XML, 'utf8').toString('base64');
    const csvBase64 = Buffer.from('Nomor Faktur,DPP,PPN\n', 'utf8').toString(
        'base64',
    );
    const digunggungXmlBase64 = Buffer.from(
        VALIDATION_DIGUNGGUNG_XML,
        'utf8',
    ).toString('base64');
    const digunggungCsvBase64 = Buffer.from(
        'Kode Aturan Pajak,DPP Bruto,PPN Bruto,DPP Netto,PPN Netto\n',
        'utf8',
    ).toString('base64');
    const php = [
        `$branch = \\App\\Models\\Branch::query()->orderBy('id')->firstOrFail();`,
        `$xmlTemplate = \\App\\Models\\CoretaxExportTemplate::query()->where('export_type', 'vat_output_xml')->orderBy('id')->firstOrFail();`,
        `$csvTemplate = \\App\\Models\\CoretaxExportTemplate::query()->where('export_type', 'vat_input_csv')->orderBy('id')->firstOrFail();`,
        `$digunggungXmlTemplate = \\App\\Models\\CoretaxExportTemplate::query()->where('export_type', 'vat_digunggung_xml')->orderBy('id')->firstOrFail();`,
        `$digunggungCsvTemplate = \\App\\Models\\CoretaxExportTemplate::query()->where('export_type', 'vat_digunggung_csv')->orderBy('id')->firstOrFail();`,
        `$disk = \\App\\Support\\ExportStorage::privateDiskName();`,
        `$upsert = function (string $batchNumber, int $month, string $status, $template, ?string $content, string $extension) use ($branch, $disk) {`,
        `    $batch = \\App\\Models\\CoretaxExportBatch::query()->updateOrCreate(`,
        `        ['batch_number' => $batchNumber],`,
        `        [`,
        `            'branch_id' => $branch->id,`,
        `            'company_id' => $branch->company_id,`,
        `            'export_type' => $template->export_type,`,
        `            'coretax_export_template_id' => $template->id,`,
        `            'schema_version' => $template->schema_version,`,
        `            'tax_period_month' => $month,`,
        `            'tax_period_year' => 2099,`,
        `            'is_simulation' => true,`,
        `            'record_count' => $content !== null ? 1 : 0,`,
        `            'total_dpp_idr' => '0.00',`,
        `            'total_tax_idr' => '0.00',`,
        `            'status' => $status,`,
        `            'storage_disk' => $disk,`,
        `            'storage_path' => null,`,
        `            'checksum_sha256' => null,`,
        `            'consultant_signoff_ref' => null,`,
        `            'error_message' => null,`,
        `            'requested_by' => null,`,
        `            'completed_at' => $status === 'completed' ? now() : null,`,
        `        ]`,
        `    );`,
        `    if ($content !== null) {`,
        `        $path = sprintf('coretax-exports/2099/%02d/%s.%s', $month, $batchNumber, $extension);`,
        `        \\Illuminate\\Support\\Facades\\Storage::disk($disk)->put($path, $content);`,
        `        $batch->forceFill([`,
        `            'storage_path' => $path,`,
        `            'checksum_sha256' => hash('sha256', $content),`,
        `        ])->save();`,
        `    }`,
        `    return $batch->fresh();`,
        `};`,
        `$xml = $upsert('${VALIDATION_XML_BATCH}', 1, 'completed', $xmlTemplate, base64_decode('${xmlBase64}'), 'xml');`,
        `$csv = $upsert('${VALIDATION_CSV_BATCH}', 2, 'completed', $csvTemplate, base64_decode('${csvBase64}'), 'csv');`,
        `$queued = $upsert('${VALIDATION_QUEUED_BATCH}', 3, 'queued', $xmlTemplate, null, 'xml');`,
        `$digunggungXml = $upsert('${VALIDATION_DIGUNGGUNG_XML_BATCH}', 4, 'completed', $digunggungXmlTemplate, base64_decode('${digunggungXmlBase64}'), 'xml');`,
        `$digunggungCsv = $upsert('${VALIDATION_DIGUNGGUNG_CSV_BATCH}', 5, 'completed', $digunggungCsvTemplate, base64_decode('${digunggungCsvBase64}'), 'csv');`,
        `echo json_encode([`,
        `    'xmlUlid' => $xml->ulid,`,
        `    'xmlBatchNumber' => $xml->batch_number,`,
        `    'csvBatchNumber' => $csv->batch_number,`,
        `    'queuedBatchNumber' => $queued->batch_number,`,
        `    'digunggungXmlUlid' => $digunggungXml->ulid,`,
        `    'digunggungXmlBatchNumber' => $digunggungXml->batch_number,`,
        `    'digunggungCsvBatchNumber' => $digunggungCsv->batch_number,`,
        `]) . PHP_EOL;`,
    ].join('\n');

    return parseLastJsonLine<ValidationFixture>(runTinker(php));
}

function batchContainer(page: Page, batchNumber: string): Locator {
    return page
        .locator('tbody tr, [data-testid="mobile-card"]')
        .filter({ hasText: batchNumber })
        .first();
}

function validateButton(page: Page, batchNumber: string): Locator {
    return batchContainer(page, batchNumber).getByTestId(
        'coretax-validate-schema',
    );
}

async function gotoBatches(page: Page): Promise<void> {
    const listResponse = page.waitForResponse(
        (response) =>
            new URL(response.url()).pathname === '/api/coretax-exports' &&
            response.request().method() === 'GET',
    );
    await page.goto('/coretax-exports');
    expect((await listResponse).status()).toBe(200);
}

interface TemplateRow {
    ulid: string;
    code: string;
    export_type: string;
    is_u6_approved: boolean;
}

async function loginIndonesian(page: Page): Promise<void> {
    await page.addInitScript(() => localStorage.setItem('app_locale', 'id'));
    await login(page, undefined, undefined, { requireDashboard: false });
}

async function findTemplate(page: Page, code: string): Promise<TemplateRow> {
    const list = await apiGet<{ data: TemplateRow[] }>(
        page,
        '/api/coretax-export-templates',
    );
    const template = list.data.find((row) => row.code === code);
    expect(template, `template ${code} harus ada dari seeder`).toBeDefined();

    return template as TemplateRow;
}

test.describe('Ekspor Coretax: gerbang U6', () => {
    test('tab Templat & U6 menampilkan status belum disetujui', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('tab', { name: 'Templat & U6' }).click();
        await expect(page.getByText(TEMPLATE_GATED).first()).toBeVisible();
        await expect(
            page.getByText('U6 belum disetujui').first(),
        ).toBeVisible();
    });

    test('produksi diblokir saat templat belum U6 (API 422)', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const template = await findTemplate(page, TEMPLATE_GATED);
        expect(template.is_u6_approved).toBe(false);

        const branches = await apiGet<{ data: Array<{ id: number }> }>(
            page,
            '/api/branches?per_page=1',
        );
        const branchId = branches.data[0].id;

        const { status, json } = await sendJson(
            page,
            'POST',
            '/api/coretax-exports',
            {
                branch_id: branchId,
                export_type: template.export_type,
                coretax_export_template_id: template.ulid,
                tax_period_month: 1,
                tax_period_year: CURRENT_YEAR,
                is_simulation: false,
            },
        );

        expect(status).toBe(422);
        expect(json.error_code).toBe('coretax_export.template_u6_required');
    });

    test('dialog batch mengunci mode produksi dan menampilkan peringatan U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await page.getByRole('option', { name: 'PPN masukan (CSV)' }).click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: /Faktur Pajak Masukan \(CSV\)/ })
            .first()
            .click();

        await expect(
            dialog.getByText('Templat belum disetujui (U6)'),
        ).toBeVisible();
        await expect(
            dialog.getByText(
                'Mode produksi terkunci sampai templat disetujui (U6).',
            ),
        ).toBeVisible();
    });
});

test.describe('Ekspor Coretax: batch simulasi', () => {
    test('batch simulasi berhasil dibuat walau templat belum U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        const template = await findTemplate(page, TEMPLATE_GATED);
        const branches = await apiGet<{ data: Array<{ id: number }> }>(
            page,
            '/api/branches?per_page=1',
        );
        const branchId = branches.data[0].id;

        const { status, json } = await sendJson(
            page,
            'POST',
            '/api/coretax-exports',
            {
                branch_id: branchId,
                export_type: template.export_type,
                coretax_export_template_id: template.ulid,
                tax_period_month: 2,
                tax_period_year: CURRENT_YEAR,
                is_simulation: true,
            },
        );

        expect(status).toBe(202);
        expect((json.data as { is_simulation: boolean }).is_simulation).toBe(
            true,
        );
    });

    test('switch simulasi terkunci aktif saat templat belum U6', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await page.getByRole('option', { name: 'PPN masukan (CSV)' }).click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: /Faktur Pajak Masukan \(CSV\)/ })
            .first()
            .click();

        const simulationSwitch = dialog.getByRole('switch', {
            name: 'Simulasi',
        });
        await expect(simulationSwitch).toBeChecked();
        await expect(simulationSwitch).toBeDisabled();
    });

    test('batch simulasi dibuat lewat dialog UI dan muncul di daftar', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Cabang' }).click();
        await page.getByRole('listitem').first().getByRole('button').click();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await page.getByRole('option', { name: 'PPN masukan (CSV)' }).click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', { name: /Faktur Pajak Masukan \(CSV\)/ })
            .first()
            .click();

        await dialog
            .getByRole('combobox', { name: 'Bulan masa pajak' })
            .click();
        await page.getByRole('option').first().click();

        await dialog
            .getByRole('combobox', { name: 'Tahun masa pajak' })
            .click();
        await page
            .getByRole('option', { name: String(CURRENT_YEAR), exact: true })
            .click();

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/coretax-exports') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();

        const response = await createResponse;
        expect(response.status()).toBe(202);
        await expect(dialog).toBeHidden();
    });

    test('opsi PPN digunggung ritel (XML & CSV) tersedia di dialog dan membuat batch simulasi XML', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await page.goto('/coretax-exports');

        await page.getByRole('button', { name: 'Tambah' }).first().click();
        const dialog = page.getByRole('dialog').first();
        await expect(dialog).toBeVisible();

        await dialog.getByRole('combobox', { name: 'Cabang' }).click();
        await page.getByRole('listitem').first().getByRole('button').click();

        await dialog.getByRole('combobox', { name: 'Jenis ekspor' }).click();
        await expect(
            page.getByRole('option', { name: 'PPN digunggung ritel (CSV)' }),
        ).toBeVisible();
        await page
            .getByRole('option', { name: 'PPN digunggung ritel (XML)' })
            .click();

        await dialog.getByRole('combobox', { name: 'Templat ekspor' }).click();
        await page
            .getByRole('listitem')
            .getByRole('button', {
                name: /Faktur Pajak Digunggung Ritel \(XML\)/,
            })
            .first()
            .click();

        await expect(
            dialog.getByText('Templat belum disetujui (U6)'),
        ).toBeVisible();
        const simulationSwitch = dialog.getByRole('switch', {
            name: 'Simulasi',
        });
        await expect(simulationSwitch).toBeChecked();
        await expect(simulationSwitch).toBeDisabled();

        await dialog
            .getByRole('combobox', { name: 'Bulan masa pajak' })
            .click();
        await page.getByRole('option').first().click();

        await dialog
            .getByRole('combobox', { name: 'Tahun masa pajak' })
            .click();
        await page
            .getByRole('option', { name: String(CURRENT_YEAR), exact: true })
            .click();

        const createResponse = page.waitForResponse(
            (response) =>
                response.url().includes('/api/coretax-exports') &&
                response.request().method() === 'POST',
        );
        await dialog
            .getByRole('button', { name: 'Tambah', exact: true })
            .click();

        const response = await createResponse;
        expect(response.status()).toBe(202);
        const body = (await response.json()) as {
            data: { export_type: string; is_simulation: boolean };
        };
        expect(body.data.export_type).toBe('vat_digunggung_xml');
        expect(body.data.is_simulation).toBe(true);
        await expect(dialog).toBeHidden();
    });
});

test.describe('Ekspor Coretax: persetujuan U6 templat', () => {
    test('dialog Setujui U6 menyimpan jejak konsultan', async ({ page }) => {
        await loginIndonesian(page);
        const template = await findTemplate(page, TEMPLATE_APPROVE);
        expect(template.is_u6_approved).toBe(false);

        await page.goto('/coretax-exports');
        await page.getByRole('tab', { name: 'Templat & U6' }).click();

        const card = page
            .locator('div.rounded-md.border', { hasText: TEMPLATE_APPROVE })
            .first();
        await expect(card).toBeVisible();
        await card.getByRole('button', { name: 'Setujui U6' }).click();

        const dialog = page.getByRole('dialog', {
            name: 'Setujui templat ekspor (U6)',
        });
        await expect(dialog).toBeVisible();
        await dialog.getByLabel('Nama konsultan').fill('Konsultan Uji');
        await dialog.getByLabel('Referensi lisensi').fill('LIS-E2E-0001');
        await dialog.getByRole('button', { name: 'Kirim' }).click();

        await expect
            .poll(
                async () =>
                    (await findTemplate(page, TEMPLATE_APPROVE)).is_u6_approved,
            )
            .toBe(true);
    });
});

test.describe('Ekspor Coretax: validasi skema XML', () => {
    let fixture: ValidationFixture;

    test.beforeAll(() => {
        fixture = createValidationFixture();
    });

    test('batch XML selesai membuka dialog validasi dan memanggil endpoint ULID', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await gotoBatches(page);

        const button = validateButton(page, fixture.xmlBatchNumber);
        await expect(button).toBeEnabled();

        const validateResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/coretax-exports/${fixture.xmlUlid}/validate`,
        );
        await button.click();
        expect((await validateResponse).status()).toBe(200);

        const dialog = page.getByTestId('coretax-validation-dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog.getByText(fixture.xmlBatchNumber)).toBeVisible();
        await expect(dialog.getByText('faktur_pk_v1_4.xml')).toBeVisible();
        await expect(
            dialog.getByTestId('coretax-validation-status'),
        ).toHaveText('XML valid sesuai skema');

        await dialog
            .locator('[data-slot="dialog-footer"]')
            .getByRole('button', { name: 'Tutup' })
            .click();
        await expect(dialog).toBeHidden();
    });

    test('dialog validasi XML responsif di viewport 390px dengan locale id', async ({
        page,
    }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.addInitScript(() =>
            localStorage.setItem('app_locale', 'id'),
        );
        await login(page, undefined, undefined, { requireDashboard: false });
        await gotoBatches(page);

        const button = validateButton(page, fixture.xmlBatchNumber);
        await expect(button).toBeEnabled();

        const validateResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/coretax-exports/${fixture.xmlUlid}/validate`,
        );
        await button.click();
        expect((await validateResponse).status()).toBe(200);

        const dialog = page.getByTestId('coretax-validation-dialog');
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByRole('heading', { name: 'Validasi skema XML Coretax' }),
        ).toBeVisible();
        await expect(dialog.getByText('faktur_pk_v1_4.xml')).toBeVisible();
        await expect(
            dialog.getByTestId('coretax-validation-status'),
        ).toBeVisible();

        const dialogBox = await dialog.boundingBox();
        expect(dialogBox?.width ?? 0).toBeLessThanOrEqual(390);
        const dialogOverflow = await dialog.evaluate(
            (element) => element.scrollWidth - element.clientWidth,
        );
        expect(dialogOverflow).toBeLessThanOrEqual(1);
        const pageOverflow = await page.evaluate(
            () =>
                document.documentElement.scrollWidth -
                document.documentElement.clientWidth,
        );
        expect(pageOverflow).toBeLessThanOrEqual(1);
    });

    test('batch CSV dan batch XML belum selesai menonaktifkan tombol validasi', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await gotoBatches(page);

        await expect(
            validateButton(page, fixture.xmlBatchNumber),
        ).toBeEnabled();
        await expect(
            validateButton(page, fixture.csvBatchNumber),
        ).toBeDisabled();
        await expect(
            validateButton(page, fixture.queuedBatchNumber),
        ).toBeDisabled();
        await expect(
            validateButton(page, fixture.digunggungXmlBatchNumber),
        ).toBeEnabled();
        await expect(
            validateButton(page, fixture.digunggungCsvBatchNumber),
        ).toBeDisabled();
    });

    test('batch PPN digunggung XML selesai membuka dialog validasi skema digunggung.xml', async ({
        page,
    }) => {
        await loginIndonesian(page);
        await gotoBatches(page);

        const button = validateButton(page, fixture.digunggungXmlBatchNumber);
        await expect(button).toBeEnabled();

        const validateResponse = page.waitForResponse(
            (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).pathname ===
                    `/api/coretax-exports/${fixture.digunggungXmlUlid}/validate`,
        );
        await button.click();
        expect((await validateResponse).status()).toBe(200);

        const dialog = page.getByTestId('coretax-validation-dialog');
        await expect(dialog).toBeVisible();
        await expect(
            dialog.getByText(fixture.digunggungXmlBatchNumber),
        ).toBeVisible();
        await expect(dialog.getByText('vat_digunggung_xml')).toBeVisible();
        await expect(dialog.getByText('digunggung.xml')).toBeVisible();
        await expect(
            dialog.getByTestId('coretax-validation-status'),
        ).toHaveText('XML valid sesuai skema');
    });
});
