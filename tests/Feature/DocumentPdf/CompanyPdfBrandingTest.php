<?php

use App\Models\Branch;
use App\Models\Company;
use App\Services\Pdf\CompanyBrandingResolver;
use App\Support\BrandingStorage;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses(RefreshDatabase::class)->group('document-pdf');

/** Status terbit tiap dokumen: hanya di status seperti ini gambar tanda tangan ikut tercetak. */
const PDF_BRANDING_ISSUED = [
    'sales-quotations' => 'approved',
    'sales-orders' => 'confirmed',
    'customer-invoices' => 'sent',
    'purchase-orders' => 'confirmed',
];

beforeEach(function () {
    // Disk branding (publik) sengaja dipisah dari disk privat, seperti di produksi.
    config(['filesystems.branding_disk' => 'public_assets']);
    Storage::fake(BrandingStorage::diskName());
    Storage::fake(ExportStorage::privateDiskName());
    docPdfSetting('company_address', 'Jalan Kenanga 12 Yogyakarta');
    docPdfSetting('company_phone', '+62 274 555 010');
    docPdfSetting('company_email', 'halo@example.com');
});

function pdfBrandingStoreSignature(string $path, string $bytes): void
{
    Storage::disk(ExportStorage::privateDiskName())->put($path, $bytes);
}

