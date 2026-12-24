<?php

use App\Contracts\PushSender;
use App\Models\ApprovalRequest;
use App\Models\DeviceToken;
use App\Models\Setting;
use App\Models\User;
use App\Notifiables\ApprovalEvent;
use App\Notifications\GenericAppNotification;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Monolog\Handler\TestHandler;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Support\RecordingPushSender;

uses(RefreshDatabase::class)->group('notifications');

const NOTIFICATION_MAIL_RECIPIENT = 'penerima@example.com';
const NOTIFICATION_MAIL_SKIPPED = 'notification_email.smtp_not_configured';

/**
 * Mengganti transport SMTP dengan pencatat, sehingga tidak ada tes yang menyentuh jaringan.
 *
 * @return ArrayObject<int, array{host: string, from: string, to: string}>
 */
function notificationMailFakeSmtp(?Throwable $failure = null): ArrayObject
{
    $attempts = new ArrayObject;

    Mail::extend('smtp', fn (array $config) => new class($attempts, (string) ($config['host'] ?? ''), $failure) extends AbstractTransport
    {
        public function __construct(
            private readonly ArrayObject $attempts,
            private readonly string $host,
            private readonly ?Throwable $failure,
        ) {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            $this->attempts->append([
                'host' => $this->host,
                'from' => $message->getEnvelope()->getSender()->getAddress(),
                'to' => $message->getEnvelope()->getRecipients()[0]->getAddress(),
            ]);

            if ($this->failure !== null) {
                throw $this->failure;
            }
        }

        public function __toString(): string
        {
            return 'fake-smtp';
        }
    });

    return $attempts;
}

/** SMTP dari `.env`; baris pengaturan admin masih memakai host bawaan sehingga tidak menimpanya. */
function notificationMailUseEnvSmtp(string $host, string $from): void
{
    Setting::set('mail_host', '127.0.0.1');
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => $host,
        'mail.mailers.smtp.url' => null,
        'mail.from.address' => $from,
    ]);
}

function notificationMailQueue(): void
{
    Mail::send(new GenericAppNotification(
        eventKey: 'approval.request.created',
        payload: ['title' => 'Persetujuan baru', 'body' => 'Isi rahasia permintaan'],
        targetUrl: '/approvals/1',
        recipientEmail: NOTIFICATION_MAIL_RECIPIENT,
    ));

    expect(DB::table('jobs')->count())->toBe(1);
}

function notificationMailRunWorker(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0, '--tries' => 1]);

    expect(DB::table('jobs')->count())->toBe(0);
}

function notificationMailLog(): TestHandler
{
    return Log::channel('mail_test')->getHandlers()[0];
}

beforeEach(function () {
    config([
        'queue.default' => 'database',
        'logging.channels.mail_test' => ['driver' => 'monolog', 'handler' => TestHandler::class],
        'logging.default' => 'mail_test',
        'mail.mailers.log.channel' => 'mail_test',
    ]);
});

