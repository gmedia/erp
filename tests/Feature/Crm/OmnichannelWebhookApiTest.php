<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Services\Omnichannel\Adapters\WhatsAppCloudAdapter;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('crm');

/**
 * @return array{0: Company, 1: Branch}
 */
function omnichannelWebhookWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function omnichannelWebhookChannel(Branch $branch, array $overrides = []): OmnichannelChannel
{
    return OmnichannelChannel::factory()->whatsapp()->forBranch($branch)->create(array_merge([
        'config' => [
            'provider' => 'cloud_api',
            'verify_token' => 'verify-token-123',
            'app_secret' => 'secret-abc',
            'api_version' => 'v20.0',
        ],
        'credentials' => [
            'phone_number_id' => '1234567890',
            'access_token' => 'access-token-abc',
        ],
    ], $overrides));
}

/**
 * @return array<string, mixed>
 */
function omnichannelWebhookPayload(string $messageId = 'wamid.webhook-1', string $body = 'Halo dari webhook'): array
{
    return [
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
                    'messages' => [[
                        'from' => '6281234567890',
                        'id' => $messageId,
                        'timestamp' => '1700000000',
                        'type' => 'text',
                        'text' => ['body' => $body],
                    ]],
                ],
            ]],
        ]],
    ];
}

function omnichannelWebhookPostRaw(string $uri, string $body, array $headers = []): TestResponse
{
    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    foreach ($headers as $name => $value) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', $uri, [], [], [], $server, $body);
}

