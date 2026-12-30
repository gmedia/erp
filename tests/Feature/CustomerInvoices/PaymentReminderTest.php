<?php

use App\Actions\CustomerInvoices\SendPaymentRemindersAction;
use App\Mail\BusinessDocumentMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceReminder;
use App\Models\Setting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses(RefreshDatabase::class)->group('customer-invoices');

function reminderBranch(): Branch
{
    return Branch::factory()->create(['company_id' => docPdfDefaultCompany()->id]);
}

/**
 * @param  array<string, mixed>  $header
 */
function reminderInvoice(Branch $branch, int $daysOverdue, array $header = []): CustomerInvoice
{
    return docPdfDocument('customer-invoices', $branch, [
        'status' => 'sent',
        'invoice_date' => Carbon::today()->subDays($daysOverdue + 30)->toDateString(),
        'due_date' => Carbon::today()->subDays($daysOverdue)->toDateString(),
        'amount_received' => '0.00',
        'amount_due' => '999000.00',
        ...$header,
    ]);
}

/**
 * @return array{enabled: bool, can_deliver: bool, sent: int, failed: int, stopped: bool}
 */
function runReminders(): array
{
    return app(SendPaymentRemindersAction::class)->execute();
}

function reminderBreakSmtp(): void
{
    // Lepas Mail::fake() supaya transport SMTP asli mencoba port yang tertutup.
    app()->forgetInstance('mail.manager');
    Mail::clearResolvedInstances();
    Setting::set('mail_host', '127.0.0.1');
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'dokumen@perusahaan.contoh',
        'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1],
    ]);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-30 01:00:00');
    Mail::fake();
    Setting::set('mail_host', 'smtp.example.com');
    Setting::set('mail_from_address', 'dokumen@perusahaan.contoh');
    Setting::set('payment_reminder_enabled', true);
});

afterEach(fn () => Carbon::setTestNow());

test('pengingat nonaktif setelah instalasi dan tidak mengirim apa pun', function () {
    Setting::set('payment_reminder_enabled', false);
    reminderInvoice(reminderBranch(), 40);

    expect(runReminders())->toMatchArray(['enabled' => false, 'sent' => 0]);

    Mail::assertNothingSent();
    expect(CustomerInvoiceReminder::query()->count())->toBe(0);
});

test('migrasi mengisi pengaturan bawaan dalam keadaan nonaktif', function () {
    Setting::query()->where('group', 'payment_reminder')->delete();
    (require database_path('migrations/2027_06_08_000100_create_customer_invoice_reminders_table.php'))->up();

    expect(Setting::getByGroup('payment_reminder'))->toEqualCanonicalizing([
        'payment_reminder_enabled' => false,
        'payment_reminder_days' => '3,14,30',
        'payment_reminder_locale' => 'id',
    ]);
});

test('setiap jenjang dikirim sekali sesuai hari lewat jatuh tempo', function () {
    $invoice = reminderInvoice(reminderBranch(), 0);
    $invoice->customer->update(['email' => 'keuangan@example.com']);
    $sentOn = [];

    foreach (range(0, 35) as $day) {
        Carbon::setTestNow(Carbon::parse('2026-12-30 01:00:00')->addDays($day));

        if (runReminders()['sent'] === 1) {
            $sentOn[] = $day;
        }

        expect(runReminders()['sent'])->toBe(0);
    }

    expect($sentOn)->toBe([3, 14, 30])
        ->and($invoice->reminders()->orderBy('stage')->pluck('days_overdue')->all())->toBe([3, 14, 30])
        ->and($invoice->fresh()->status)->toBe('sent');
    Mail::assertSentCount(3);
});

test('isi email memuat nomor, jatuh tempo, sisa tagihan, dan pdf faktur', function (string $locale, string $subject, string $amountText) {
    Setting::set('payment_reminder_locale', $locale);
    $invoice = reminderInvoice(reminderBranch(), 14, ['status' => 'partially_paid', 'amount_received' => '399000.00', 'amount_due' => '600000.00']);
    $invoice->customer->update(['email' => 'keuangan@example.com']);

    runReminders();

    Mail::assertSent(BusinessDocumentMail::class, function (BusinessDocumentMail $mail) use ($subject, $amountText): bool {
        expect($mail->hasTo('keuangan@example.com'))->toBeTrue()
            ->and($mail->hasSubject($subject))->toBeTrue()
            ->and($mail->render())->toContain('Toko Sumber Rejeki', 'DOC-2026-000123', '16/12/2026', '14', $amountText)
            ->and($mail->attachments())->toHaveCount(1);

        return true;
    });
    expect($invoice->reminders()->sole())
        ->stage->toBe(2)
        ->status->toBe('sent')
        ->amount_due->toBe('600000.00')
        ->recipient_email->toBe('keuangan@example.com')
        ->sent_at->not->toBeNull();
})->with([
    ['id', 'Pengingat pembayaran faktur DOC-2026-000123', 'Sisa tagihannya IDR 600.000,00'],
    ['en', 'Payment reminder for invoice DOC-2026-000123', 'The outstanding balance is IDR 600.000,00'],
]);

