<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Pdf\BrandedPdfRenderer;
use App\Services\Pdf\CompanyBrandingResolver;
use App\Support\BrandingStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('document-pdf');

const DOC_PDF_RESOURCES = [
    'sales-quotations' => 'sales_quotation',
    'sales-orders' => 'sales_order',
    'customer-invoices' => 'customer_invoice',
    'purchase-orders' => 'purchase_order',
];

dataset('document resources', array_keys(DOC_PDF_RESOURCES));

/**
 * Teks yang benar-benar tercetak: Dompdf menulis teks font Unicode sebagai UTF-16BE di operator TJ.
 */
function docPdfText(string $pdf): string
{
    $text = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);

    foreach ($streams[1] as $stream) {
        $content = @gzuncompress($stream);
        if ($content === false || ! str_contains($content, ' TJ')) {
            continue;
        }

        preg_match_all('/\[\(((?:\\\\.|[^\\\\)])*)\)\] TJ/s', $content, $runs);
        foreach ($runs[1] as $run) {
            $bytes = preg_replace('/\\\\(.)/s', '$1', $run);
            $text .= mb_convert_encoding((string) $bytes, 'UTF-8', 'UTF-16BE') . ' ';
        }
    }

    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

function docPdfDefaultCompany(): Company
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first() ?? Company::factory()->create();
    $company->update([
        'name' => 'PT Maju Contoh Bersama',
        'tax_id' => '0123456789012345',
        'is_default' => true,
        'logo_path' => null,
    ]);

    return $company;
}

function docPdfSetting(string $key, ?string $value, string $type = 'string'): void
{
    Setting::query()->updateOrCreate(['key' => $key], ['group' => 'general', 'value' => $value, 'type' => $type]);
}

/**
 * @param  list<string>|null  $permissions  default: izin lihat keempat dokumen
 */
function docPdfActAs(?Branch $branch, ?array $permissions = null): User
{
    $user = CreatesBranchScopedUser::make($branch?->id, $permissions ?? array_values(DOC_PDF_RESOURCES));
    Sanctum::actingAs($user);

    return $user;
}

/**
 * Dokumen dengan satu baris 2 x 500.000, diskon 10%, pajak 11%: subtotal 1.000.000, diskon 100.000, pajak 99.000,
 * total 999.000.
 *
 * @param  array<string, mixed>  $header
 * @param  array<string, mixed>  $line
 */
function docPdfDocument(string $resource, Branch $branch, array $header = [], array $line = []): SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder
{
    $unit = Unit::query()->firstOrCreate(['name' => 'Karton'], ['symbol' => 'krt']);
    $product = Product::factory()->create(['name' => 'Kopi Arabika Gayo']);
    $party = [
        'name' => 'Toko Sumber Rejeki',
        'address' => 'Jalan Melati 8, Bandung',
        'npwp_16' => '9876543210987654',
        'branch_id' => $branch->id,
    ];
    $header = [
        'currency' => 'IDR',
        'subtotal' => '1000000.00',
        'discount_amount' => '100000.00',
        'tax_amount' => '99000.00',
        'grand_total' => '999000.00',
        'payment_terms' => 'Net 30',
        'notes' => 'Kirim pada jam kerja.',
        'status' => 'draft',
        ...$header,
    ];
    $line = [
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity' => '2.00',
        'unit_price' => '500000.00',
        'discount_percent' => '10.00',
        'tax_percent' => '11.00',
        'line_total' => '999000.00',
        ...$line,
    ];

    if ($resource === 'purchase-orders') {
        $order = PurchaseOrder::factory()->create([
            'po_number' => 'DOC-2026-000123',
            'supplier_id' => Supplier::factory()->create($party)->id,
            'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
            'company_id' => $branch->company_id,
            ...$header,
        ]);
        PurchaseOrderItem::factory()->create(['purchase_order_id' => $order->id, ...$line]);

        return $order;
    }

    $header = [
        'customer_id' => Customer::factory()->create($party)->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        ...$header,
    ];
    $line = ['description' => 'Kopi sangrai 1 kg', ...$line];

    if ($resource === 'customer-invoices') {
        $invoice = CustomerInvoice::factory()->create(['invoice_number' => 'DOC-2026-000123', ...$header]);
        CustomerInvoiceItem::factory()->create(['customer_invoice_id' => $invoice->id, ...$line]);

        return $invoice;
    }

    $line = ['tax_amount' => '99000.00', 'item_type' => 'non_stock', ...$line];

    if ($resource === 'sales-orders') {
        $order = SalesOrder::factory()->create(['order_number' => 'DOC-2026-000123', ...$header]);
        SalesOrderItem::factory()->create(['sales_order_id' => $order->id, 'warehouse_id' => null, ...$line]);

        return $order;
    }

    $quotation = SalesQuotation::factory()->create(['quotation_number' => 'DOC-2026-000123', ...$header]);
    SalesQuotationItem::query()->create(['sales_quotation_id' => $quotation->id, ...$line]);

    return $quotation;
}