describe('webhook omnichannel', function () {
    it('memverifikasi GET hub.challenge WhatsApp lewat adapter kanal', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = omnichannelWebhookChannel($branch);

        $response = getJson(
            "/api/webhooks/omnichannel/{$channel->ulid}?hub.mode=subscribe&hub.verify_token=verify-token-123&hub.challenge=challenge-xyz",
        );

        $response->assertOk();
        expect($response->getContent())->toBe('challenge-xyz')
            ->and($response->headers->get('Content-Type'))->toContain('text/plain');

        getJson(
            "/api/webhooks/omnichannel/{$channel->ulid}?hub.mode=subscribe&hub.verify_token=salah&hub.challenge=challenge-xyz",
        )->assertForbidden();
    });

    it('menerima webhook bertanda tangan, meng-ingest pesan, dan idempoten saat diulang', function () {
        [$company, $branch] = omnichannelWebhookWorld();
        $channel = omnichannelWebhookChannel($branch);
        $payload = omnichannelWebhookPayload();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'secret-abc');
        $uri = "/api/webhooks/omnichannel/{$channel->ulid}";

        omnichannelWebhookPostRaw($uri, $body, ['X-Hub-Signature-256' => $signature])
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 1);

        $conversation = OmnichannelConversation::query()->firstOrFail();
        $message = OmnichannelMessage::query()->firstOrFail();
        $lead = CrmLead::query()->findOrFail($conversation->crm_lead_id);

        expect($conversation->company_id)->toBe($company->id)
            ->and($conversation->branch_id)->toBe($branch->id)
            ->and($conversation->contact_handle)->toBe('6281234567890')
            ->and($conversation->unread_count)->toBe(1)
            ->and($message->direction)->toBe(OmnichannelMessage::DIRECTION_INBOUND)
            ->and($message->body)->toBe('Halo dari webhook')
            ->and($message->external_message_id)->toBe('wamid.webhook-1')
            ->and($lead->branch_id)->toBe($branch->id)
            ->and($lead->company_id)->toBe($company->id);

        omnichannelWebhookPostRaw($uri, $body, ['X-Hub-Signature-256' => $signature])
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 1);

        expect(OmnichannelConversation::query()->count())->toBe(1)
            ->and(OmnichannelMessage::query()->count())->toBe(1)
            ->and($conversation->fresh()->unread_count)->toBe(1)
            ->and(CrmLead::query()->count())->toBe(1);
    });

    it('menolak webhook dengan tanda tangan tidak valid tanpa menyimpan data', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = omnichannelWebhookChannel($branch);
        $body = json_encode(omnichannelWebhookPayload(), JSON_THROW_ON_ERROR);

        omnichannelWebhookPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64)],
        )->assertUnauthorized();

        expect(OmnichannelConversation::query()->count())->toBe(0)
            ->and(OmnichannelMessage::query()->count())->toBe(0);
    });

    it('menerima webhook email dengan secret kanal dan mem-parse payload generik', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = OmnichannelChannel::factory()->email()->forBranch($branch)->create([
            'config' => [
                'folder' => 'INBOX',
                'webhook_secret' => 'email-secret',
            ],
            'credentials' => [
                'imap_host' => 'imap.example.com',
                'imap_username' => 'penjualan@example.com',
                'imap_password' => 'kata-sandi-email',
            ],
        ]);

        $payload = [
            'from' => 'Budi Santoso <budi@example.com>',
            'to' => 'penjualan@example.com',
            'subject' => 'Permintaan penawaran',
            'text' => 'Halo tim penjualan',
            'message_id' => '<msg-webhook-1@example.com>',
            'date' => '2027-03-03T10:00:00Z',
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'email-secret');

        omnichannelWebhookPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Omnichannel-Signature' => $signature],
        )->assertOk()->assertJsonPath('processed', 1);

        $conversation = OmnichannelConversation::query()->firstOrFail();
        $message = OmnichannelMessage::query()->firstOrFail();

        expect($conversation->contact_handle)->toBe('budi@example.com')
            ->and($conversation->contact_name)->toBe('Budi Santoso')
            ->and($message->body)->toBe('Halo tim penjualan')
            ->and($message->external_message_id)->toBe('<msg-webhook-1@example.com>');
    });

    it('mengembalikan 404 untuk kanal nonaktif atau tidak dikenal', function () {
        [, $branch] = omnichannelWebhookWorld();
        $inactive = omnichannelWebhookChannel($branch, ['is_active' => false]);

        getJson("/api/webhooks/omnichannel/{$inactive->ulid}?hub.mode=subscribe&hub.verify_token=verify-token-123&hub.challenge=x")
            ->assertNotFound();

        omnichannelWebhookPostRaw(
            '/api/webhooks/omnichannel/01ARZ3NDEKTSV4RRFFQ69G5FAV',
            json_encode(omnichannelWebhookPayload(), JSON_THROW_ON_ERROR),
            ['X-Hub-Signature-256' => 'sha256=deadbeef'],
        )->assertNotFound();
    });

    it('menolak verifikasi GET kanal tanpa rahasia webhook', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = omnichannelWebhookChannel($branch, [
            'config' => [
                'provider' => 'cloud_api',
                'verify_token' => null,
                'app_secret' => null,
            ],
        ]);

        getJson(
            "/api/webhooks/omnichannel/{$channel->ulid}?hub.mode=subscribe&hub.verify_token=verify-token-123&hub.challenge=x",
        )->assertForbidden();
    });

    it('memproses payload JSON rusak bertanda tangan valid sebagai nol pesan', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = omnichannelWebhookChannel($branch);
        $body = '{bukan-json';
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'secret-abc');

        omnichannelWebhookPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Hub-Signature-256' => $signature],
        )->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('processed', 0);
    });

    it('menolak verifikasi GET WhatsApp saat adapter melempar exception', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = omnichannelWebhookChannel($branch);
        $throwing = new class extends WhatsAppCloudAdapter
        {
            public function webhookChallenge(Request $request, OmnichannelChannel $channel): ?string
            {
                throw new RuntimeException('challenge broken');
            }
        };
        $manager = app(OmnichannelAdapterManager::class);
        $manager->extend('whatsapp', fn (): WhatsAppCloudAdapter => $throwing);
        app()->instance(OmnichannelAdapterManager::class, $manager);

        getJson(
            "/api/webhooks/omnichannel/{$channel->ulid}?hub.mode=subscribe&hub.verify_token=verify-token-123&hub.challenge=x",
        )->assertForbidden();
    });

    it('mengembalikan 404 saat tipe kanal tidak memiliki adapter', function () {
        [, $branch] = omnichannelWebhookWorld();
        $channel = OmnichannelChannel::factory()->forBranch($branch)->create([
            'channel_type' => 'sms',
            'config' => ['webhook_secret' => 'sms-secret'],
            'credentials' => [],
            'is_active' => true,
        ]);

        getJson("/api/webhooks/omnichannel/{$channel->ulid}?token=sms-secret")->assertNotFound();
    });
});
