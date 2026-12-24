<?php

declare(strict_types=1);

namespace App\Actions\DocumentEmails;

use App\Actions\DocumentPdf\ExportBusinessDocumentPdfAction;
use App\DTOs\Pdf\RenderedDocument;
use App\Exceptions\ApiErrorException;
use App\Mail\BusinessDocumentMail;
use App\Models\CustomerInvoice;
use App\Models\PurchaseOrder;
use App\Models\SalesQuotation;
use App\Models\User;
use App\Support\Mail\OutgoingMailSettings;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\ExceptionInterface as MailerException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Mengirim PDF dokumen ke pelanggan atau pemasok lewat SMTP dari Pengaturan (#2050).
 *
 * Pengiriman dilakukan langsung di dalam request: worker antrean tidak memuat SMTP tersebut, dan pengguna perlu tahu saat
 * itu juga bila gagal. Status dokumen tidak berubah. Pemanggil wajib sudah memeriksa izin, perusahaan, dan cabang.
 */
final class SendBusinessDocumentEmailAction
{
    /** Server SMTP yang mati tidak boleh menahan worker web selama batas bawaan PHP (60 detik). */
    private const SMTP_TIMEOUT_SECONDS = 20;

    public function __construct(private readonly ExportBusinessDocumentPdfAction $exportPdf) {}

    /**
     * @param  array{to: string, cc?: list<string>|null, subject?: string|null, message?: string|null}  $input
     */
    public function execute(SalesQuotation|CustomerInvoice|PurchaseOrder $document, array $input, ?User $sender): void
    {
        config(['mail.mailers.smtp.timeout' => self::SMTP_TIMEOUT_SECONDS]);
        OutgoingMailSettings::apply();

        if (! OutgoingMailSettings::canDeliver()) {
            throw ApiErrorException::translated(422, 'document_email.smtp_not_configured', 'document_email.smtp_not_configured');
        }

        $pdf = $this->exportPdf->execute($document);
        $cc = $input['cc'] ?? [];
        $subject = Str::squish((string) ($input['subject'] ?? ''));
        $message = trim((string) ($input['message'] ?? ''));

        try {
            Mail::to($input['to'])->cc($cc)->send(new BusinessDocumentMail(
                document: $pdf,
                mailSubject: $subject !== '' ? $subject : $this->standardText('document_email.default_subject', $pdf),
                messageText: $message !== '' ? $message : $this->standardText('document_email.default_message', $pdf),
            ));
        } catch (MailerException|RfcComplianceException $exception) {
            // Hanya pesannya: jejak lengkap exception SMTP bisa memuat argumen berisi kredensial.
            Log::warning('document_email.send_failed', [
                'document_number' => $pdf->number,
                'exception' => $exception::class,
                'reason' => $exception->getMessage(),
            ]);

            throw ApiErrorException::translated(422, 'document_email.send_failed', 'document_email.send_failed');
        }

        // `withChanges` membuat penerima terlihat di detail Audit Log; isi pesan tidak dicatat.
        activity('document_email')
            ->performedOn($document)
            ->causedBy($sender)
            ->event('emailed')
            ->withChanges(['attributes' => [
                'document_number' => $pdf->number,
                'to' => $input['to'],
                'cc' => implode(', ', $cc),
            ]])
            ->log('document_email.sent');
    }

    private function standardText(string $key, RenderedDocument $pdf): string
    {
        return __($key, [
            'document' => $pdf->title,
            'number' => $pdf->number,
            'company' => $pdf->companyName,
        ]);
    }
}