function docPdfGet(string $resource, string $ulid, string $query = '', string $locale = 'id'): TestResponse
{
    return test()->get("/api/{$resource}/{$ulid}/pdf{$query}", ['Accept' => 'application/json', 'X-Locale' => $locale]);
}

test('pdf memuat kop perusahaan, nomor, pihak, baris, dan total dokumen', function (string $resource) {
    $company = docPdfDefaultCompany();
    docPdfSetting('company_address', "Jalan Kenanga 12\nYogyakarta");
    docPdfSetting('company_phone', '+62 274 555 010');
    docPdfSetting('company_email', 'halo@example.com');
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $document = docPdfDocument($resource, $branch);
    docPdfActAs($branch);

    $response = docPdfGet($resource, $document->ulid)->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect($response->headers->get('Content-Disposition'))->toBe('attachment; filename=DOC-2026-000123.pdf')
        ->and($response->getContent())->toStartWith('%PDF-');

    expect(docPdfText($response->getContent()))
        ->toContain('PT Maju Contoh Bersama', 'Jalan Kenanga 12', '+62 274 555 010', 'halo@example.com', '0123456789012345')
        ->toContain('DOC-2026-000123', 'Draf')
        ->toContain('Toko Sumber Rejeki', 'Jalan Melati 8, Bandung', '9876543210987654')
        ->toContain('Kopi Arabika Gayo', 'krt', '500.000,00', '10%', '11%')
        ->toContain('1.000.000,00', '100.000,00', '99.000,00', 'IDR 999.000,00')
        ->toContain('Net 30', 'Kirim pada jam kerja.', 'Dibuat oleh', 'Disetujui oleh')
        ->toContain($resource === 'purchase-orders' ? 'Kopi Arabika Gayo' : 'Kopi Arabika Gayo Kopi sangrai 1 kg');
})->with('document resources');

test('inline=1 menampilkan pdf di browser, bukan mengunduh', function (string $resource) {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument($resource, $branch);
    docPdfActAs($branch);

    $response = docPdfGet($resource, $document->ulid, '?inline=1')->assertOk();

    expect($response->headers->get('Content-Disposition'))->toBe('inline; filename=DOC-2026-000123.pdf')
        ->and($response->getContent())->toStartWith('%PDF-');
})->with('document resources');

test('judul dan label mengikuti bahasa pengguna', function (string $resource, string $english, string $indonesian) {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument($resource, $branch);
    docPdfActAs($branch);

    expect(docPdfText(docPdfGet($resource, $document->ulid, locale: 'en')->getContent()))->toContain($english, 'Grand Total', 'Prepared by', 'Draft')
        ->and(docPdfText(docPdfGet($resource, $document->ulid, locale: 'id')->getContent()))->toContain($indonesian, 'Total Akhir', 'Dibuat oleh', 'Draf');
})->with([
    ['sales-quotations', 'Sales Quotation', 'Penawaran Penjualan'],
    ['sales-orders', 'Sales Order', 'Pesanan Penjualan'],
    ['customer-invoices', 'Invoice', 'Faktur'],
    ['purchase-orders', 'Purchase Order', 'Pesanan Pembelian'],
]);

test('dokumen perusahaan lain ditolak', function (string $resource) {
    $own = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $foreign = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $document = docPdfDocument($resource, $foreign);

    docPdfActAs($own);
    expect(docPdfGet($resource, $document->ulid)->status())->toBeIn([403, 404]);

    docPdfActAs($own, [...array_values(DOC_PDF_RESOURCES), 'view_all_branches']);
    expect(docPdfGet($resource, $document->ulid)->status())->toBeIn([403, 404]);
})->with('document resources');

test('dokumen cabang lain dijawab 404 untuk pengguna satu cabang', function (string $resource) {
    $company = docPdfDefaultCompany();
    $own = Branch::factory()->create(['company_id' => $company->id]);
    $document = docPdfDocument($resource, Branch::factory()->create(['company_id' => $company->id]));

    docPdfActAs($own);
    docPdfGet($resource, $document->ulid)->assertNotFound();
    docPdfGet($resource, $document->ulid, '?inline=1')->assertNotFound();

    docPdfActAs($own, [...array_values(DOC_PDF_RESOURCES), 'view_all_branches']);
    docPdfGet($resource, $document->ulid)->assertOk();
})->with('document resources');

