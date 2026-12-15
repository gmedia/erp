<?php

declare(strict_types=1);

namespace App\Mail;

use App\Actions\Uploads\PromoteChunkedUploadAction;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Email keluar untuk kanal omnichannel (T6C-CRM-PR2, #1453).
 * Netral penyedia: pengiriman memakai mailer Laravel yang dikonfigurasi instalasi.
 *
 * Lampiran hanya dibaca dari disk privat purpose `omnichannel_attachment` di bawah
 * prefix folder allowlist; path/file lokal mentah dari klien tidak pernah dipakai (#1489).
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
        $allowedDisk = PromoteChunkedUploadAction::diskFor('omnichannel_attachment');
        $folder = trim((string) config('uploads.purposes.omnichannel_attachment.folder', 'omnichannel/attachments'), '/');

        foreach ($this->attachmentItems as $attachment) {
            if (! is_array($attachment)) {
                continue;
            }

            $disk = $attachment['disk'] ?? null;
            $path = $attachment['path'] ?? null;

            if (
                ! is_string($disk)
                || ! is_string($path)
                || $disk !== $allowedDisk
                || $folder === ''
            ) {
                continue;
            }

            $normalized = ltrim(str_replace('\\', '/', $path), '/');

            if (
                $normalized === ''
                || str_contains($normalized, '..')
                || ! str_starts_with($normalized, $folder . '/')
            ) {
                continue;
            }

            if (! Storage::disk($disk)->exists($normalized)) {
                continue;
            }

            $mailAttachment = Attachment::fromStorageDisk($disk, $normalized);

            if (is_string($attachment['filename'] ?? null) && $attachment['filename'] !== '') {
                $mailAttachment->as($attachment['filename']);
            }

            if (is_string($attachment['mime_type'] ?? null) && $attachment['mime_type'] !== '') {
                $mailAttachment->withMime($attachment['mime_type']);
            }

            $attachments[] = $mailAttachment;
        }

        return $attachments;
    }
}
