<?php

use App\Mail\OmnichannelOutboundMail;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Support\Facades\Storage;

uses()->group('crm');

describe('OmnichannelOutboundMail', function () {
    it('menyusun envelope dan konten HTML dengan benar', function () {
        $mail = new OmnichannelOutboundMail(
            mailSubject: 'Balasan Penjualan',
            bodyText: "Halo <b>tim</b>\nBaris kedua",
            fromAddress: 'sales@example.com',
            fromName: 'Tim Penjualan',
        );

        $envelope = $mail->envelope();
        $content = $mail->content();

        expect($envelope->subject)->toBe('Balasan Penjualan')
            ->and($envelope->from?->address)->toBe('sales@example.com')
            ->and($envelope->from?->name)->toBe('Tim Penjualan')
            ->and($content->htmlString)->toContain('&lt;b&gt;tim&lt;/b&gt;')
            ->and($content->htmlString)->toContain('<br />');
    });

    it('menyusun envelope tanpa alamat pengirim', function () {
        $mail = new OmnichannelOutboundMail(
            mailSubject: 'Subjek',
            bodyText: 'Isi',
            fromAddress: '',
        );

        expect($mail->envelope()->from)->toBeNull();
    });

    it('hanya melampirkan descriptor disk/path dalam allowlist dan menolak path lokal mentah', function () {
        config(['filesystems.export_disk' => 'public']);
        Storage::fake('local');
        Storage::disk('local')->put('omnichannel/attachments/test.pdf', 'lampiran');

        $path = tempnam(sys_get_temp_dir(), 'omnichannel-mail-');
        expect($path)->not->toBeFalse();
        file_put_contents($path, 'lampiran');

        try {
            $mail = new OmnichannelOutboundMail(
                mailSubject: 'Lampiran',
                bodyText: 'Terlampir',
                attachmentItems: [
                    [
                        'disk' => 'local',
                        'path' => 'omnichannel/attachments/test.pdf',
                        'filename' => 'laporan.pdf',
                        'mime_type' => 'application/pdf',
                    ],
                    ['path' => $path],
                    ['file' => $path],
                    ['disk' => 'local', 'path' => '../secret.txt'],
                    ['disk' => 'public', 'path' => 'omnichannel/attachments/test.pdf'],
                    'bukan-array',
                    ['disk' => 'local', 'path' => ''],
                    ['disk' => 'local', 'path' => '/tidak-ada/berkas.pdf'],
                    ['disk' => 'local', 'path' => 'omnichannel/attachments/tidak-ada.pdf'],
                ],
            );

            $attachments = $mail->attachments();

            expect($attachments)->toHaveCount(1)
                ->and($attachments[0])->toBeInstanceOf(Attachment::class)
                ->and($attachments[0]->as)->toBe('laporan.pdf')
                ->and($attachments[0]->mime)->toBe('application/pdf');
        } finally {
            @unlink($path);
        }
    });
});