test('faktur lama hanya menerima satu email dengan jenjang tertinggi', function () {
    $invoice = reminderInvoice(reminderBranch(), 90);

    expect(runReminders()['sent'])->toBe(1)
        ->and($invoice->reminders()->sole()->stage)->toBe(3);
});

test('faktur yang tidak perlu diingatkan dilewati', function (int $daysOverdue, array $header, ?Closure $prepare = null) {
    $invoice = reminderInvoice(reminderBranch(), $daysOverdue, $header);
    $prepare?->__invoke($invoice);

    expect(runReminders()['sent'])->toBe(0)
        ->and($invoice->reminders()->count())->toBe(0);
    Mail::assertNothingSent();
})->with([
    'belum hari ke-3' => [2, []],
    'belum jatuh tempo' => [-5, []],
    'draf' => [40, ['status' => 'draft']],
    'lunas' => [40, ['status' => 'paid', 'amount_due' => '0.00']],
    'batal' => [40, ['status' => 'cancelled']],
    'tertutup giro' => [40, ['amount_received' => '999000.00', 'amount_due' => '0.00']],
    'pelanggan dikecualikan' => [40, [], fn (CustomerInvoice $invoice) => $invoice->customer->update(['payment_reminders_enabled' => false])],
    'email pelanggan tidak valid' => [40, [], fn (CustomerInvoice $invoice) => $invoice->customer->update(['email' => 'bukan-email'])],
    'perusahaan nonaktif' => [40, [], fn (CustomerInvoice $invoice) => Company::query()->whereKey($invoice->company_id)->update(['is_active' => false])],
]);

test('jatuh tempo yang digeser kontrabon memulai jenjang baru', function () {
    $invoice = reminderInvoice(reminderBranch(), 14);
    expect(runReminders()['sent'])->toBe(1);

    $invoice->update(['due_date' => '2027-01-20']);
    expect(runReminders()['sent'])->toBe(0);

    Carbon::setTestNow('2027-01-23 01:00:00');
    expect(runReminders()['sent'])->toBe(1)
        ->and($invoice->reminders()->orderBy('id')->pluck('stage')->all())->toBe([2, 1]);
});

test('menambah jenjang lebih awal tidak mengulang pengingat yang sudah lewat', function () {
    $invoice = reminderInvoice(reminderBranch(), 30);
    expect(runReminders()['sent'])->toBe(1);

    Setting::set('payment_reminder_days', '10,60');

    expect(runReminders()['sent'])->toBe(0)
        ->and($invoice->reminders()->count())->toBe(1);
});

test('baris yang masih dalam pengiriman tidak dikirim ulang', function () {
    $invoice = reminderInvoice(reminderBranch(), 14);
    runReminders();
    $invoice->reminders()->update(['status' => CustomerInvoiceReminder::STATUS_SENDING, 'sent_at' => null]);

    expect(runReminders()['sent'])->toBe(0);
    Mail::assertSentCount(1);
});

test('pengiriman gagal dicoba lagi paling banyak tiga kali', function () {
    $invoice = reminderInvoice(reminderBranch(), 14);
    reminderBreakSmtp();

    foreach ([1, 2, 3] as $attempt) {
        expect(runReminders())->toMatchArray(['sent' => 0, 'failed' => 1])
            ->and($invoice->reminders()->sole())->status->toBe('failed')->attempts->toBe($attempt)->sent_at->toBeNull();
    }

    expect(runReminders()['failed'])->toBe(0);
});

test('pengingat yang gagal terkirim pada percobaan berikutnya', function () {
    $invoice = reminderInvoice(reminderBranch(), 14);
    runReminders();
    $invoice->reminders()->update(['status' => CustomerInvoiceReminder::STATUS_FAILED, 'sent_at' => null]);

    expect(runReminders()['sent'])->toBe(1)
        ->and($invoice->reminders()->sole())->status->toBe('sent')->attempts->toBe(2);
});