test('tanpa login 401 dan tanpa izin lihat 403', function (string $resource, string $permission) {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument($resource, $branch);

    docPdfGet($resource, $document->ulid)->assertUnauthorized();

    docPdfActAs($branch, array_values(array_diff(DOC_PDF_RESOURCES, [$permission])));
    docPdfGet($resource, $document->ulid)->assertForbidden();
})->with(array_map(null, array_keys(DOC_PDF_RESOURCES), array_values(DOC_PDF_RESOURCES)));

test('html berbahaya tercetak sebagai teks biasa dan tidak memicu koneksi keluar', function (string $resource) {
    Http::preventStrayRequests();
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $payload = '<script>alert(1)</script><img src="http://169.254.169.254/latest">';
    $document = docPdfDocument($resource, $branch, ['notes' => $payload, 'payment_terms' => '<b>Tunai</b>']);
    docPdfActAs($branch);

    $response = docPdfGet($resource, $document->ulid)->assertOk();

    expect(docPdfText($response->getContent()))->toContain('<script>alert(1)</script>', '<b>Tunai</b>');
    Http::assertNothingSent();
})->with('document resources');

test('logo hilang atau rusak jatuh ke monogram, logo sah disisipkan', function (?string $path, ?string $bytes, bool $hasImage) {
    Storage::fake(BrandingStorage::diskName());
    $company = docPdfDefaultCompany();
    $company->update(['logo_path' => $path]);
    if ($path !== null && $bytes !== null) {
        BrandingStorage::disk()->put($path, $bytes === 'png' ? UploadedFile::fake()->image('logo.png', 40, 40)->getContent() : $bytes);
    }
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $document = docPdfDocument('customer-invoices', $branch);
    docPdfActAs($branch);

    $pdf = docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent();

    expect(str_contains($pdf, '/Subtype /Image'))->toBe($hasImage)
        ->and(preg_match('/\bPM\b/', docPdfText($pdf)) === 1)->toBe(! $hasImage);
})->with([
    'tanpa logo' => [null, null, false],
    'berkas tidak ada' => ['branding/hilang.png', null, false],
    'isi rusak' => ['branding/rusak.png', 'bukan-gambar', false],
    'keluar folder' => ['../../.env.png', null, false],
    'png sah' => ['branding/logo.png', 'png', true],
]);

test('nomor dokumen yang tidak aman tidak merusak header unduhan', function (string $number, string $expected) {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument('sales-orders', $branch, ['order_number' => $number]);
    docPdfActAs($branch);

    $header = docPdfGet('sales-orders', $document->ulid)->assertOk()->headers->get('Content-Disposition');

    expect($header)->toBe('attachment; filename=' . str_replace('{ulid}', $document->ulid, $expected));
})->with([
    'garis miring' => ['SO/2026/XII/0007', 'SO-2026-XII-0007.pdf'],
    'crlf dan kutip' => ["SO-1\"\r\nX-Evil: 1", 'SO-1-X-Evil-1.pdf'],
    'path traversal' => ['../../etc/passwd', 'etc-passwd.pdf'],
    'tanpa karakter aman' => ['日本語', 'sales-orders-{ulid}.pdf'],
]);

test('id numerik tidak diterima bila fallback transisi dimatikan', function (string $resource) {
    config(['ulid.numeric_route_fallback' => false]);
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument($resource, $branch);
    docPdfActAs($branch);

    docPdfGet($resource, (string) $document->id)->assertNotFound();
})->with('document resources');

test('pajak yang termasuk dalam harga tidak ditampilkan sebagai penambah total', function (string $resource) {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument($resource, $branch, [
        'subtotal' => '1110000.00',
        'discount_amount' => '0.00',
        'tax_amount' => '110000.00',
        'grand_total' => '1110000.00',
    ], [
        'unit_price' => '555000.00',
        'discount_percent' => '0.00',
        'is_tax_inclusive' => true,
        'tax_amount' => '110000.00',
        'line_total' => '1110000.00',
    ]);
    docPdfActAs($branch);

    $text = docPdfText(docPdfGet($resource, $document->ulid, locale: 'en')->assertOk()->getContent());

    expect($text)->toContain('11% incl.')
        ->toContain('Tax 0,00 Grand Total IDR 1.110.000,00 Tax included in prices 110.000,00');
})->with(['sales-quotations', 'sales-orders']);

