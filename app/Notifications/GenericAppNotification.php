<?php

namespace App\Notifications;

use App\Models\Setting;
use App\Support\Mail\OutgoingMailSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class GenericAppNotification extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $eventKey,
        public readonly array $payload,
        public readonly string $targetUrl,
        public readonly string $recipientEmail,
        public readonly string $companyName = '',
    ) {}

    /**
     * Dipanggil worker antrean saat email benar-benar akan dikirim.
     *
     * Worker tidak memuat SMTP dari Pengaturan saat boot, jadi nilainya diterapkan di sini. SMTP yang belum disiapkan
     * pasti gagal, sehingga email dilewati tanpa job gagal; kegagalan SMTP yang sudah disiapkan tetap dilempar.
     */
    public function send($mailer): ?SentMessage
    {
        OutgoingMailSettings::apply();

        if (OutgoingMailSettings::isUnconfiguredSmtp($this->mailer)) {
            Log::warning('notification_email.smtp_not_configured', ['event_key' => $this->eventKey]);

            return null;
        }

        return parent::send($mailer);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            to: [$this->recipientEmail],
            subject: (string) ($this->payload['title'] ?? $this->eventKey),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.generic-notification',
            with: [
                'title' => (string) ($this->payload['title'] ?? $this->eventKey),
                'body' => (string) ($this->payload['body'] ?? ''),
                'url' => $this->targetUrl,
                'companyName' => $this->companyName !== ''
                    ? $this->companyName
                    : (string) (Setting::get('company_name') ?? config('app.name', 'ERP')),
            ],
        );
    }
}
