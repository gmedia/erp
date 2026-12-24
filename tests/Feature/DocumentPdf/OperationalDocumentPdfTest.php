<?php

use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\FiscalYear;
use App\Models\PayrollItem;
use App\Models\PayrollItemLine;
use App\Models\PayrollRun;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ExportStorage;
use Database\Factories\EmployeeHrProfileFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Traits\CreatesBranchScopedUser;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses(RefreshDatabase::class)->group('document-pdf');

const OP_PDF_FULL_NIK = '3174012345678901';
const OP_PDF_FULL_NPWP = '0123456789012399';
const OP_PDF_FULL_ACCOUNT = '8877665544';

function opPdfBranch(?Company $company = null): Branch
{
    return Branch::factory()->create(['company_id' => ($company ?? docPdfDefaultCompany())->id]);
}

function opPdfCustomer(Branch $branch): Customer
{
    return Customer::factory()->create([
        'name' => 'Toko Sumber Rejeki',
        'address' => 'Jalan Melati 8, Bandung',
        'branch_id' => $branch->id,
    ]);
}

function opPdfDelivery(Branch $branch): DeliveryOrder
{
    $owned = ['company_id' => $branch->company_id, 'branch_id' => $branch->id];
    $customer = opPdfCustomer($branch);
    $order = SalesOrder::factory()->create([...$owned, 'customer_id' => $customer->id, 'order_number' => 'SO-2026-000045']);
    $product = Product::factory()->create(['name' => 'Kopi Arabika Gayo']);
    $unit = Unit::query()->firstOrCreate(['name' => 'Karton'], ['symbol' => 'krt']);
    $delivery = DeliveryOrder::query()->create([
        ...$owned,
        'delivery_number' => 'DO-2026-000123',
        'sales_order_id' => $order->id,
        'customer_id' => $customer->id,
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Gudang Utama'])->id,
        'fiscal_year_id' => FiscalYear::factory()->create()->id,
        'delivery_date' => '2026-12-05',
        'shipping_address' => 'Jalan Anggrek 5, Cimahi',
        'driver_name' => 'Budi Santoso',
        'vehicle_number' => 'B 1234 XYZ',
        'tracking_number' => 'RESI-778899',
        'status' => DeliveryOrder::STATUS_DISPATCHED,
        'notes' => 'Bongkar lewat pintu belakang.',
    ]);
    DeliveryOrderItem::query()->create([
        'delivery_order_id' => $delivery->id,
        'sales_order_item_id' => SalesOrderItem::factory()->create(['sales_order_id' => $order->id, 'product_id' => $product->id])->id,
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity_ordered' => '12.00',
        'quantity_delivered' => '7.50',
        'unit_cost' => '73211.00',
        'cogs_amount' => '549082.50',
        'notes' => 'Jangan ditumpuk',
    ]);

    return $delivery;
}

function opPdfReceipt(Branch $branch): ArReceipt
{
    $customer = opPdfCustomer($branch);
    $receipt = ArReceipt::factory()->create([
        'receipt_number' => 'RCV-2026-000123',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'receipt_date' => '2026-12-05',
        'payment_method' => 'bank_transfer',
        'total_amount' => '1000000.00',
        'total_allocated' => '750000.00',
        'total_unallocated' => '250000.00',
        'reference' => 'TRF-20261205',
        'status' => 'confirmed',
        'notes' => 'Pelunasan sebagian.',
    ]);
    $receipt->forceFill(['company_id' => $branch->company_id])->save();
    $invoice = CustomerInvoice::factory()->create([
        'invoice_number' => 'INV-2026-000077',
        'invoice_date' => '2026-11-20',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
    ]);
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '750000.00',
        'discount_given' => '25000.00',
        'withholding_amount' => '15000.00',
    ]);

    return $receipt;
}

/**
 * Slip karyawan dengan identitas lengkap di profil HR, supaya tes penyamaran punya nilai asli yang bisa bocor.
 */