function pdfBrandingTransparentPng(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    imagesetthickness($image, 20);
    imageline($image, 10, 10, $width - 10, $height - 10, imagecolorallocatealpha($image, 10, 20, 120, 0));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

test('dokumen anak perusahaan mencetak kontaknya sendiri dan tidak pernah kontak global', function (string $resource) {
    docPdfDefaultCompany();
    $subsidiary = Company::factory()->create([
        'name' => 'PT Anak Usaha Contoh',
        'address' => "Jalan Merpati 9\nSemarang",
        'phone' => '+62 24 555 020',
        'email' => 'anak@example.com',
        'website' => 'www.anak.example.com',
    ]);
    $branch = Branch::factory()->create(['company_id' => $subsidiary->id, 'tax_address' => 'Jalan Anggrek 5 Surabaya']);
    $document = docPdfDocument($resource, $branch);
    docPdfActAs($branch);

    $text = docPdfText(docPdfGet($resource, $document->ulid)->assertOk()->getContent());

    expect($text)->toContain('Jalan Merpati 9', 'Semarang', '+62 24 555 020', 'anak@example.com', 'Situs Web: www.anak.example.com');
    foreach (['Jalan Kenanga 12', '+62 274 555 010', 'halo@example.com', 'Jalan Anggrek 5'] as $foreign) {
        expect($text)->not->toContain($foreign);
    }
})->with(array_keys(DOC_PDF_RESOURCES));

test('isian kontak yang kosong hanya memakai pengaturan global pada perusahaan default', function () {
    $resolver = app(CompanyBrandingResolver::class);
    $default = docPdfDefaultCompany();
    $default->update(['phone' => '+62 21 555 001']);
    $subsidiary = Company::factory()->create(['email' => 'anak@example.com']);
    $branch = new Branch(['tax_address' => 'Jalan Anggrek 5 Surabaya']);

    $own = $resolver->resolve($default->fresh(), $branch);
    expect([$own->address, $own->phone, $own->email, $own->website])
        ->toBe(['Jalan Kenanga 12 Yogyakarta', '+62 21 555 001', 'halo@example.com', null]);

    $other = $resolver->resolve($subsidiary->fresh(), $branch);
    expect([$other->address, $other->phone, $other->email, $other->website])
        ->toBe(['Jalan Anggrek 5 Surabaya', null, 'anak@example.com', null]);

    expect($resolver->resolve($subsidiary->fresh())->address)->toBeNull();

    docPdfSetting('company_address', '');
    expect($resolver->resolve($default->fresh(), $branch)->address)->toBe('Jalan Anggrek 5 Surabaya');
});

test('perusahaan tanpa tanda default tidak memakai kontak global walau id-nya terkecil', function () {
    Company::query()->update(['is_default' => false]);
    $first = Company::query()->orderBy('id')->first() ?? Company::factory()->create();

    $branding = app(CompanyBrandingResolver::class)->resolve($first->fresh());

    expect([$branding->address, $branding->phone, $branding->email])->toBe([null, null, null]);
});

test('penanda tangan tercetak di kotak disetujui oleh, kotak lain tetap kosong', function (string $resource) {
    $company = docPdfDefaultCompany();
    $company->update([
        'pdf_signer_name' => 'Rina <b>Wijaya</b>',
        'pdf_signer_title' => 'Direktur Keuangan',
        'pdf_signature_path' => 'companies/signatures/rina.png',
    ]);
    pdfBrandingStoreSignature('companies/signatures/rina.png', pdfBrandingTransparentPng(400, 160));
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $document = docPdfDocument($resource, $branch, ['status' => PDF_BRANDING_ISSUED[$resource]]);
    docPdfActAs($branch);

    $pdf = docPdfGet($resource, $document->ulid)->assertOk()->getContent();

    expect($pdf)->toContain('/Subtype /Image')
        ->and(docPdfText($pdf))->toContain('Dibuat oleh Nama dan tanggal Disetujui oleh Rina <b>Wijaya</b> Direktur Keuangan');
})->with(array_keys(DOC_PDF_RESOURCES));

test('anak perusahaan tanpa penanda tangan tidak mencetak penanda tangan perusahaan default', function () {
    docPdfDefaultCompany()->update([
        'pdf_signer_name' => 'Rina Wijaya',
        'pdf_signer_title' => 'Direktur Keuangan',
        'pdf_signature_path' => 'companies/signatures/rina.png',
    ]);
    pdfBrandingStoreSignature('companies/signatures/rina.png', pdfBrandingTransparentPng(400, 160));
    $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $document = docPdfDocument('customer-invoices', $branch, ['status' => PDF_BRANDING_ISSUED['customer-invoices']]);
    docPdfActAs($branch);

    $pdf = docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent();

    expect($pdf)->not->toContain('/Subtype /Image')
        ->and(docPdfText($pdf))->toContain('Dibuat oleh Nama dan tanggal Disetujui oleh Nama dan tanggal')
        ->not->toContain('Rina Wijaya')
        ->not->toContain('Direktur Keuangan');
});

test('gambar tanda tangan yang tidak sah dilewati tanpa menggagalkan dokumen', function (string $path, ?string $bytes) {
    $company = docPdfDefaultCompany();
    $company->update(['pdf_signer_name' => 'Rina Wijaya', 'pdf_signature_path' => $path]);
    if ($bytes !== null) {
        pdfBrandingStoreSignature($path, $bytes);
    }
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $document = docPdfDocument('customer-invoices', $branch, ['status' => PDF_BRANDING_ISSUED['customer-invoices']]);
    docPdfActAs($branch);

    $pdf = docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent();

    expect(app(CompanyBrandingResolver::class)->resolve($company->fresh(), withSignatureImage: true)->signatureDataUri)->toBeNull()
        ->and($pdf)->not->toContain('/Subtype /Image')
        ->and(docPdfText($pdf))->toContain('Disetujui oleh Rina Wijaya');
})->with([
    'berkas tidak ada' => ['companies/signatures/hilang.png', null],
    'isi rusak' => ['companies/signatures/rusak.png', 'bukan-gambar'],
    'keluar folder' => ['../../.env.png', null],
    'ekstensi asing' => ['companies/signatures/ttd.gif', 'GIF89a'],
    'jpg berisi png' => ['companies/signatures/palsu.jpg', fn () => pdfBrandingTransparentPng(20, 20)],
    'lebih dari 2 MB' => ['companies/signatures/besar.png', fn () => pdfBrandingTransparentPng(20, 20) . str_repeat('0', 2_097_152)],
    'svg dengan skrip' => ['companies/signatures/skrip.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
    'svg memuat url luar' => ['companies/signatures/luar.svg', '<svg xmlns="http://www.w3.org/2000/svg"><image href="http://169.254.169.254/latest"/></svg>'],
    'svg lebih dari 256 KB' => ['companies/signatures/besar.svg', fn () => '<svg xmlns="http://www.w3.org/2000/svg"><desc>' . str_repeat('a', 262_144) . '</desc></svg>'],
]);

test('format tanda tangan yang sah disisipkan sebagai data uri', function (string $extension, Closure $bytes, string $mime) {
    $path = "companies/signatures/ttd.{$extension}";
    pdfBrandingStoreSignature($path, $bytes());
    $company = Company::factory()->create(['pdf_signature_path' => $path]);
    $resolver = app(CompanyBrandingResolver::class);

    expect($resolver->resolve($company, withSignatureImage: true)->signatureDataUri)->toStartWith("data:{$mime};base64,")
        ->and($resolver->resolve($company)->signatureDataUri)->toBeNull()
        ->and($resolver->resolve($company, withSigner: true)->signatureDataUri)->toBeNull();
})->with([
    'png' => ['png', fn () => pdfBrandingTransparentPng(400, 160), 'image/png'],
    'jpg' => ['jpg', fn () => UploadedFile::fake()->image('ttd.jpg', 40, 20)->getContent(), 'image/jpeg'],
    'webp menjadi png' => ['webp', fn () => UploadedFile::fake()->image('ttd.webp', 40, 20)->getContent(), 'image/png'],
    'svg' => ['svg', fn () => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 4"><path d="M0 2h10"/></svg>', 'image/svg+xml'],
]);

test('hasil pindai besar diperkecil dengan transparansi utuh, dan yang melewati batas piksel dilewati', function () {
    $company = Company::factory()->create(['pdf_signature_path' => 'companies/signatures/pindai.png']);
    $signature = fn (): ?string => app(CompanyBrandingResolver::class)->resolve($company, withSignatureImage: true)->signatureDataUri;

    pdfBrandingStoreSignature('companies/signatures/pindai.png', pdfBrandingTransparentPng(3000, 1500));
    $fitted = imagecreatefromstring((string) base64_decode(substr((string) $signature(), strlen('data:image/png;base64,')), true));

    expect([imagesx($fitted), imagesy($fitted)])->toBe([800, 400])
        ->and(imagecolorsforindex($fitted, imagecolorat($fitted, 790, 10))['alpha'])->toBe(127)
        ->and(imagecolorsforindex($fitted, imagecolorat($fitted, 400, 200))['alpha'])->toBeLessThan(20);

    // Hanya header yang dibaca: berkas kecil yang mengaku 20000x20000 piksel tidak pernah di-decode.
    $header = 'IHDR' . pack('NNCCCCC', 20000, 20000, 8, 6, 0, 0, 0);
    pdfBrandingStoreSignature('companies/signatures/pindai.png', "\x89PNG\r\n\x1a\n" . pack('N', 13) . $header . pack('N', crc32($header)));

    expect($signature())->toBeNull();
});

test('tanda tangan dibaca dari disk privat tanpa cadangan ke disk publik', function () {
    $company = docPdfDefaultCompany();
    $company->update(['pdf_signer_name' => 'Rina Wijaya', 'pdf_signature_path' => 'companies/signatures/rina.png']);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $document = docPdfDocument('customer-invoices', $branch, ['status' => PDF_BRANDING_ISSUED['customer-invoices']]);
    docPdfActAs($branch);

    BrandingStorage::disk()->put('companies/signatures/rina.png', pdfBrandingTransparentPng(400, 160));
    expect(docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent())->not->toContain('/Subtype /Image');

    pdfBrandingStoreSignature('companies/signatures/rina.png', pdfBrandingTransparentPng(400, 160));
    expect(docPdfGet('customer-invoices', $document->ulid)->assertOk()->getContent())->toContain('/Subtype /Image');
});
