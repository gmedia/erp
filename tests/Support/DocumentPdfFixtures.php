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
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

/**
 * Fixture bersama tes PDF dan email dokumen (#2040, #2050). Dimuat lewat require_once dari berkas tes.
 */
const DOC_PDF_RESOURCES = [
    'sales-quotations' => 'sales_quotation',
    'sales-orders' => 'sales_order',
    'customer-invoices' => 'customer_invoice',
    'purchase-orders' => 'purchase_order',
];

/**
 * Isi setiap stream FlateDecode selain gambar, sudah didekompresi.
 *
 * Panjangnya diambil dari `/Length`, yang selalu ditulis Dompdf. Mencari `endstream` tidak aman: byte terakhir data
 * terkompresi bisa berupa akhir baris (#2082).
 *
 * @return list<string>
 */
function docPdfInflatedStreams(string $pdf): array
{
    $contents = [];
    $offset = 0;

    while (preg_match('/>>\s*stream\r?\n/', $pdf, $keyword, PREG_OFFSET_CAPTURE, $offset) === 1) {
        $start = $keyword[0][1] + strlen($keyword[0][0]);
        $header = substr($pdf, $offset, $start - $offset);
        $dictionary = substr($header, (int) strrpos($header, ' obj'));

        if (preg_match('/\/Length\s+(\d+)/', $dictionary, $length) !== 1) {
            throw new RuntimeException("PDF stream at byte {$start} has no /Length.");
        }

        $offset = $start + (int) $length[1];

        if (! str_contains($dictionary, '/FlateDecode') || preg_match('/\/Subtype\s*\/Image\b/', $dictionary) === 1) {
            continue;
        }

        $content = @gzuncompress(substr($pdf, $start, (int) $length[1]));

        if ($content === false) {
            throw new RuntimeException("Cannot decompress the FlateDecode stream at byte {$start} ({$length[1]} bytes).");
        }

        $contents[] = $content;
    }

    return $contents;
}

/**
 * Teks yang benar-benar tercetak: Dompdf menulis teks font Unicode sebagai UTF-16BE di operator TJ.
 */
function docPdfText(string $pdf): string
{
    $text = '';

    foreach (docPdfInflatedStreams($pdf) as $content) {
        if (! str_contains($content, ' TJ')) {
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
    return docPdfGetPath("{$resource}/{$ulid}/pdf{$query}", $locale);
}

function docPdfGetPath(string $path, string $locale = 'id'): TestResponse
{
    return test()->get("/api/{$path}", ['Accept' => 'application/json', 'X-Locale' => $locale]);
}
