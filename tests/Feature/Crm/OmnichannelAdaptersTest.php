<?php

use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Mail\OmnichannelOutboundMail;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Services\Omnichannel\Adapters\EmailChannelAdapter;
use App\Services\Omnichannel\Adapters\WhatsAppCloudAdapter;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class)->group('crm');

function omnichannelWhatsAppChannel(array $overrides = []): OmnichannelChannel
{
    return OmnichannelChannel::factory()->whatsapp()->create([
        'config' => array_merge([
            'provider' => 'cloud_api',
            'verify_token' => 'verify-token-123',
            'api_version' => 'v20.0',
        ], $overrides['config'] ?? []),
        'credentials' => array_merge([
            'phone_number_id' => '1234567890',
            'access_token' => 'access-token-abc',
        ], $overrides['credentials'] ?? []),
    ]);
}

describe('OmnichannelAdapterManager', function () {
    it('me-resolve adapter berdasarkan channel_type', function () {
        $manager = app(OmnichannelAdapterManager::class);
        $wa = OmnichannelChannel::factory()->whatsapp()->create();
        $email = OmnichannelChannel::factory()->email()->create();

        expect($manager->adapter('whatsapp'))->toBeInstanceOf(WhatsAppCloudAdapter::class)
            ->and($manager->adapter('email'))->toBeInstanceOf(EmailChannelAdapter::class)
            ->and($manager->forChannel($wa))->toBeInstanceOf(WhatsAppCloudAdapter::class)
            ->and($manager->forChannel($email))->toBeInstanceOf(EmailChannelAdapter::class)
            ->and($manager->has('whatsapp'))->toBeTrue()
            ->and($manager->names())->toContain('whatsapp', 'email');
    });

    it('menolak channel_type yang tidak dikenal', function () {
        expect(fn () => app(OmnichannelAdapterManager::class)->adapter('sms'))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('WhatsAppCloudAdapter', function () {
    it('memverifikasi webhook GET hub.mode, verify_token, dan challenge', function () {
        $channel = omnichannelWhatsAppChannel();
        $adapter = new WhatsAppCloudAdapter;

        $valid = HttpRequest::create(
            '/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-token-123&hub.challenge=challenge-xyz',
            'GET',
        );
        $invalid = HttpRequest::create(
            '/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=salah&hub.challenge=challenge-xyz',
            'GET',
        );

        expect($adapter->verifyWebhook($valid, $channel))->toBeTrue()
            ->and($adapter->webhookChallenge($valid, $channel))->toBe('challenge-xyz')
            ->and($adapter->verifyWebhook($invalid, $channel))->toBeFalse()
            ->and($adapter->webhookChallenge($invalid, $channel))->toBeNull();
    });

    it('memverifikasi tanda tangan POST X-Hub-Signature-256 bila app_secret tersedia', function () {
        $channel = omnichannelWhatsAppChannel(['config' => ['app_secret' => 'secret-abc']]);
        $adapter = new WhatsAppCloudAdapter;
        $body = json_encode(['object' => 'whatsapp_business_account'], JSON_THROW_ON_ERROR);
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'secret-abc');

        $valid = HttpRequest::create('/webhooks/whatsapp', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature,
        ], $body);
        $invalid = HttpRequest::create('/webhooks/whatsapp', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=deadbeef',
        ], $body);

        expect($adapter->verifyWebhook($valid, $channel))->toBeTrue()
            ->and($adapter->verifyWebhook($invalid, $channel))->toBeFalse();
    });

    it('mem-parse pesan teks dan media WhatsApp menjadi DTO kanonis', function () {
        $adapter = new WhatsAppCloudAdapter;
        $payload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'metadata' => [
                            'display_phone_number' => '628111111111',
                            'phone_number_id' => '1234567890',
                        ],
                        'contacts' => [[
                            'profile' => ['name' => 'Budi Santoso'],
                            'wa_id' => '6281234567890',
                        ]],
                        'messages' => [
                            [
                                'from' => '6281234567890',
                                'id' => 'wamid.text-1',
                                'timestamp' => '1700000000',
                                'type' => 'text',
                                'text' => ['body' => 'Halo, minta penawaran'],
                            ],
                            [
                                'from' => '6281234567890',
                                'id' => 'wamid.image-1',
                                'timestamp' => '1700000060',
                                'type' => 'image',
                                'image' => [
                                    'id' => 'media-123',
                                    'mime_type' => 'image/jpeg',
                                    'caption' => 'Foto produk',
                                    'sha256' => 'abc123',
                                ],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];

        $messages = $adapter->parseInbound($payload);

        expect($messages)->toHaveCount(2)
            ->and($messages[0]->externalMessageId)->toBe('wamid.text-1')
            ->and($messages[0]->contactHandle)->toBe('6281234567890')
            ->and($messages[0]->contactName)->toBe('Budi Santoso')
            ->and($messages[0]->body)->toBe('Halo, minta penawaran')
            ->and($messages[0]->phone)->toBe('6281234567890')
            ->and($messages[0]->sentAt?->toDateTimeString())->toBe(Carbon::createFromTimestampUTC(1700000000)->toDateTimeString())
            ->and($messages[0]->metadata['phone_number_id'])->toBe('1234567890')
            ->and($messages[1]->body)->toBe('Foto produk')
            ->and($messages[1]->attachments)->toHaveCount(1)
            ->and($messages[1]->attachments[0]['type'])->toBe('image')
            ->and($messages[1]->attachments[0]['id'])->toBe('media-123')
            ->and($messages[1]->attachments[0]['mime_type'])->toBe('image/jpeg');
    });

    it('mengirim pesan teks lewat Graph API dengan kredensial kanal', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.outbound-1']],
            ], 200),
        ]);

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $adapter = new WhatsAppCloudAdapter;

        $result = $adapter->sendMessage($channel, $conversation, 'Halo dari ERP');

        expect($result['external_message_id'])->toBe('wamid.outbound-1')
            ->and($result['status'])->toBe('sent');

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return $request->url() === 'https://graph.facebook.com/v20.0/1234567890/messages'
                && $request->hasHeader('Authorization', 'Bearer access-token-abc')
                && ($data['messaging_product'] ?? null) === 'whatsapp'
                && ($data['to'] ?? null) === '6281234567890'
                && ($data['type'] ?? null) === 'text'
                && ($data['text']['body'] ?? null) === 'Halo dari ERP';
        });
    });

    it('melempar OmnichannelAdapterException saat Graph API gagal', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid token']], 401),
        ]);

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create();

        expect(fn () => (new WhatsAppCloudAdapter)->sendMessage($channel, $conversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class);
    });

    it('menguji koneksi WhatsApp lewat Graph API', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['id' => '1234567890'], 200),
        ]);

        $channel = omnichannelWhatsAppChannel();
        $adapter = new WhatsAppCloudAdapter;

        expect($adapter->testConnection($channel))->toBeTrue();
    });

    it('mengembalikan false saat uji koneksi WhatsApp gagal', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $channel = omnichannelWhatsAppChannel();
        $adapter = new WhatsAppCloudAdapter;

        expect($adapter->testConnection($channel))->toBeFalse();
    });
});