function opPdfPayslip(Branch $branch, string $status = PayrollRun::STATUS_PAID, ?User $user = null): PayrollItem
{
    $user ??= CreatesBranchScopedUser::make($branch->id, ['ess']);
    $employee = Employee::query()->where('user_id', $user->id)->firstOrFail();
    $employee->update(['name' => 'Siti Rahmawati', 'employee_id' => 'EMP-0042']);
    EmployeeHrProfile::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $branch->company_id,
        ...EmployeeHrProfileFactory::piiColumns('bank_account_number', OP_PDF_FULL_ACCOUNT),
        ...EmployeeHrProfileFactory::piiColumns('nik', OP_PDF_FULL_NIK),
        ...EmployeeHrProfileFactory::piiColumns('npwp_16', OP_PDF_FULL_NPWP),
    ]);
    $run = PayrollRun::factory()->create([
        'document_number' => 'PAY-2026-000123',
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'period_year' => 2026,
        'period_month' => 11,
        'status' => $status,
    ]);
    $item = PayrollItem::factory()->create([
        'payroll_run_id' => $run->id,
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'nik_masked' => '************8901',
        'npwp_masked' => '************2399',
        'bank_account_last4' => '5544',
        'gross_income' => '8500000.00',
        'net_pay' => '8054192.00',
    ]);
    foreach ([
        ['PPH21', 'PPh 21', 'tax', '125808.00'],
        ['BPJS_JHT_EE', 'JHT (Karyawan)', 'bpjs_employee', '320000.00'],
        ['BPJS_JKK_ER', 'JKK (Pemberi Kerja)', 'bpjs_employer', '43200.00'],
        ['TRANSPORT', 'Tunjangan Transport', 'allowance', '500000.00'],
        ['BASIC_SALARY', 'Gaji Pokok', 'earning', '8000000.00'],
    ] as [$code, $name, $category, $amount]) {
        PayrollItemLine::query()->create([
            'payroll_item_id' => $item->id,
            'code' => $code,
            'name' => $name,
            'category' => $category,
            'is_taxable' => false,
            'amount' => $amount,
        ]);
    }

    return $item;
}

/**
 * @return array{path: string, permission: string, filename: string}
 */
function opPdfTarget(string $kind, Branch $branch): array
{
    if ($kind === 'payslip') {
        $item = opPdfPayslip($branch);

        return [
            'path' => "payroll-runs/{$item->run->ulid}/items/{$item->ulid}/payslip/pdf",
            'permission' => 'hr_payroll',
            'filename' => 'PAY-2026-000123-EMP-0042.pdf',
        ];
    }

    return $kind === 'delivery-orders'
        ? ['path' => 'delivery-orders/' . opPdfDelivery($branch)->ulid . '/pdf', 'permission' => 'delivery_order', 'filename' => 'DO-2026-000123.pdf']
        : ['path' => 'ar-receipts/' . opPdfReceipt($branch)->ulid . '/pdf', 'permission' => 'ar_receipt', 'filename' => 'RCV-2026-000123.pdf'];
}

dataset('operational documents', ['delivery-orders', 'ar-receipts', 'payslip']);

test('pdf diunduh secara default dan tampil di browser dengan inline=1', function (string $kind) {
    $branch = opPdfBranch();
    ['path' => $path, 'permission' => $permission, 'filename' => $filename] = opPdfTarget($kind, $branch);
    docPdfActAs($branch, [$permission]);

    $download = docPdfGetPath($path)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    $inline = docPdfGetPath("{$path}?inline=1")->assertOk();

    expect($download->getContent())->toStartWith('%PDF-')
        ->and($download->headers->get('Content-Disposition'))->toBe("attachment; filename={$filename}")
        ->and($inline->getContent())->toStartWith('%PDF-')
        ->and($inline->headers->get('Content-Disposition'))->toBe("inline; filename={$filename}");
})->with('operational documents');