test('pengiriman berhenti setelah lima kegagalan berturut-turut', function () {
    $branch = reminderBranch();
    foreach (range(1, 6) as $number) {
        reminderInvoice($branch, 14, ['invoice_number' => "INV-2026-00000{$number}"]);
    }
    reminderBreakSmtp();

    expect(runReminders())->toMatchArray(['sent' => 0, 'failed' => 5, 'stopped' => true])
        ->and(CustomerInvoiceReminder::query()->count())->toBe(5);
});

test('smtp yang belum diatur tidak mencatat pengingat', function () {
    Setting::set('mail_from_address', 'hello@example.com');
    $invoice = reminderInvoice(reminderBranch(), 14);

    expect(runReminders())->toMatchArray(['can_deliver' => false, 'sent' => 0])
        ->and($invoice->reminders()->count())->toBe(0);
    artisan('payment-reminders:send')->assertFailed();
});

test('dry run menampilkan daftar tanpa mengirim', function () {
    reminderInvoice(reminderBranch(), 14);

    artisan('payment-reminders:send', ['--dry-run' => true])
        ->expectsOutputToContain('Dry run: 1 pengingat akan dikirim.')
        ->assertSuccessful();

    Mail::assertNothingSent();
    expect(CustomerInvoiceReminder::query()->count())->toBe(0);
});

test('perintah dijadwalkan sekali sehari tanpa tumpang tindih', function () {
    $event = collect(app(Schedule::class)->events())
        ->sole(fn ($event): bool => str_contains((string) $event->command, 'payment-reminders:send'));

    expect($event->expression)->toBe('0 1 * * *')
        ->and((bool) $event->withoutOverlapping)->toBeTrue();
});

test('riwayat hanya terbuka untuk pengguna cabang dan izin yang benar', function () {
    $branch = reminderBranch();
    $invoice = reminderInvoice($branch, 14);
    runReminders();
    $url = "/api/customer-invoices/{$invoice->ulid}/reminders";

    getJson($url)->assertUnauthorized();

    docPdfActAs($branch, ['customer']);
    getJson($url)->assertForbidden();

    docPdfActAs(reminderBranch(), ['customer_invoice']);
    getJson($url)->assertNotFound();

    docPdfActAs($branch, ['customer_invoice']);
    getJson($url)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.stage', 2)
        ->assertJsonPath('data.0.days_overdue', 14)
        ->assertJsonPath('data.0.amount_due', '999000.00')
        ->assertJsonPath('data.0.status', 'sent');
});

test('admin menyimpan pengaturan pengingat', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

    putJson('/api/admin-settings', [
        'payment_reminder_enabled' => true,
        'payment_reminder_days' => '7, 21',
        'payment_reminder_locale' => 'en',
    ])->assertOk();

    getJson('/api/admin-settings')
        ->assertOk()
        ->assertJsonPath('settings.payment_reminder.payment_reminder_enabled', true)
        ->assertJsonPath('settings.payment_reminder.payment_reminder_days', '7, 21')
        ->assertJsonPath('settings.payment_reminder.payment_reminder_locale', 'en');
});

test('daftar hari atau bahasa yang tidak valid ditolak', function (string $field, string $value) {
    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']), ['*']);

    putJson('/api/admin-settings', [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'menurun' => ['payment_reminder_days', '14,3'],
    'ganda' => ['payment_reminder_days', '3,3'],
    'nol' => ['payment_reminder_days', '0,3'],
    'negatif' => ['payment_reminder_days', '-3'],
    'bukan angka' => ['payment_reminder_days', 'tiga'],
    'koma berlebih' => ['payment_reminder_days', '3,,14'],
    'lebih dari setahun' => ['payment_reminder_days', '366'],
    'lebih dari lima' => ['payment_reminder_days', '1,2,3,4,5,6'],
    'bahasa lain' => ['payment_reminder_locale', 'fr'],
]);

test('pengecualian pelanggan tersimpan dan tidak berubah bila tidak dikirim', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['customer', 'customer.edit']), ['*']);
    $customer = Customer::factory()->create();
    $url = "/api/customers/{$customer->ulid}";

    getJson($url)->assertOk()->assertJsonPath('data.payment_reminders_enabled', true);
    putJson($url, ['payment_reminders_enabled' => false])->assertOk()->assertJsonPath('data.payment_reminders_enabled', false);
    putJson($url, ['name' => 'PT Sinar Mandiri'])->assertOk()->assertJsonPath('data.payment_reminders_enabled', false);
});
