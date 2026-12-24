<?php

use App\Mail\BusinessDocumentMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses(RefreshDatabase::class)->group('document-pdf');

const DOC_EMAIL_RESOURCES = [
    'sales-quotations' => 'sales_quotation',
    'customer-invoices' => 'customer_invoice',
    'purchase-orders' => 'purchase_order',
];

const DOC_EMAIL_PASSWORD = 'rahasia-smtp-9f3k';

dataset('emailable documents', array_keys(DOC_EMAIL_RESOURCES));

function docEmailConfigureSmtp(string $host = 'smtp.example.com', string $from = 'dokumen@perusahaan.contoh'): void
{
    Setting::set('mail_host', $host);
    Setting::set('mail_port', '587');
    Setting::set('mail_username', 'pengirim-dokumen');
    Setting::set('mail_password', DOC_EMAIL_PASSWORD);
    Setting::set('mail_from_address', $from);
    Setting::set('mail_from_name', 'Bagian Dokumen');
}

function docEmailBranch(): Branch
{
    return Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
}

/**
 * @return list<string>
 */
function docEmailEditor(string $resource): array
{
    return [DOC_EMAIL_RESOURCES[$resource], DOC_EMAIL_RESOURCES[$resource] . '.edit'];
}

/**
 * @param  array<string, mixed>  $payload
 */
function docEmailPost(string $resource, string $ulid, array $payload = ['to' => 'pembeli@example.com'], string $locale = 'id'): TestResponse
{
    return postJson("/api/{$resource}/{$ulid}/send-email", $payload, ['X-Locale' => $locale]);
}

function docEmailAttachment(BusinessDocumentMail $mail): array
{
    [$attachment] = $mail->attachments();

    return [
        'name' => $attachment->as,
        'mime' => $attachment->mime,
        'content' => $attachment->attachWith(fn (string $path) => null, fn (Closure $data) => $data()),
    ];
}

beforeEach(function () {
    Mail::fake();
});

test('email terkirim ke penerima dan cc dengan pdf dokumen terlampir', function (string $resource) {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $document = docPdfDocument($resource, $branch);
    docPdfActAs($branch, docEmailEditor($resource));

    docEmailPost($resource, $document->ulid, [
        'to' => 'pembeli@example.com',
        'cc' => ['keuangan@example.com', 'gudang@example.com'],
        'subject' => 'Dokumen Desember',
        'message' => 'Mohon diperiksa.',
    ])->assertOk()->assertJsonPath('message', 'Email terkirim ke pembeli@example.com.');

    Mail::assertSentCount(1);
    Mail::assertSent(BusinessDocumentMail::class, function (BusinessDocumentMail $mail): bool {
        $attachment = docEmailAttachment($mail);

        expect($mail->hasTo('pembeli@example.com'))->toBeTrue()
            ->and($mail->hasCc('keuangan@example.com'))->toBeTrue()
            ->and($mail->hasCc('gudang@example.com'))->toBeTrue()
            ->and($mail->hasSubject('Dokumen Desember'))->toBeTrue()
            ->and($mail->render())->toContain('Mohon diperiksa.', 'PT Maju Contoh Bersama', 'DOC-2026-000123')
            ->and($attachment['name'])->toBe('DOC-2026-000123.pdf')
            ->and($attachment['mime'])->toBe('application/pdf')
            ->and($attachment['content'])->toStartWith('%PDF-')
            // Dokumen yang sama dengan unduhan: kop, nomor, pihak, dan total.
            ->and(docPdfText($attachment['content']))
            ->toContain('PT Maju Contoh Bersama', 'DOC-2026-000123', 'Toko Sumber Rejeki', 'IDR 999.000,00');

        return true;
    });
})->with('emailable documents');

test('subjek dan pesan standar mengikuti bahasa pengguna', function (string $locale, string $subject, string $message) {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $document = docPdfDocument('customer-invoices', $branch);
    docPdfActAs($branch, docEmailEditor('customer-invoices'));

    docEmailPost('customer-invoices', $document->ulid, ['to' => 'pembeli@example.com', 'subject' => '', 'message' => null], $locale)->assertOk();

    Mail::assertSent(BusinessDocumentMail::class, fn (BusinessDocumentMail $mail): bool => $mail->hasSubject($subject)
        && str_contains($mail->render(), $message));
})->with([
    ['id', 'Faktur DOC-2026-000123 dari PT Maju Contoh Bersama', 'Terlampir Faktur DOC-2026-000123 dari PT Maju Contoh Bersama dalam format PDF.'],
    ['en', 'Invoice DOC-2026-000123 from PT Maju Contoh Bersama', 'Please find Invoice DOC-2026-000123 from PT Maju Contoh Bersama attached as a PDF.'],
]);