test('dokumen perusahaan lain ditolak, juga untuk pengguna semua cabang', function (string $kind) {
    $own = opPdfBranch();
    ['path' => $path, 'permission' => $permission] = opPdfTarget($kind, opPdfBranch(Company::factory()->create()));

    docPdfActAs($own, [$permission]);
    expect(docPdfGetPath($path)->status())->toBeIn([403, 404]);

    docPdfActAs($own, [$permission, 'view_all_branches']);
    expect(docPdfGetPath($path)->status())->toBeIn([403, 404]);
})->with('operational documents');

test('dokumen cabang lain dijawab 404 untuk pengguna satu cabang', function (string $kind) {
    $own = opPdfBranch();
    ['path' => $path, 'permission' => $permission] = opPdfTarget($kind, opPdfBranch());

    docPdfActAs($own, [$permission]);
    docPdfGetPath($path)->assertNotFound();
    docPdfGetPath("{$path}?inline=1")->assertNotFound();

    docPdfActAs($own, [$permission, 'view_all_branches']);
    docPdfGetPath($path)->assertOk();
})->with('operational documents');

test('tanpa login 401 dan tanpa izin lihat 403', function (string $kind) {
    $branch = opPdfBranch();
    ['path' => $path] = opPdfTarget($kind, $branch);

    docPdfGetPath($path)->assertUnauthorized();

    // Izin ESS saja tidak membuka slip lewat jalur HR.
    docPdfActAs($branch, ['ess', 'sales_order']);
    docPdfGetPath($path)->assertForbidden();
})->with('operational documents');

test('surat jalan mencetak pengiriman dan kuantitas tanpa biaya atau HPP', function () {
    $branch = opPdfBranch();
    $delivery = opPdfDelivery($branch);
    docPdfActAs($branch, ['delivery_order']);

    $indonesian = docPdfText(docPdfGet('delivery-orders', $delivery->ulid)->getContent());
    $english = docPdfText(docPdfGet('delivery-orders', $delivery->ulid, locale: 'en')->getContent());

    expect($indonesian)
        ->toContain('PT Maju Contoh Bersama', 'Surat Jalan', 'DO-2026-000123', '05/12/2026', 'Dikirim', 'SO-2026-000045')
        ->toContain('Gudang Utama', 'Budi Santoso', 'B 1234 XYZ', 'RESI-778899')
        ->toContain('Toko Sumber Rejeki', 'Jalan Melati 8, Bandung', 'Jalan Anggrek 5, Cimahi')
        ->toContain('Kopi Arabika Gayo', 'Jangan ditumpuk', '12 7,5 krt')
        ->toContain('Bongkar lewat pintu belakang.', 'Diterima oleh')
        ->and($english)->toContain('Delivery Order', 'Ordered', 'Delivered', 'Received by');

    foreach ([$indonesian, $english] as $text) {
        expect($text)->not->toMatch('/73\D?211|549\D?082|HPP|COGS|Biaya|Cost|Harga|Price|IDR/i');
    }
});

test('bukti penerimaan mencetak alokasi faktur dan total yang diterima', function () {
    $branch = opPdfBranch();
    $receipt = opPdfReceipt($branch);
    docPdfActAs($branch, ['ar_receipt']);

    expect(docPdfText(docPdfGet('ar-receipts', $receipt->ulid)->getContent()))
        ->toContain('Bukti Penerimaan Pembayaran', 'RCV-2026-000123', '05/12/2026', 'Transfer Bank', 'TRF-20261205', 'Dikonfirmasi')
        ->toContain('Diterima Dari Toko Sumber Rejeki')
        ->toContain('INV-2026-000077 20/11/2026 750.000,00 25.000,00 15.000,00')
        ->toContain('Belum Dialokasikan 250.000,00', 'Total Diterima IDR 1.000.000,00', 'Pelunasan sebagian.')
        // Akun kas/bank adalah akun buku besar internal.
        ->not->toContain($receipt->bankAccount->name)
        ->and(docPdfText(docPdfGet('ar-receipts', $receipt->ulid, locale: 'en')->getContent()))
        ->toContain('Payment Receipt', 'Bank Transfer', 'Total Received IDR 1.000.000,00');
});