test('faktur dari pesanan berharga termasuk pajak menandai barisnya', function () {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $source = docPdfDocument('sales-orders', $branch, line: ['is_tax_inclusive' => true])->items()->firstOrFail();
    $document = docPdfDocument('customer-invoices', $branch, [
        'subtotal' => '1000000.00',
        'discount_amount' => '0.00',
        'tax_amount' => '110000.00',
        'grand_total' => '1110000.00',
    ], [
        'sales_order_item_id' => $source->id,
        'unit_price' => '555000.00',
        'discount_percent' => '0.00',
        'line_total' => '1110000.00',
    ]);
    docPdfActAs($branch);

    expect(docPdfText(docPdfGet('customer-invoices', $document->ulid, locale: 'en')->getContent()))
        ->toContain('11% incl.', 'Tax 110.000,00 Grand Total IDR 1.110.000,00')
        ->not->toContain('Tax included in prices');
});

test('total baris tanpa pajak tidak dianggap harga termasuk pajak', function (string $resource) {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument($resource, $branch, line: ['line_total' => '900000.00']);
    docPdfActAs($branch);

    expect(docPdfText(docPdfGet($resource, $document->ulid, locale: 'en')->assertOk()->getContent()))
        ->toContain('11%', '900.000,00', 'Tax 99.000,00')
        ->not->toContain('incl.');
})->with(['customer-invoices', 'purchase-orders']);

test('perusahaan selain default tidak mencetak kontak perusahaan default', function () {
    docPdfDefaultCompany();
    docPdfSetting('company_address', 'Jalan Kenanga 12 Yogyakarta');
    docPdfSetting('company_phone', '+62 274 555 010');
    docPdfSetting('company_email', 'halo@example.com');
    $subsidiary = Company::factory()->create([
        'name' => 'PT Anak Usaha Contoh',
        'legal_name' => 'PT Anak Usaha Contoh Tbk',
        'tax_id' => null,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $subsidiary->id,
        'tax_address' => 'Jalan Anggrek 5 Surabaya',
        'npwp_16' => '1111222233334444',
    ]);
    $document = docPdfDocument('customer-invoices', $branch);
    docPdfActAs($branch);

    expect(docPdfText(docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent()))
        ->toContain('PT Anak Usaha Contoh', 'PT Anak Usaha Contoh Tbk', 'Jalan Anggrek 5 Surabaya', '1111222233334444')
        ->not->toContain('Jalan Kenanga 12', '+62 274 555 010', 'halo@example.com', 'PT Maju Contoh Bersama');
});

test('nama perusahaan jatuh ke pengaturan lalu ke nama aplikasi', function () {
    config(['app.name' => 'Aplikasi Contoh']);
    $resolver = app(CompanyBrandingResolver::class);

    docPdfSetting('company_name', 'PT Dari Pengaturan');
    expect($resolver->resolve(null)->name)->toBe('PT Dari Pengaturan')
        ->and($resolver->resolve(null)->monogram)->toBe('PD');

    docPdfSetting('company_name', null);
    expect($resolver->resolve(null)->name)->toBe('Aplikasi Contoh');
});

test('angka dan tanggal mengikuti pengaturan regional, dan sen tidak pernah hilang', function () {
    docPdfSetting('number_format_thousand', ',');
    docPdfSetting('number_format_decimal', '.');
    docPdfSetting('number_format_hide_decimal', '1', 'boolean');
    docPdfSetting('date_format', 'Y-m-d');
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument('customer-invoices', $branch, [
        'invoice_date' => '2026-12-05',
        'due_date' => '2027-01-04',
        'grand_total' => '1234567890123.45',
    ], ['quantity' => '2.50']);
    docPdfActAs($branch);

    expect(docPdfText(docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent()))
        ->toContain('2026-12-05', '2027-01-04', ' 1,000,000 ', 'IDR 1,234,567,890,123.45', ' 2.5 ');
});

test('dokumen panjang tetap selesai dan mencetak semua baris', function () {
    $branch = Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
    $document = docPdfDocument('purchase-orders', $branch);
    $line = $document->items()->firstOrFail();
    foreach (range(2, 60) as $number) {
        $line->replicate()->fill(['notes' => "Catatan baris {$number}"])->save();
    }
    docPdfActAs($branch);

    expect(docPdfText(docPdfGet('purchase-orders', $document->ulid)->assertOk()->getContent()))
        ->toContain('Catatan baris 2', 'Catatan baris 60', 'Halaman 2', 'Disetujui oleh');
});

test('opsi dompdf bersama terkunci', function () {
    $options = BrandedPdfRenderer::makeOptions();

    expect($options->getIsRemoteEnabled())->toBeFalse()
        ->and($options->getIsPhpEnabled())->toBeFalse()
        ->and($options->getChroot())->toBe([base_path('public')])
        ->and($options->getDefaultFont())->toBe('DejaVu Sans');
});
