<?php

use App\Mail\OmnichannelOutboundMail;
use Illuminate\Mail\Mailables\Attachment;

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

    it('melampirkan hanya berkas yang ada dan valid', function () {
        $path = tempnam(sys_get_temp_dir(), 'omnichannel-mail-');
        expect($path)->not->toBeFalse();
        file_put_contents($path, 'lampiran');

        try {
            $mail = new OmnichannelOutboundMail(
                mailSubject: 'Lampiran',
                bodyText: 'Terlampir',
                attachmentItems: [
                    ['path' => $path],
                    ['file' => $path],
                    'bukan-array',
                    ['path' => ''],
                    ['path' => '/tidak-ada/berkas.pdf'],
                    ['file' => 123],
                ],
            );

            $attachments = $mail->attachments();

            expect($attachments)->toHaveCount(2)
                ->and($attachments[0])->toBeInstanceOf(Attachment::class)
                ->and($attachments[1])->toBeInstanceOf(Attachment::class);
        } finally {
            @unlink($path);
        }
    });
});
