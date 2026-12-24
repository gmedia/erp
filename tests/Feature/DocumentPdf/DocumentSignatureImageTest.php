<?php

use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\Mail\BusinessDocumentMail;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\FiscalYear;
use App\Models\PayrollItem;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\Setting;
use App\Models\SupplierBill;
use App\Models\Warehouse;
use App\Services\Pdf\SignatureImageEligibility;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses(RefreshDatabase::class)->group('document-pdf');

const DOC_SIGNATURE_MODELS = [
    'sales-quotations' => SalesQuotation::class,
    'sales-orders' => SalesOrder::class,
    'customer-invoices' => CustomerInvoice::class,
    'purchase-orders' => PurchaseOrder::class,
    'delivery-orders' => DeliveryOrder::class,
    'ar-receipts' => ArReceipt::class,
];

/**
 * Semua status tiap jenis dokumen; true bila gambar tanda tangan tercetak.
 */
const DOC_SIGNATURE_STATUSES = [
    'sales-quotations' => [
        'draft' => false,
        'pending_approval' => false,
        'approved' => true,
        'sent' => true,
        'accepted' => true,
        'rejected' => false,
        'expired' => false,
        'converted' => true,
        'cancelled' => false,
    ],
    'sales-orders' => [
        'draft' => false,
        'pending_approval' => false,
        'confirmed' => true,
        'partially_delivered' => true,
        'delivered' => true,
        'partially_billed' => true,
        'completed' => true,
        'cancelled' => false,
    ],
    'customer-invoices' => [
        'draft' => false,
        'sent' => true,
        'partially_paid' => true,
        'paid' => true,
        'overdue' => true,
        'cancelled' => false,
        'void' => false,
    ],
    'purchase-orders' => [
        'draft' => false,
        'pending_approval' => false,
        'confirmed' => true,
        'rejected' => false,
        'partially_received' => true,
        'fully_received' => true,
        'cancelled' => false,
        'closed' => true,
    ],
    'delivery-orders' => [
        'draft' => false,
        'dispatched' => true,
        'delivered' => true,
        'cancelled' => false,
    ],
    'ar-receipts' => [
        'draft' => false,
        'confirmed' => true,
        'reconciled' => true,
        'cancelled' => false,
        'void' => false,
    ],
];

dataset('document statuses', function () {
    foreach (DOC_SIGNATURE_STATUSES as $resource => $statuses) {
        foreach ($statuses as $status => $printed) {
            yield "{$resource} {$status}" => [$resource, $status, $printed];
        }
    }
});

function docSignatureDocument(string $resource, Branch $branch, string $status): SalesQuotation|SalesOrder|CustomerInvoice|PurchaseOrder|DeliveryOrder|ArReceipt
{
    if (array_key_exists($resource, DOC_PDF_RESOURCES)) {
        return docPdfDocument($resource, $branch, ['status' => $status]);
    }

    $header = [
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'status' => $status,
    ];

    if ($resource === 'ar-receipts') {
        $receipt = ArReceipt::factory()->create($header);
        $receipt->forceFill(['company_id' => $branch->company_id])->save();

        return $receipt;
    }

    return DeliveryOrder::query()->create([
        ...$header,
        'company_id' => $branch->company_id,
        'delivery_number' => 'DO-2026-000123',
        'sales_order_id' => SalesOrder::factory()->create([...$header, 'company_id' => $branch->company_id, 'status' => 'confirmed'])->id,
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'delivery_date' => '2026-12-05',
    ]);
}

beforeEach(function () {
    Storage::fake(ExportStorage::privateDiskName());
    Storage::disk(ExportStorage::privateDiskName())
        ->put('companies/signatures/rina.png', UploadedFile::fake()->image('rina.png', 300, 120)->getContent());
    $company = docPdfDefaultCompany();
    $company->update([
        'pdf_signer_name' => 'Rina Wijaya',
        'pdf_signer_title' => 'Direktur Keuangan',
        'pdf_signature_path' => 'companies/signatures/rina.png',
    ]);
    $this->branch = Branch::factory()->create(['company_id' => $company->id]);
});

test('gambar tanda tangan hanya tercetak di dokumen yang sudah disetujui, nama dan jabatan selalu', function (string $resource, string $status, bool $printed) {
    $document = docSignatureDocument($resource, $this->branch, $status);

    $pdf = app(ExportBusinessDocumentPdfAction::class)->execute($document->fresh())->content;

    expect(str_contains($pdf, '/Subtype /Image'))->toBe($printed)
        ->and(docPdfText($pdf))->toContain('Rina Wijaya Direktur Keuangan');
})->with('document statuses');

test('daftar status di tes ini sama dengan yang dikenal model dan database', function (string $resource) {
    $model = DOC_SIGNATURE_MODELS[$resource];
    $column = collect(Schema::getColumns((new $model)->getTable()))->firstWhere('name', 'status');
    preg_match_all("/'([^']+)'/", $column['type'], $enum);
    // Kolom enum adalah daftar resminya; kolom string memakai konstanta STATUS_* model.
    $known = $enum[1] !== [] ? $enum[1] : array_values(array_filter(
        (new ReflectionClass($model))->getConstants(),
        fn (string $name): bool => str_starts_with($name, 'STATUS_'),
        ARRAY_FILTER_USE_KEY,
    ));

    expect(array_keys(DOC_SIGNATURE_STATUSES[$resource]))->toEqualCanonicalizing($known);
})->with(array_keys(DOC_SIGNATURE_MODELS));

test('status yang tidak dikenal tidak pernah memuat gambar tanda tangan', function (string $model, mixed $status) {
    expect(app(SignatureImageEligibility::class)->allows((new $model)->forceFill(['status' => $status])))->toBeFalse();
})->with(array_values(DOC_SIGNATURE_MODELS))->with(['status baru' => 'archived', 'huruf besar' => 'CONFIRMED', 'kosong' => '', 'null' => null]);

test('jenis dokumen yang tidak terdaftar tidak pernah memuat gambar tanda tangan', function (string $model, string $status) {
    expect(app(SignatureImageEligibility::class)->allows((new $model)->forceFill(['status' => $status])))->toBeFalse();
})->with([
    'slip gaji' => [PayrollItem::class, 'approved'],
    'tagihan pemasok' => [SupplierBill::class, 'confirmed'],
]);

test('pdf yang dikirim lewat email mengikuti aturan yang sama dengan unduhan', function (string $status, bool $printed) {
    Mail::fake();
    Setting::set('mail_host', 'smtp.example.com');
    Setting::set('mail_from_address', 'dokumen@perusahaan.contoh');
    $document = docSignatureDocument('purchase-orders', $this->branch, $status);
    docPdfActAs($this->branch, ['purchase_order', 'purchase_order.edit']);

    postJson("/api/purchase-orders/{$document->ulid}/send-email", ['to' => 'pemasok@example.com'], ['X-Locale' => 'id'])->assertOk();

    [$attachment] = Mail::sent(BusinessDocumentMail::class)->sole()->attachments();
    $pdf = $attachment->attachWith(fn (string $path) => null, fn (Closure $data) => $data());

    expect(str_contains($pdf, '/Subtype /Image'))->toBe($printed)
        ->and(docPdfText($pdf))->toContain('Disetujui oleh Rina Wijaya Direktur Keuangan');
})->with([
    'menunggu persetujuan' => ['pending_approval', false],
    'disetujui' => ['confirmed', true],
]);