describe('EmailChannelAdapter', function () {
    it('mem-parse payload email generik menjadi DTO kanonis', function () {
        $adapter = new EmailChannelAdapter;
        $messages = $adapter->parseInbound([
            'from' => 'Budi Santoso <budi@example.com>',
            'to' => ['sales@example.com'],
            'subject' => 'Permintaan penawaran',
            'text' => 'Mohon kirim penawaran produk.',
            'message-id' => '<msg-001@example.com>',
            'date' => '2027-03-03T10:00:00+00:00',
            'attachments' => [
                ['filename' => 'penawaran.pdf', 'content_type' => 'application/pdf', 'size' => 2048],
            ],
        ]);

        expect($messages)->toHaveCount(1)
            ->and($messages[0]->externalMessageId)->toBe('<msg-001@example.com>')
            ->and($messages[0]->contactHandle)->toBe('budi@example.com')
            ->and($messages[0]->contactName)->toBe('Budi Santoso')
            ->and($messages[0]->email)->toBe('budi@example.com')
            ->and($messages[0]->body)->toBe('Mohon kirim penawaran produk.')
            ->and($messages[0]->metadata['subject'])->toBe('Permintaan penawaran')
            ->and($messages[0]->metadata['to'])->toBe(['sales@example.com'])
            ->and($messages[0]->attachments[0]['filename'])->toBe('penawaran.pdf')
            ->and($messages[0]->attachments[0]['mime_type'])->toBe('application/pdf');
    });

    it('menggunakan teks dari HTML bila body teks kosong', function () {
        $adapter = new EmailChannelAdapter;
        $messages = $adapter->parseInbound([
            'from' => 'customer@example.com',
            'subject' => 'Halo',
            'html' => '<p>Halo <strong>tim</strong>,</p><p>Mohon info stok.</p>',
            'message_id' => 'msg-html-1',
        ]);

        expect($messages)->toHaveCount(1)
            ->and($messages[0]->body)->toContain('Halo tim,')
            ->and($messages[0]->body)->toContain('Mohon info stok.');
    });

    it('mengirim email keluar memakai Laravel Mail', function () {
        Mail::fake();
        $channel = OmnichannelChannel::factory()->email()->create([
            'config' => ['folder' => 'INBOX', 'from_address' => 'sales@example.com', 'default_subject' => 'Balasan Penjualan'],
        ]);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);
        $adapter = new EmailChannelAdapter;

        $result = $adapter->sendMessage($channel, $conversation, 'Terima kasih atas pertanyaannya.');

        expect($result['status'])->toBe('sent')
            ->and($result['external_message_id'])->toBeString()->not->toBe('');

        Mail::assertSent(OmnichannelOutboundMail::class, function (OmnichannelOutboundMail $mail): bool {
            return $mail->mailSubject === 'Balasan Penjualan'
                && $mail->bodyText === 'Terima kasih atas pertanyaannya.'
                && $mail->fromAddress === 'sales@example.com';
        });
    });

    it('menguji koneksi email dari kredensial kanal', function () {
        $adapter = new EmailChannelAdapter;
        $channel = OmnichannelChannel::factory()->email()->create();

        expect($adapter->testConnection($channel))->toBeTrue()
            ->and($adapter->testConnection(OmnichannelChannel::factory()->email()->create([
                'credentials' => [],
                'config' => [],
            ])))->toBeFalse();
    });
});