/**
 * Penanda tangan lengkap dengan gambar sah, supaya ketiadaannya di dokumen bukan karena datanya kosong.
 */
function opPdfSignedBranch(): Branch
{
    Storage::fake(ExportStorage::privateDiskName());
    Storage::disk(ExportStorage::privateDiskName())->put('companies/signatures/rina.png', UploadedFile::fake()->image('rina.png', 300, 120)->getContent());
    $company = docPdfDefaultCompany();
    $company->update([
        'legal_name' => 'PT Maju Contoh Bersama Sejahtera',
        'address' => "Gedung Kenanga Lantai 3\nJalan Kenanga 12\nYogyakarta 55281",
        'phone' => '+62 274 555 010',
        'email' => 'halo@example.com',
        'website' => 'www.example.com',
        'pdf_signer_name' => 'Rina Wijaya',
        'pdf_signer_title' => 'Direktur Keuangan',
        'pdf_signature_path' => 'companies/signatures/rina.png',
    ]);

    return opPdfBranch($company);
}

test('penanda tangan perusahaan tidak pernah mengisi kotak sopir, penerima barang, atau pembayar', function (string $kind, string $expected) {
    $branch = opPdfSignedBranch();
    ['path' => $path, 'permission' => $permission] = opPdfTarget($kind, $branch);
    docPdfActAs($branch, [$permission]);

    $pdf = docPdfGetPath($path)->assertOk()->getContent();

    expect($pdf)->toContain('/Subtype /Image')
        ->and(docPdfText($pdf))->toContain($expected);
})->with([
    ['delivery-orders', 'Dibuat oleh Rina Wijaya Direktur Keuangan Dikirim oleh Nama dan tanggal Diterima oleh Nama dan tanggal'],
    ['ar-receipts', 'Dibayar oleh Nama dan tanggal Diterima oleh Rina Wijaya Direktur Keuangan'],
]);

test('slip gaji tidak memuat penanda tangan dan tetap satu halaman dengan kop lengkap', function () {
    $branch = opPdfSignedBranch();
    ['path' => $path] = opPdfTarget('payslip', $branch);
    docPdfActAs($branch, ['hr_payroll']);

    $pdf = docPdfGetPath($path)->assertOk()->getContent();

    expect(preg_match_all('/\/Type \/Page\b/', $pdf))->toBe(1)
        ->and($pdf)->not->toContain('/Subtype /Image')
        ->and(docPdfText($pdf))->toContain('Yogyakarta 55281', 'Situs Web: www.example.com', 'Iuran Pemberi Kerja')
        ->not->toContain('Rina Wijaya')
        ->not->toContain('Direktur Keuangan');
});

test('slip gaji merinci penghasilan dan potongan yang cocok dengan gaji bersih', function () {
    $branch = opPdfBranch();
    $item = opPdfPayslip($branch);
    docPdfActAs($branch, ['hr_payroll']);

    expect(docPdfText(docPdfGetPath("payroll-runs/{$item->run->ulid}/items/{$item->ulid}/payslip/pdf")->getContent()))
        ->toContain('Slip Gaji', 'PAY-2026-000123', 'November 2026', 'Reguler', 'Dibayar', 'Siti Rahmawati', 'EMP-0042')
        ->toContain('Gaji Pokok 8.000.000,00 Tunjangan Transport 500.000,00 Jumlah Penghasilan 8.500.000,00')
        ->toContain('JHT (Karyawan) 320.000,00 PPh 21 125.808,00 Jumlah Potongan 445.808,00')
        ->toContain('Gaji Bersih Diterima 8.054.192,00')
        ->toContain('Iuran Pemberi Kerja JKK (Pemberi Kerja) 43.200,00');
});

