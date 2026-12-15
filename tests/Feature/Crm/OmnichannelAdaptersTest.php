<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Mail\OmnichannelOutboundMail;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Services\Omnichannel\Adapters\EmailChannelAdapter;
use App\Services\Omnichannel\Adapters\WhatsAppCloudAdapter;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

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

    it('mendaftarkan adapter runtime lewat extend dan alias resolusi', function () {
        $manager = new OmnichannelAdapterManager(app());
        $fake = new class implements OmnichannelChannelAdapter
        {
            public function verifyWebhook(HttpRequest $request, OmnichannelChannel $channel): bool
            {
                return true;
            }

            public function parseInbound(array $payload): array
            {
                return [];
            }

            public function sendMessage(
                OmnichannelChannel $channel,
                OmnichannelConversation $conversation,
                string $body,
                array $attachments = [],
            ): array {
                return ['external_message_id' => null, 'sent_at' => Carbon::now(), 'status' => 'sent'];
            }

            public function testConnection(OmnichannelChannel $channel): bool
            {
                return true;
            }
        };

        $returned = $manager->extend('sms', fn (Container $container): OmnichannelChannelAdapter => $fake);

        expect($returned)->toBe($manager)
            ->and($manager->has('sms'))->toBeTrue()
            ->and($manager->adapter('sms'))->toBe($fake)
            ->and($manager->driver('whatsapp'))->toBeInstanceOf(WhatsAppCloudAdapter::class)
            ->and($manager->resolve('email'))->toBeInstanceOf(EmailChannelAdapter::class)
            ->and($manager->forType('whatsapp'))->toBeInstanceOf(WhatsAppCloudAdapter::class)
            ->and($manager->forChannelType('email'))->toBeInstanceOf(EmailChannelAdapter::class)
            ->and($manager->resolveAdapter('whatsapp'))->toBeInstanceOf(WhatsAppCloudAdapter::class)
            ->and($manager->names())->toContain('sms');
    });

    it('menolak resolver yang tidak menghasilkan adapter', function () {
        $manager = new OmnichannelAdapterManager(app());
        $manager->extend('custom', fn (): string => stdClass::class);

        expect(fn () => $manager->adapter('custom'))
            ->toThrow(LogicException::class, 'must implement');
    });

    it('me-resolve adapter dari config omnichannel.adapters', function () {
        config(['omnichannel.adapters' => [
            'whatsapp' => WhatsAppCloudAdapter::class,
            'email' => EmailChannelAdapter::class,
            'sms' => '',
            'fax' => 123,
        ]]);

        $manager = new OmnichannelAdapterManager(app());

        expect($manager->names())->toContain('whatsapp', 'email', 'sms', 'fax')
            ->and($manager->adapter('whatsapp'))->toBeInstanceOf(WhatsAppCloudAdapter::class)
            ->and($manager->has('sms'))->toBeFalse()
            ->and($manager->has('fax'))->toBeFalse();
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

    it('mengenali channelType whatsapp dan menolak webhook tanpa app_secret atau tanda tangan', function () {
        $adapter = new WhatsAppCloudAdapter;
        expect($adapter->channelType())->toBe(OmnichannelChannel::TYPE_WHATSAPP);

        $channel = omnichannelWhatsAppChannel();
        $unsubscribe = HttpRequest::create(
            '/webhooks/whatsapp?hub.mode=unsubscribe&hub.verify_token=verify-token-123',
            'GET',
        );
        $tokenOnly = HttpRequest::create(
            '/webhooks/whatsapp?hub_verify_token=verify-token-123&hub_challenge=abc',
            'GET',
        );
        $plain = HttpRequest::create('/webhooks/whatsapp', 'POST');

        expect($adapter->verifyWebhook($unsubscribe, $channel))->toBeFalse()
            ->and($adapter->verifyWebhook($tokenOnly, $channel))->toBeTrue()
            ->and($adapter->webhookChallenge($tokenOnly, $channel))->toBe('abc')
            ->and($adapter->verifyWebhook($plain, $channel))->toBeFalse();

        $channelWithoutToken = omnichannelWhatsAppChannel(['config' => ['verify_token' => null]]);
        expect($adapter->verifyWebhook($tokenOnly, $channelWithoutToken))->toBeFalse();

        $secretChannel = omnichannelWhatsAppChannel(['config' => ['app_secret' => 'secret-abc']]);
        $missingSignature = HttpRequest::create(
            '/webhooks/whatsapp',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            '{}',
        );
        expect($adapter->verifyWebhook($missingSignature, $secretChannel))->toBeFalse();
    });

    it('menolak metode webhook tidak didukung, GET tanpa token, dan POST dengan query hub.*', function () {
        $channel = omnichannelWhatsAppChannel(['config' => ['app_secret' => 'secret-abc']]);
        $adapter = new WhatsAppCloudAdapter;

        $put = HttpRequest::create('/webhooks/whatsapp', 'PUT');
        $getWithoutToken = HttpRequest::create(
            '/webhooks/whatsapp?hub.mode=subscribe&hub.challenge=abc',
            'GET',
        );
        $emptySignature = 'sha256=' . hash_hmac('sha256', '', 'secret-abc');
        $postHubToken = HttpRequest::create('/webhooks/whatsapp?hub.verify_token=verify-token-123', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $emptySignature,
        ], '');
        $postHubChallenge = HttpRequest::create('/webhooks/whatsapp?hub.challenge=abc', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $emptySignature,
        ], '');

        expect($adapter->verifyWebhook($put, $channel))->toBeFalse()
            ->and($adapter->webhookChallenge($put, $channel))->toBeNull()
            ->and($adapter->verifyWebhook($getWithoutToken, $channel))->toBeFalse()
            ->and($adapter->verifyWebhook($postHubToken, $channel))->toBeFalse()
            ->and($adapter->verifyWebhook($postHubChallenge, $channel))->toBeFalse();
    });

    it('menangani payload WhatsApp tidak lengkap dan tipe pesan lain', function () {
        $adapter = new WhatsAppCloudAdapter;

        expect($adapter->parseInbound([]))->toBe([])
            ->and($adapter->parseInbound(['entry' => 'invalid']))->toBe([])
            ->and($adapter->parseInbound(['entry' => ['invalid']]))->toBe([])
            ->and($adapter->parseInbound(['entry' => [[]]]))->toBe([])
            ->and($adapter->parseInbound(['entry' => [['changes' => ['invalid']]]]))->toBe([])
            ->and($adapter->parseInbound(['entry' => [['changes' => [['value' => 'invalid']]]]]))->toBe([])
            ->and($adapter->parseInbound([
                'entry' => [['changes' => [['value' => ['messages' => 'invalid']]]]],
            ]))->toBe([]);

        $payload = [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [
                            'invalid-contact',
                            ['profile' => ['name' => 'Tanpa ID']],
                            ['wa_id' => '628999', 'profile' => 'invalid-profile'],
                        ],
                        'metadata' => 'invalid-metadata',
                        'messages' => [
                            'invalid-message',
                            ['type' => 'text', 'text' => ['body' => 'Tanpa pengirim']],
                            [
                                'from' => '628123',
                                'id' => 'wamid.location',
                                'type' => 'location',
                                'location' => ['latitude' => -6.2, 'longitude' => 106.8],
                                'timestamp' => '2027-03-03T10:00:00+00:00',
                            ],
                            [
                                'from' => '628123',
                                'id' => 'wamid.invalid-ts',
                                'type' => 'text',
                                'text' => ['body' => 'Timestamp rusak'],
                                'timestamp' => 'bukan-tanggal',
                            ],
                            [
                                'from' => '628123',
                                'id' => 'wamid.no-ts',
                                'type' => 'audio',
                                'audio' => ['id' => 'media-audio'],
                            ],
                        ],
                    ],
                ]],
            ]],
        ];

        $messages = $adapter->parseInbound($payload);

        expect($messages)->toHaveCount(3)
            ->and($messages[0]->body)->toBe('[location]')
            ->and($messages[0]->attachments[0]['type'])->toBe('location')
            ->and($messages[0]->attachments[0]['payload']['latitude'])->toBe(-6.2)
            ->and($messages[0]->sentAt?->toDateTimeString())->toBe('2027-03-03 10:00:00')
            ->and($messages[0]->metadata)->not->toHaveKey('phone_number_id')
            ->and($messages[1]->body)->toBe('Timestamp rusak')
            ->and($messages[1]->sentAt)->toBeNull()
            ->and($messages[2]->body)->toBe('[audio]')
            ->and($messages[2]->sentAt)->toBeNull();
    });

    it('memvalidasi kanal nonaktif, konfigurasi, dan kontak kosong saat mengirim WhatsApp', function () {
        $adapter = new WhatsAppCloudAdapter;

        $inactive = OmnichannelChannel::factory()->whatsapp()->inactive()->create();
        $inactiveConversation = OmnichannelConversation::factory()->forChannel($inactive)->create([
            'contact_handle' => '6281234567890',
        ]);
        expect(fn () => $adapter->sendMessage($inactive, $inactiveConversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'inactive');

        $missingConfig = OmnichannelChannel::factory()->whatsapp()->create([
            'credentials' => [],
            'config' => [],
        ]);
        $missingConversation = OmnichannelConversation::factory()->forChannel($missingConfig)->create([
            'contact_handle' => '6281234567890',
        ]);
        expect(fn () => $adapter->sendMessage($missingConfig, $missingConversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'missing phone_number_id');

        $noToken = omnichannelWhatsAppChannel([
            'credentials' => ['phone_number_id' => '1234567890', 'access_token' => ''],
        ]);
        $noTokenConversation = OmnichannelConversation::factory()->forChannel($noToken)->create([
            'contact_handle' => '6281234567890',
        ]);
        expect(fn () => $adapter->sendMessage($noToken, $noTokenConversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'missing access_token');

        $channel = omnichannelWhatsAppChannel();
        $emptyHandle = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '   ',
        ]);
        expect(fn () => $adapter->sendMessage($channel, $emptyHandle, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'no contact handle');
    });

    it('membungkus kegagalan koneksi saat mengirim WhatsApp', function () {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);

        expect(fn () => (new WhatsAppCloudAdapter)->sendMessage($channel, $conversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'connection error');
    });

    it('membungkus error tak terduga saat mengirim WhatsApp', function () {
        Http::fake(fn () => throw new RuntimeException('boom'));

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);

        expect(fn () => (new WhatsAppCloudAdapter)->sendMessage($channel, $conversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'request error');
    });

    it('mengirim pesan WhatsApp dengan lampiran media dan fallback teks', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.media']],
            ], 200),
        ]);

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $adapter = new WhatsAppCloudAdapter;

        $adapter->sendMessage($channel, $conversation, 'Caption foto', [['type' => 'image', 'id' => 'media-1']]);
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return ($data['type'] ?? null) === 'image'
                && ($data['image']['id'] ?? null) === 'media-1'
                && ($data['image']['caption'] ?? null) === 'Caption foto'
                && ! isset($data['image']['link']);
        });

        $adapter->sendMessage($channel, $conversation, 'Dengarkan audio', [
            ['type' => 'audio', 'link' => 'https://example.com/a.mp3'],
        ]);
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return ($data['type'] ?? null) === 'audio'
                && ($data['audio']['link'] ?? null) === 'https://example.com/a.mp3'
                && ! array_key_exists('caption', $data['audio'] ?? []);
        });

        $adapter->sendMessage($channel, $conversation, 'Teks fallback', ['bukan-array']);
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return ($data['type'] ?? null) === 'text'
                && ($data['text']['body'] ?? null) === 'Teks fallback';
        });

        $adapter->sendMessage($channel, $conversation, 'Tipe tidak didukung', [['type' => 'pdf', 'id' => 'x']]);
        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return ($data['type'] ?? null) === 'text'
                && ($data['text']['body'] ?? null) === 'Tipe tidak didukung';
        });
    });

    it('memakai default api version dan base URL WhatsApp saat konfigurasi kosong', function () {
        config([
            'omnichannel.whatsapp.api_version' => null,
            'omnichannel.whatsapp.base_url' => null,
        ]);
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.default']],
            ], 200),
        ]);

        $channel = OmnichannelChannel::factory()->whatsapp()->create([
            'config' => [],
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'token-default',
            ],
        ]);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $adapter = new WhatsAppCloudAdapter;

        $adapter->sendMessage($channel, $conversation, 'Halo');
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://graph.facebook.com/v20.0/1234567890/messages');

        expect($adapter->testConnection($channel))->toBeTrue();
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://graph.facebook.com/v20.0/1234567890');
    });

    it('menolak koneksi WhatsApp untuk kanal nonaktif, konfigurasi kurang, dan error jaringan', function () {
        $adapter = new WhatsAppCloudAdapter;

        $inactive = OmnichannelChannel::factory()->whatsapp()->inactive()->create();
        expect($adapter->testConnection($inactive))->toBeFalse();

        $missingConfig = OmnichannelChannel::factory()->whatsapp()->create([
            'credentials' => [],
            'config' => [],
        ]);
        expect($adapter->testConnection($missingConfig))->toBeFalse();

        Http::fake(fn () => throw new RuntimeException('network down'));
        expect($adapter->testConnection(omnichannelWhatsAppChannel()))->toBeFalse();
    });

    it('mengunggah lampiran WhatsApp aman, mendeteksi tipe media, dan memakai descriptor hasil unggah', function () {
        $disk = PromoteChunkedUploadAction::diskFor('omnichannel_attachment');
        Storage::fake('local');
        if ($disk !== 'local') {
            Storage::fake($disk);
        }

        foreach ([
            'omnichannel/attachments/foto.png' => 'image-bytes',
            'omnichannel/attachments/video.mp4' => 'video-bytes',
            'omnichannel/attachments/audio.mp3' => 'audio-bytes',
            'omnichannel/attachments/dokumen.bin' => 'doc-bytes',
        ] as $path => $bytes) {
            Storage::disk($disk)->put($path, $bytes);
        }

        Http::fake([
            'graph.facebook.com/v20.0/1234567890/media' => Http::response(['id' => 'media-upload-1'], 200),
            'graph.facebook.com/v20.0/1234567890/messages' => Http::response([
                'messages' => [['id' => 'wamid.uploaded']],
            ], 200),
        ]);

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $adapter = new WhatsAppCloudAdapter;

        $cases = [
            [
                'path' => 'omnichannel/attachments/foto.png',
                'mime_type' => 'image/png',
                'filename' => 'Foto Produk.png',
                'expected_type' => 'image',
            ],
            [
                'path' => 'omnichannel/attachments/video.mp4',
                'mime_type' => 'video/mp4',
                'filename' => 'Video Produk.mp4',
                'expected_type' => 'video',
            ],
            [
                'path' => 'omnichannel/attachments/audio.mp3',
                'mime_type' => 'audio/mpeg',
                'filename' => 'Pesan Suara.mp3',
                'expected_type' => 'audio',
            ],
            [
                'path' => 'omnichannel/attachments/dokumen.bin',
                'expected_type' => 'document',
            ],
        ];

        foreach ($cases as $case) {
            $descriptor = [
                'disk' => $disk,
                'path' => $case['path'],
            ];

            if (isset($case['mime_type'])) {
                $descriptor['mime_type'] = $case['mime_type'];
            }

            if (isset($case['filename'])) {
                $descriptor['filename'] = $case['filename'];
            }

            $result = $adapter->sendMessage(
                $channel,
                $conversation,
                'Lampiran ' . $case['expected_type'],
                [$descriptor],
            );

            expect($result['external_message_id'])->toBe('wamid.uploaded');

            Http::assertSent(function (ClientRequest $request) use ($case): bool {
                if ($request->url() === 'https://graph.facebook.com/v20.0/1234567890/media') {
                    return $request->hasHeader('Authorization', 'Bearer access-token-abc')
                        && $request->isMultipart();
                }

                $data = $request->data();

                return $request->url() === 'https://graph.facebook.com/v20.0/1234567890/messages'
                    && ($data['type'] ?? null) === $case['expected_type']
                    && ($data[$case['expected_type']]['id'] ?? null) === 'media-upload-1';
            });
        }
    });

    it('menolak descriptor lampiran WhatsApp tidak aman dan berkas yang hilang', function () {
        $disk = PromoteChunkedUploadAction::diskFor('omnichannel_attachment');
        Storage::fake('local');
        if ($disk !== 'local') {
            Storage::fake($disk);
        }

        Http::fake();

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $adapter = new WhatsAppCloudAdapter;

        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', [[
            'disk' => 'public',
            'path' => 'omnichannel/attachments/x.pdf',
        ]]))->toThrow(OmnichannelAdapterException::class, 'invalid attachment descriptor');

        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', [[
            'disk' => $disk,
            'path' => 'omnichannel/attachments/../secret.txt',
        ]]))->toThrow(OmnichannelAdapterException::class, 'invalid attachment descriptor');

        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', [[
            'disk' => $disk,
            'path' => 'folder-lain/berkas.pdf',
        ]]))->toThrow(OmnichannelAdapterException::class, 'invalid attachment descriptor');

        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', [[
            'disk' => $disk,
            'path' => 'omnichannel/attachments/missing.pdf',
        ]]))->toThrow(OmnichannelAdapterException::class, 'attachment file missing');
    });

    it('membungkus kegagalan unggah media WhatsApp', function () {
        $disk = PromoteChunkedUploadAction::diskFor('omnichannel_attachment');
        Storage::fake('local');
        if ($disk !== 'local') {
            Storage::fake($disk);
        }
        Storage::disk($disk)->put('omnichannel/attachments/foto.jpg', 'image-bytes');

        $attempt = 0;
        Http::fake(function () use (&$attempt) {
            $attempt++;

            return match ($attempt) {
                1 => Http::response(['error' => ['message' => 'upload failed']], 500),
                2 => Http::response([], 200),
                3 => throw new ConnectionException('timeout'),
                default => throw new RuntimeException('boom'),
            };
        });

        $channel = omnichannelWhatsAppChannel();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $adapter = new WhatsAppCloudAdapter;
        $descriptor = [[
            'disk' => $disk,
            'path' => 'omnichannel/attachments/foto.jpg',
            'mime_type' => 'image/jpeg',
            'filename' => 'foto.jpg',
        ]];

        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', $descriptor))
            ->toThrow(OmnichannelAdapterException::class, 'media upload returned HTTP 500');
        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', $descriptor))
            ->toThrow(OmnichannelAdapterException::class, 'media upload missing id');
        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', $descriptor))
            ->toThrow(OmnichannelAdapterException::class, 'media upload connection error');
        expect(fn () => $adapter->sendMessage($channel, $conversation, 'Halo', $descriptor))
            ->toThrow(OmnichannelAdapterException::class, 'media upload request error');
    });

    it('mengabaikan base_url kanal dan fallback ke Graph API saat base_url instalasi tidak aman', function () {
        config(['omnichannel.whatsapp.base_url' => 'http://attacker.example/path?x=1']);
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.safe']],
            ], 200),
        ]);

        $channel = omnichannelWhatsAppChannel(['config' => ['base_url' => 'https://attacker.example']]);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);

        $result = (new WhatsAppCloudAdapter)->sendMessage($channel, $conversation, 'Halo');

        expect($result['external_message_id'])->toBe('wamid.safe');
        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === 'https://graph.facebook.com/v20.0/1234567890/messages'
            && $request->hasHeader('Authorization', 'Bearer access-token-abc'));
        Http::assertNotSent(fn (ClientRequest $request): bool => str_contains($request->url(), 'attacker.example'));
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

    it('mengenali channelType email dan memverifikasi webhook dengan secret, token, atau gagal tertutup', function () {
        $adapter = new EmailChannelAdapter;
        expect($adapter->channelType())->toBe(OmnichannelChannel::TYPE_EMAIL);

        $open = OmnichannelChannel::factory()->email()->create([
            'config' => [],
            'credentials' => [],
        ]);
        expect($adapter->verifyWebhook(HttpRequest::create('/webhooks/email', 'POST'), $open))->toBeFalse();

        $secretChannel = OmnichannelChannel::factory()->email()->create([
            'config' => ['webhook_secret' => 'rahasia-webhook'],
            'credentials' => [],
        ]);
        $body = '{"from":"budi@example.com"}';
        $validSignature = HttpRequest::create('/webhooks/email', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_OMNICHANNEL_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $body, 'rahasia-webhook'),
        ], $body);
        $rawSignature = HttpRequest::create('/webhooks/email', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $body, 'rahasia-webhook'),
        ], $body);
        $invalidSignature = HttpRequest::create('/webhooks/email', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_OMNICHANNEL_SIGNATURE' => 'sha256=deadbeef',
        ], $body);
        $missingSignature = HttpRequest::create('/webhooks/email', 'POST', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        expect($adapter->verifyWebhook($validSignature, $secretChannel))->toBeTrue()
            ->and($adapter->verifyWebhook($rawSignature, $secretChannel))->toBeTrue()
            ->and($adapter->verifyWebhook($invalidSignature, $secretChannel))->toBeFalse()
            ->and($adapter->verifyWebhook($missingSignature, $secretChannel))->toBeFalse();

        $tokenChannel = OmnichannelChannel::factory()->email()->create([
            'config' => ['verify_token' => 'token-email'],
            'credentials' => [],
        ]);
        $queryToken = HttpRequest::create('/webhooks/email?token=token-email', 'GET');
        $verifyToken = HttpRequest::create('/webhooks/email?verify_token=token-email', 'GET');
        $headerToken = HttpRequest::create('/webhooks/email', 'GET', [], [], [], [
            'HTTP_X_OMNICHANNEL_TOKEN' => 'token-email',
        ]);
        $wrongToken = HttpRequest::create('/webhooks/email?token=salah', 'GET');

        expect($adapter->verifyWebhook($queryToken, $tokenChannel))->toBeTrue()
            ->and($adapter->verifyWebhook($verifyToken, $tokenChannel))->toBeTrue()
            ->and($adapter->verifyWebhook($headerToken, $tokenChannel))->toBeTrue()
            ->and($adapter->verifyWebhook($wrongToken, $tokenChannel))->toBeFalse()
            ->and($adapter->verifyWebhook(HttpRequest::create('/webhooks/email', 'GET'), $tokenChannel))->toBeFalse();
    });

    it('mem-parse berbagai bentuk pembungkus payload email', function () {
        $adapter = new EmailChannelAdapter;

        $list = $adapter->parseInbound([
            'messages' => [
                'bukan-objek',
                ['body' => 'tanpa pengirim'],
                ['from' => 'A@Example.com', 'text' => 'Pesan daftar'],
            ],
        ]);
        expect($list)->toHaveCount(1)
            ->and($list[0]->contactHandle)->toBe('a@example.com')
            ->and($list[0]->body)->toBe('Pesan daftar');

        $assocList = $adapter->parseInbound([
            'emails' => ['from' => 'b@example.com', 'body' => 'Asosiatif'],
        ]);
        expect($assocList)->toHaveCount(1)
            ->and($assocList[0]->body)->toBe('Asosiatif');

        $dataList = $adapter->parseInbound([
            'data' => [['from' => 'c@example.com', 'body' => 'Data']],
        ]);
        expect($dataList)->toHaveCount(1)
            ->and($dataList[0]->body)->toBe('Data');

        $wrappedMessage = $adapter->parseInbound([
            'message' => ['from' => 'd@example.com', 'body' => 'Pesan'],
        ]);
        expect($wrappedMessage)->toHaveCount(1)
            ->and($wrappedMessage[0]->body)->toBe('Pesan');

        $wrappedPayload = $adapter->parseInbound([
            'payload' => ['from' => 'e@example.com', 'body' => 'Muatan'],
        ]);
        expect($wrappedPayload)->toHaveCount(1)
            ->and($wrappedPayload[0]->body)->toBe('Muatan');
    });

    it('mem-parse alamat, daftar penerima, lampiran, dan timestamp email secara lengkap', function () {
        $adapter = new EmailChannelAdapter;
        $sentAt = Carbon::parse('2027-03-03 10:00:00');

        $messages = $adapter->parseInbound([
            'messages' => [
                [
                    'from' => [['email' => 'List@Example.com', 'name' => '  Nama Daftar  ']],
                    'to' => 'satu@example.com, dua@example.com, satu@example.com, bukan-email',
                    'cc' => [['address' => 'cc@example.com'], 'CC2@Example.com'],
                    'subject' => 'Subjek',
                    'text' => 'Teks utama',
                    'sent_at' => $sentAt,
                    'attachments' => [
                        'lampiran.pdf',
                        123,
                        ['name' => 'dari-name.pdf', 'contentType' => 'application/pdf'],
                        ['fileName' => 'dari-filename.pdf', 'content_type' => 'text/plain', 'nested' => ['abaikan']],
                    ],
                ],
                [
                    'from' => ['email' => 'bukan-email', 'name' => 'Invalid'],
                    'body' => 'Dilewati',
                ],
                [
                    'from' => 12345,
                    'body' => 'Dilewati angka',
                ],
                [
                    'from' => '   ',
                    'body' => 'Dilewati kosong',
                ],
                [
                    'from' => 'Bukan Email',
                    'body' => 'Dilewati format',
                ],
                [
                    'from' => '<tanpa-nama@example.com>',
                    'to' => 'budi@example.com',
                    'html' => "<div>Baris satu</div><div>Baris dua</div>\n\n\n\nBaris tiga &amp; empat</div>",
                    'date' => 1700000000,
                ],
                [
                    'from' => 'invalid-date@example.com',
                    'body' => 'Tanggal rusak',
                    'date' => 'bukan-tanggal',
                ],
            ],
        ]);

        expect($messages)->toHaveCount(3)
            ->and($messages[0]->contactName)->toBe('Nama Daftar')
            ->and($messages[0]->metadata['to'])->toBe(['satu@example.com', 'dua@example.com'])
            ->and($messages[0]->metadata['cc'])->toBe(['cc@example.com', 'cc2@example.com'])
            ->and($messages[0]->attachments)->toHaveCount(3)
            ->and($messages[0]->attachments[0])->toBe(['filename' => 'lampiran.pdf'])
            ->and($messages[0]->attachments[1])->toMatchArray([
                'filename' => 'dari-name.pdf',
                'mime_type' => 'application/pdf',
            ])
            ->and($messages[0]->attachments[2])->toMatchArray([
                'filename' => 'dari-filename.pdf',
                'mime_type' => 'text/plain',
            ])
            ->and($messages[0]->sentAt?->equalTo($sentAt))->toBeTrue()
            ->and($messages[1]->contactHandle)->toBe('tanpa-nama@example.com')
            ->and($messages[1]->contactName)->toBeNull()
            ->and($messages[1]->body)->toContain('Baris satu')
            ->and($messages[1]->body)->toContain('Baris tiga & empat')
            ->and($messages[1]->sentAt?->toDateTimeString())->toBe(Carbon::createFromTimestampUTC(1700000000)->toDateTimeString())
            ->and($messages[2]->sentAt)->toBeNull();
    });

    it('memvalidasi kanal nonaktif dan kontak email tidak valid', function () {
        $adapter = new EmailChannelAdapter;

        $inactive = OmnichannelChannel::factory()->email()->inactive()->create();
        $inactiveConversation = OmnichannelConversation::factory()->forChannel($inactive)->create([
            'contact_handle' => 'budi@example.com',
        ]);
        expect(fn () => $adapter->sendMessage($inactive, $inactiveConversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'inactive');

        $channel = OmnichannelChannel::factory()->email()->create();
        $emptyConversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '   ',
        ]);
        $noAtConversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi',
        ]);
        expect(fn () => $adapter->sendMessage($channel, $emptyConversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'no email');
        expect(fn () => $adapter->sendMessage($channel, $noAtConversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class, 'no email');
    });

    it('mengirim email dengan subjek default tanpa alamat pengirim', function () {
        Mail::fake();
        config(['omnichannel.email.default_subject' => null]);
        $channel = OmnichannelChannel::factory()->email()->create([
            'config' => [],
            'credentials' => [],
        ]);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);

        $result = (new EmailChannelAdapter)->sendMessage(
            $channel,
            $conversation,
            'Isi balasan',
            [['filename' => 'lampiran.pdf']],
        );

        expect($result['metadata']['subject'])->toBe('Omnichannel reply')
            ->and($result['external_message_id'])->toEndWith('@omnichannel.local>');

        Mail::assertSent(OmnichannelOutboundMail::class, function (OmnichannelOutboundMail $mail): bool {
            return $mail->mailSubject === 'Omnichannel reply'
                && $mail->fromAddress === null
                && $mail->attachmentItems === [['filename' => 'lampiran.pdf']];
        });
    });

    it('membungkus kegagalan transport email menjadi OmnichannelAdapterException', function () {
        Event::listen(MessageSending::class, fn () => throw new RuntimeException('smtp down'));

        $channel = OmnichannelChannel::factory()->email()->create();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);

        expect(fn () => (new EmailChannelAdapter)->sendMessage($channel, $conversation, 'Gagal'))
            ->toThrow(OmnichannelAdapterException::class, 'mail transport failed');
    });

    it('mengevaluasi koneksi email untuk kanal nonaktif dan kombinasi kredensial', function () {
        $adapter = new EmailChannelAdapter;

        $inactive = OmnichannelChannel::factory()->email()->inactive()->create();
        expect($adapter->testConnection($inactive))->toBeFalse();

        $fromConfig = OmnichannelChannel::factory()->email()->create([
            'credentials' => [],
            'config' => ['from_address' => 'sales@example.com'],
        ]);
        expect($adapter->testConnection($fromConfig))->toBeTrue();

        $fromCredentials = OmnichannelChannel::factory()->email()->create([
            'credentials' => ['from_email' => 'sales@example.com'],
            'config' => [],
        ]);
        expect($adapter->testConnection($fromCredentials))->toBeTrue();

        $smtpHost = OmnichannelChannel::factory()->email()->create([
            'credentials' => ['smtp_host' => 'smtp.example.com'],
            'config' => [],
        ]);
        expect($adapter->testConnection($smtpHost))->toBeTrue();

        $smtpUser = OmnichannelChannel::factory()->email()->create([
            'credentials' => ['smtp_username' => 'smtp-user'],
            'config' => [],
        ]);
        expect($adapter->testConnection($smtpUser))->toBeTrue();

        $imapIncomplete = OmnichannelChannel::factory()->email()->create([
            'credentials' => ['imap_host' => 'imap.example.com'],
            'config' => [],
        ]);
        expect($adapter->testConnection($imapIncomplete))->toBeFalse();
    });

    it('membersihkan lampiran email non-array dan membuang path tanpa disk', function () {
        Mail::fake();
        $channel = OmnichannelChannel::factory()->email()->create([
            'config' => [],
            'credentials' => [],
        ]);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);

        (new EmailChannelAdapter)->sendMessage($channel, $conversation, 'Lampiran', [
            'bukan-array',
            ['path' => '/etc/passwd', 'filename' => 'rahasia.txt'],
            [
                'disk' => 'local',
                'path' => 'omnichannel/attachments/x.pdf',
                'filename' => 'aman.pdf',
                'mime_type' => 'application/pdf',
                'extra' => 'abaikan',
            ],
        ]);

        Mail::assertSent(OmnichannelOutboundMail::class, function (OmnichannelOutboundMail $mail): bool {
            return $mail->attachmentItems === [
                ['filename' => 'rahasia.txt'],
                [
                    'disk' => 'local',
                    'path' => 'omnichannel/attachments/x.pdf',
                    'filename' => 'aman.pdf',
                    'mime_type' => 'application/pdf',
                ],
            ];
        });
    });
});
