<?php

declare(strict_types=1);

namespace App\Mail;

use App\DTOs\Pdf\RenderedDocument;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Email dokumen bisnis dengan PDF ber-kop terlampir (#2050).
 *
 * Sengaja tanpa Queueable: worker antrean berjalan di konsol dan tidak memuat SMTP dari Pengaturan admin.
 */
final class BusinessDocumentMail extends Mailable
{
    public function __construct(
        private readonly RenderedDocument $document,
        private readonly string $mailSubject,
        private readonly string $messageText,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.business-document',
            with: [
                'locale' => app()->getLocale(),
                'companyName' => $this->document->companyName,
                'title' => $this->document->title,
                'number' => $this->document->number,
                'messageLines' => preg_split('/\r\n|\r|\n/', $this->messageText) ?: [],
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn (): string => $this->document->content, $this->document->filename)
                ->withMime('application/pdf'),
        ];
    }
}
