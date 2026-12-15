<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email keluar untuk kanal omnichannel (T6C-CRM-PR2, #1453).
 * Netral penyedia: pengiriman memakai mailer Laravel yang dikonfigurasi instalasi.
 */
class OmnichannelOutboundMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<int, mixed>  $attachmentItems
     */
    public function __construct(
        public readonly string $mailSubject,
        public readonly string $bodyText,
        public readonly ?string $fromAddress = null,
        public readonly ?string $fromName = null,
        public readonly array $attachmentItems = [],
    ) {}

    public function envelope(): Envelope
    {
        $envelope = new Envelope(subject: $this->mailSubject);

        if ($this->fromAddress !== null && $this->fromAddress !== '') {
            $envelope->from($this->fromAddress, $this->fromName);
        }

        return $envelope;
    }

    public function content(): Content
    {
        return new Content(htmlString: nl2br(e($this->bodyText)));
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $attachments = [];

        foreach ($this->attachmentItems as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $path = $attachment['path'] ?? $attachment['file'] ?? null;

            if (is_string($path) && $path !== '' && is_file($path)) {
                $attachments[] = Attachment::fromPath($path);
            }
        }

        return $attachments;
    }
}