test('smtp yang belum disiapkan dilewati tanpa job gagal dan tanpa membocorkan penerima', function (string $host, string $from) {
    notificationMailUseEnvSmtp($host, $from);
    $attempts = notificationMailFakeSmtp();

    notificationMailQueue();
    notificationMailRunWorker();

    $records = notificationMailLog()->getRecords();

    expect($attempts)->toHaveCount(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($records)->toHaveCount(1)
        ->and($records[0]->level->getName())->toBe('WARNING')
        ->and($records[0]->message)->toBe(NOTIFICATION_MAIL_SKIPPED)
        ->and($records[0]->context)->toBe(['event_key' => 'approval.request.created'])
        ->and(json_encode($records[0]->toArray()))->not->toContain(NOTIFICATION_MAIL_RECIPIENT, 'Persetujuan baru', 'Isi rahasia');
})->with([
    'pengirim bawaan hello@' => ['smtp.example.com', 'hello@example.com'],
    'pengirim bawaan no-reply@' => ['smtp.example.com', 'no-reply@example.com'],
    'pengirim kosong' => ['smtp.example.com', ''],
    'host kosong' => ['', 'erp@perusahaan.contoh'],
]);

test('pengaturan admin yang masih memakai pengirim bawaan juga dilewati', function () {
    $attempts = notificationMailFakeSmtp();
    Setting::set('mail_host', 'smtp.example.com');
    Setting::set('mail_from_address', 'hello@example.com');
    config(['mail.default' => 'smtp']);

    notificationMailQueue();
    notificationMailRunWorker();

    expect($attempts)->toHaveCount(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(notificationMailLog()->hasWarning(NOTIFICATION_MAIL_SKIPPED))->toBeTrue();
});

test('keputusan memakai mailer yang terikat saat email diantrekan, bukan mailer default worker', function () {
    notificationMailUseEnvSmtp('smtp.example.com', 'hello@example.com');
    $attempts = notificationMailFakeSmtp();

    notificationMailQueue();
    config(['mail.default' => 'log']);
    notificationMailRunWorker();

    expect($attempts)->toHaveCount(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(notificationMailLog()->hasWarning(NOTIFICATION_MAIL_SKIPPED))->toBeTrue();
});

test('smtp yang sudah disiapkan mengirim email', function () {
    notificationMailUseEnvSmtp('smtp.example.com', 'erp@perusahaan.contoh');
    $attempts = notificationMailFakeSmtp();

    notificationMailQueue();
    notificationMailRunWorker();

    expect($attempts->getArrayCopy())->toBe([
        ['host' => 'smtp.example.com', 'from' => 'erp@perusahaan.contoh', 'to' => NOTIFICATION_MAIL_RECIPIENT],
    ])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(notificationMailLog()->getRecords())->toBe([]);
});

test('worker yang sudah berjalan memakai pengaturan smtp yang diubah setelahnya', function () {
    notificationMailUseEnvSmtp('lama.example.com', 'lama@perusahaan.contoh');
    $attempts = notificationMailFakeSmtp();

    notificationMailQueue();
    notificationMailRunWorker();

    Setting::set('mail_host', 'baru.example.com');
    Setting::set('mail_from_address', 'baru@perusahaan.contoh');

    notificationMailQueue();
    notificationMailRunWorker();

    expect($attempts->getArrayCopy())->toBe([
        ['host' => 'lama.example.com', 'from' => 'lama@perusahaan.contoh', 'to' => NOTIFICATION_MAIL_RECIPIENT],
        ['host' => 'baru.example.com', 'from' => 'baru@perusahaan.contoh', 'to' => NOTIFICATION_MAIL_RECIPIENT],
    ]);
});

test('mailer array tetap menerima email walau pengirim masih bawaan', function () {
    notificationMailUseEnvSmtp('', 'hello@example.com');
    config(['mail.default' => 'array']);

    notificationMailQueue();
    notificationMailRunWorker();

    $messages = Mail::mailer('array')->getSymfonyTransport()->messages();

    expect($messages)->toHaveCount(1)
        ->and($messages[0]->getEnvelope()->getRecipients()[0]->getAddress())->toBe(NOTIFICATION_MAIL_RECIPIENT)
        ->and(notificationMailLog()->getRecords())->toBe([]);
});

test('mailer log tetap menulis isi email walau pengirim masih bawaan', function () {
    notificationMailUseEnvSmtp('', 'hello@example.com');
    config(['mail.default' => 'log']);

    notificationMailQueue();
    notificationMailRunWorker();

    expect(notificationMailLog()->getRecords())->toHaveCount(1)
        ->and(notificationMailLog()->hasDebugThatContains(NOTIFICATION_MAIL_RECIPIENT))->toBeTrue()
        ->and(notificationMailLog()->hasDebugThatContains('Isi rahasia permintaan'))->toBeTrue();
});

test('kegagalan smtp yang sudah disiapkan tetap menggagalkan job', function () {
    notificationMailUseEnvSmtp('smtp.example.com', 'erp@perusahaan.contoh');
    $attempts = notificationMailFakeSmtp(new TransportException('Koneksi SMTP ditolak'));

    notificationMailQueue();
    notificationMailRunWorker();

    expect($attempts)->toHaveCount(1)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(DB::table('failed_jobs')->value('exception'))->toContain(TransportException::class, 'Koneksi SMTP ditolak')
        ->and(notificationMailLog()->hasErrorRecords())->toBeTrue();
});

test('notifikasi dalam aplikasi dan push tetap terkirim saat email dilewati', function () {
    notificationMailUseEnvSmtp('smtp.example.com', 'hello@example.com');
    config(['queue.default' => 'sync']);
    $attempts = notificationMailFakeSmtp();
    $push = new RecordingPushSender;
    app()->instance(PushSender::class, $push);
    $user = User::factory()->create(['email' => NOTIFICATION_MAIL_RECIPIENT]);
    DeviceToken::factory()->create(['user_id' => $user->id]);

    app(NotificationService::class)->send(new ApprovalEvent(
        'approval.request.created',
        new ApprovalRequest,
        collect([$user]),
        ['title' => 'Persetujuan baru', 'body' => 'Isi rahasia permintaan'],
        '/approvals/1',
    ));

    expect($attempts)->toHaveCount(0)
        ->and(DatabaseNotification::query()->where('data->title', 'Persetujuan baru')->count())->toBe(1)
        ->and($push->sent)->toHaveCount(1)
        ->and(notificationMailLog()->hasWarning(NOTIFICATION_MAIL_SKIPPED))->toBeTrue();
});