test('identitas di slip selalu tersamar, juga untuk HR dengan izin data sensitif', function () {
    $branch = opPdfBranch();
    $item = opPdfPayslip($branch);
    $owner = $item->employee->user;
    $payslip = "payroll-runs/{$item->run->ulid}/items/{$item->ulid}/payslip";
    docPdfActAs($branch, ['hr_payroll', 'hr_payroll.view_sensitive']);

    // Pembanding: di layar, izin ini memang membuka nilai penuh.
    docPdfGetPath($payslip)->assertOk()->assertJsonPath('data.nik', OP_PDF_FULL_NIK);
    $hr = docPdfText(docPdfGetPath("{$payslip}/pdf")->assertOk()->getContent());

    $this->actingAs($owner, 'sanctum');
    $ess = docPdfText(docPdfGetPath("ess/payslips/{$item->ulid}/pdf")->assertOk()->getContent());

    foreach ([$hr, $ess] as $text) {
        // Diperiksa satu per satu: `not->toContain(a, b)` sudah lolos bila salah satunya saja tidak ada.
        expect($text)->toContain('************8901', '************2399', '******5544')
            ->not->toContain(OP_PDF_FULL_NIK)
            ->not->toContain(OP_PDF_FULL_NPWP)
            ->not->toContain(OP_PDF_FULL_ACCOUNT);
    }
});

test('slip yang bukan bagian dari payroll run di url dijawab 404', function () {
    $branch = opPdfBranch();
    $item = opPdfPayslip($branch);
    $otherRun = PayrollRun::factory()->create(['branch_id' => $branch->id, 'company_id' => $branch->company_id, 'period_month' => 10]);
    docPdfActAs($branch, ['hr_payroll']);

    docPdfGetPath("payroll-runs/{$otherRun->ulid}/items/{$item->ulid}/payslip/pdf")->assertNotFound();
});

test('karyawan hanya mengunduh slip finalnya sendiri', function (string $status, bool $allowed) {
    $branch = opPdfBranch();
    $user = docPdfActAs($branch, ['ess']);
    $item = opPdfPayslip($branch, $status, $user);

    $response = docPdfGetPath("ess/payslips/{$item->ulid}/pdf");

    if ($allowed) {
        expect($response->assertOk()->getContent())->toStartWith('%PDF-');
    } else {
        $response->assertNotFound();
    }
})->with([
    [PayrollRun::STATUS_APPROVED, true],
    [PayrollRun::STATUS_POSTED, true],
    [PayrollRun::STATUS_PAID, true],
    [PayrollRun::STATUS_DRAFT, false],
    [PayrollRun::STATUS_CALCULATED, false],
    [PayrollRun::STATUS_PENDING_APPROVAL, false],
    [PayrollRun::STATUS_REJECTED, false],
    [PayrollRun::STATUS_REVERSED, false],
    [PayrollRun::STATUS_CANCELLED, false],
]);

test('slip karyawan lain tidak pernah bisa diunduh lewat ess', function () {
    $branch = opPdfBranch();
    $item = opPdfPayslip($branch);
    $path = "ess/payslips/{$item->ulid}/pdf";

    // Rekan secabang, HR yang boleh membuka slip di jalur HR, dan akun tanpa data karyawan.
    docPdfActAs($branch, ['ess']);
    docPdfGetPath($path)->assertNotFound();
    docPdfGetPath("{$path}?inline=1")->assertNotFound();

    docPdfActAs($branch, ['ess', 'hr_payroll', 'hr_payroll.view_sensitive', 'view_all_branches']);
    docPdfGetPath($path)->assertNotFound();

    docPdfActAs($branch, ['hr_payroll']);
    docPdfGetPath($path)->assertForbidden();
});