test('isi email di-escape dan tidak ditafsirkan sebagai markdown', function () {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $branch->company->update(['name' => 'PT <b>Contoh</b>']);
    $document = docPdfDocument('purchase-orders', $branch);
    docPdfActAs($branch, docEmailEditor('purchase-orders'));

    docEmailPost('purchase-orders', $document->ulid, [
        'to' => 'pemasok@example.com',
        'subject' => "Pesanan\r\nBcc: korban@example.com",
        'message' => "<script>alert(1)</script>\n[klik](https://jahat.example.com) {{ config('app.key') }}",
    ])->assertOk();

    Mail::assertSent(BusinessDocumentMail::class, function (BusinessDocumentMail $mail): bool {
        expect($mail->render())
            ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;', 'PT &lt;b&gt;Contoh&lt;/b&gt;', '[klik](https://jahat.example.com)', '{{ config(')
            ->not->toContain('<script>')
            ->not->toContain('<b>')
            ->not->toContain('<a ')
            ->and($mail->hasSubject('Pesanan Bcc: korban@example.com'))->toBeTrue()
            ->and($mail->hasBcc('korban@example.com'))->toBeFalse();

        return true;
    });
});

test('pengiriman dicatat di audit log tanpa rahasia dan tanpa isi pesan', function (string $resource) {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $document = docPdfDocument($resource, $branch);
    $status = $document->status;
    $user = docPdfActAs($branch, docEmailEditor($resource));
    Activity::query()->delete();

    docEmailPost($resource, $document->ulid, [
        'to' => 'pembeli@example.com',
        'cc' => ['keuangan@example.com'],
        'message' => 'Catatan pribadi',
    ])->assertOk();

    $activity = Activity::query()->sole();
    expect($activity->event)->toBe('emailed')
        ->and($activity->log_name)->toBe('document_email')
        ->and($activity->subject->is($document))->toBeTrue()
        ->and($activity->causer->is($user))->toBeTrue()
        ->and($activity->getAttribute('company_id'))->toBe($branch->company_id)
        ->and($activity->attribute_changes->all())->toBe(['attributes' => [
            'document_number' => 'DOC-2026-000123',
            'to' => 'pembeli@example.com',
            'cc' => 'keuangan@example.com',
        ]])
        ->and(json_encode($activity->getAttributes()))
        ->not->toContain(DOC_EMAIL_PASSWORD)
        ->not->toContain('pengirim-dokumen')
        ->not->toContain('Catatan pribadi')
        // Mengirim email tidak mengubah status dokumen.
        ->and($document->fresh()->status)->toBe($status);
})->with('emailable documents');

test('mengirim butuh izin edit, bukan hanya izin lihat', function (string $resource) {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $document = docPdfDocument($resource, $branch);

    docEmailPost($resource, $document->ulid)->assertUnauthorized();

    docPdfActAs($branch, [DOC_EMAIL_RESOURCES[$resource]]);
    docEmailPost($resource, $document->ulid)->assertForbidden();

    Mail::assertNothingSent();
})->with('emailable documents');

test('dokumen perusahaan atau cabang lain ditolak sebelum payload divalidasi', function (string $resource) {
    docEmailConfigureSmtp();
    $own = docEmailBranch();
    $otherBranch = docPdfDocument($resource, docEmailBranch());
    docPdfActAs($own, docEmailEditor($resource));

    docEmailPost($resource, $otherBranch->ulid)->assertNotFound();
    docEmailPost($resource, $otherBranch->ulid, ['to' => 'bukan-email'])->assertNotFound();

    $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $otherBranch->delete();
    $foreign = docPdfDocument($resource, $foreignBranch);
    docPdfActAs($own, [...docEmailEditor($resource), 'view_all_branches']);
    expect(docEmailPost($resource, $foreign->ulid, ['to' => 'bukan-email'])->status())->toBeIn([403, 404]);

    Mail::assertNothingSent();
})->with('emailable documents');

test('smtp yang belum diatur dijawab 422 yang jelas', function (Closure $configure) {
    $configure();
    $branch = docEmailBranch();
    $document = docPdfDocument('customer-invoices', $branch);
    docPdfActAs($branch, docEmailEditor('customer-invoices'));

    docEmailPost('customer-invoices', $document->ulid)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'document_email.smtp_not_configured')
        ->assertJsonPath('message', 'Email keluar belum diatur. Minta administrator mengisi host SMTP dan alamat pengirim di Pengaturan.');

    Mail::assertNothingSent();
    expect(Activity::query()->where('event', 'emailed')->exists())->toBeFalse();
})->with([
    'nilai bawaan migrasi' => [fn () => null],
    'host loopback' => [fn () => docEmailConfigureSmtp(host: 'localhost')],
    'alamat pengirim bawaan' => [fn () => docEmailConfigureSmtp(from: 'hello@example.com')],
    'alamat pengirim bawaan env produksi' => [fn () => docEmailConfigureSmtp(from: 'no-reply@example.com')],
    'alamat pengirim bawaan dengan huruf besar dan spasi' => [fn () => docEmailConfigureSmtp(from: ' No-Reply@Example.COM ')],
]);

test('server smtp yang gagal dijawab 422 tanpa membocorkan host atau kredensial', function () {
    // Lepas Mail::fake() supaya transport SMTP asli mencoba port yang tertutup.
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstances();
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'dokumen@perusahaan.contoh',
        'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'username' => 'pengirim-dokumen', 'password' => DOC_EMAIL_PASSWORD],
    ]);
    $branch = docEmailBranch();
    $document = docPdfDocument('customer-invoices', $branch);
    docPdfActAs($branch, docEmailEditor('customer-invoices'));

    $response = docEmailPost('customer-invoices', $document->ulid)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'document_email.send_failed');

    expect($response->getContent())
        ->not->toContain('127.0.0.1')
        ->not->toContain('pengirim-dokumen')
        ->not->toContain(DOC_EMAIL_PASSWORD)
        ->and(Activity::query()->where('event', 'emailed')->exists())->toBeFalse();
});

test('payload tidak sah ditolak 422', function (array $payload, string $field) {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $document = docPdfDocument('sales-quotations', $branch);
    docPdfActAs($branch, docEmailEditor('sales-quotations'));

    docEmailPost('sales-quotations', $document->ulid, $payload)->assertStatus(422)->assertJsonValidationErrors($field);

    Mail::assertNothingSent();
})->with([
    'tanpa penerima' => [[], 'to'],
    'penerima bukan email' => [['to' => 'bukan-email'], 'to'],
    'penerima berupa array' => [['to' => ['a@example.com']], 'to'],
    'header diselipkan ke penerima' => [['to' => "a@example.com\r\nBcc: b@example.com"], 'to'],
    'cc bukan email' => [['to' => 'a@example.com', 'cc' => ['b@example.com', 'salah']], 'cc.1'],
    'cc lebih dari lima' => [['to' => 'a@example.com', 'cc' => array_map(fn (int $n): string => "cc{$n}@example.com", range(1, 6))], 'cc'],
    'subjek terlalu panjang' => [['to' => 'a@example.com', 'subject' => str_repeat('a', 151)], 'subject'],
    'pesan terlalu panjang' => [['to' => 'a@example.com', 'message' => str_repeat('a', 5001)], 'message'],
]);

test('batas sepuluh email per menit dihitung bersama untuk semua jenis dokumen', function () {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $quotation = docPdfDocument('sales-quotations', $branch);
    $invoice = docPdfDocument('customer-invoices', $branch);
    docPdfActAs($branch, [...docEmailEditor('sales-quotations'), ...docEmailEditor('customer-invoices')]);

    foreach (range(1, 10) as $attempt) {
        docEmailPost('sales-quotations', $quotation->ulid, ['to' => 'bukan-email'])->assertStatus(422);
    }

    docEmailPost('customer-invoices', $invoice->ulid)->assertTooManyRequests();
    Mail::assertNothingSent();
});

test('penawaran draf boleh dikirim dan pdf-nya menampilkan status draf', function () {
    docEmailConfigureSmtp();
    $branch = docEmailBranch();
    $document = docPdfDocument('sales-quotations', $branch, ['status' => 'draft']);
    docPdfActAs($branch, docEmailEditor('sales-quotations'));

    docEmailPost('sales-quotations', $document->ulid)->assertOk();

    Mail::assertSent(BusinessDocumentMail::class, fn (BusinessDocumentMail $mail): bool => str_contains(
        docPdfText(docEmailAttachment($mail)['content']),
        'Status Draf',
    ));
});

test('detail dokumen menyertakan email pihak untuk mengisi penerima', function (string $resource, string $party) {
    $branch = docEmailBranch();
    $document = docPdfDocument($resource, $branch);
    $document->{$party}->update(['email' => 'kontak@example.com']);
    docPdfActAs($branch, [DOC_EMAIL_RESOURCES[$resource]]);

    getJson("/api/{$resource}/{$document->ulid}")->assertOk()->assertJsonPath("data.{$party}.email", 'kontak@example.com');
})->with([
    ['sales-quotations', 'customer'],
    ['customer-invoices', 'customer'],
    ['purchase-orders', 'supplier'],
]);
