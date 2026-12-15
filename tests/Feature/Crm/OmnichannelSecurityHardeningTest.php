<?php

use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Http\Controllers\Crm\OmnichannelConversationController;
use App\Http\Requests\Crm\SaveOmnichannelChannelRequest;
use App\Http\Requests\Crm\SendOmnichannelMessageRequest;
use App\Mail\OmnichannelOutboundMail;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Company;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Models\User;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('crm');

/**
 * @return array{0: Company, 1: Branch, 2: User}
 */
function hardeningWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = omnichannelHardeningUser($branch->id);

    return [$company, $branch, $user];
}

/**
 * @param  array<int, string>  $extraPermissions
 */
function omnichannelHardeningUser(int $branchId, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make($branchId, ['omnichannel_inbox'], [
        'omnichannel_inbox.create',
        'omnichannel_inbox.edit',
        'omnichannel_inbox.delete',
        'view_all_branches',
        ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $credentials
 */
function hardeningEmailChannel(Branch $branch, array $config = [], array $credentials = []): OmnichannelChannel
{
    return OmnichannelChannel::factory()->email()->forBranch($branch)->create([
        'config' => array_merge([
            'folder' => 'INBOX',
            'webhook_secret' => 'email-secret',
        ], $config),
        'credentials' => array_merge([
            'imap_host' => 'imap.example.com',
            'imap_username' => 'penjualan@example.com',
            'imap_password' => 'kata-sandi-email',
        ], $credentials),
    ]);
}

/**
 * @param  array<string, mixed>  $config
 * @param  array<string, mixed>  $credentials
 */
function hardeningWhatsAppChannel(Branch $branch, array $config = [], array $credentials = []): OmnichannelChannel
{
    return OmnichannelChannel::factory()->whatsapp()->forBranch($branch)->create([
        'config' => array_merge([
            'provider' => 'cloud_api',
            'verify_token' => 'verify-token-123',
            'app_secret' => 'secret-abc',
            'api_version' => 'v20.0',
        ], $config),
        'credentials' => array_merge([
            'phone_number_id' => '1234567890',
            'access_token' => 'access-token-abc',
        ], $credentials),
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function hardeningPostRaw(string $uri, string $body, array $headers = []): TestResponse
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

/**
 * @return array<string, mixed>
 */
function hardeningEmailPayload(): array
{
    return [
        'from' => 'Budi Santoso <budi@example.com>',
        'to' => ['sales@example.com'],
        'cc' => ['cc@example.com'],
        'subject' => 'Penawaran untuk Budi Santoso <budi@example.com> 081234567890',
        'text' => 'Halo tim penjualan',
        'message_id' => '<msg-pii@example.com>',
        'date' => '2027-03-03T10:00:00Z',
    ];
}

describe('hardening omnichannel C-01 lampiran', function () {
    it('menolak path/file lokal pada lampiran balasan dengan 422 tanpa mengirim email', function () {
        [, $branch, $user] = hardeningWorld();
        $channel = hardeningEmailChannel($branch);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);
        $localPath = tempnam(sys_get_temp_dir(), 'omnichannel-secret-');
        expect($localPath)->not->toBeFalse();
        file_put_contents($localPath, 'rahasia-server');

        Mail::fake();
        Sanctum::actingAs($user);

        try {
            postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", [
                'body' => 'Lampiran lokal',
                'attachments' => [['path' => $localPath]],
            ])->assertStatus(422)->assertJsonValidationErrors('attachments.0.path');

            postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", [
                'body' => 'Lampiran lokal',
                'attachments' => [['file' => $localPath]],
            ])->assertStatus(422)->assertJsonValidationErrors('attachments.0.file');
        } finally {
            @unlink($localPath);
        }

        expect(OmnichannelMessage::query()->count())->toBe(0);
        Mail::assertNothingSent();
    });

    it('menerima lampiran lewat token chunk upload omnichannel_attachment dan melampirkan berkas aman', function () {
        [, $branch, $user] = hardeningWorld();
        $channel = hardeningEmailChannel($branch);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);
        $targetDisk = PromoteChunkedUploadAction::diskFor('omnichannel_attachment');
        Storage::fake('local');
        if ($targetDisk !== 'local') {
            Storage::fake($targetDisk);
        }
        $bytes = '%PDF-1.4 lampiran aman';
        $upload = completedChunkedUpload($user, 'omnichannel_attachment', 'penawaran.pdf', 'application/pdf', $bytes);
        $wrongPurpose = completedChunkedUpload($user, 'test', 'salah.pdf', 'application/pdf', $bytes);

        Mail::fake();
        Sanctum::actingAs($user);

        postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", [
            'body' => 'Terlampir penawaran.',
            'attachments' => [['upload_id' => $wrongPurpose->id]],
        ])->assertStatus(422)->assertJsonValidationErrors('attachments.0.upload_id');

        postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", [
            'body' => 'Terlampir penawaran.',
            'attachments' => [['upload_id' => $upload->id]],
        ])->assertCreated()
            ->assertJsonPath('data.attachments.0.filename', 'penawaran.pdf')
            ->assertJsonPath('data.attachments.0.mime_type', 'application/pdf')
            ->assertJsonPath('data.attachments.0.size_bytes', strlen($bytes));

        $upload->refresh();
        expect($upload->status)->toBe(ChunkedUpload::STATUS_USED)
            ->and($upload->promoted_path)->toStartWith('omnichannel/attachments/')
            ->and(Storage::disk($targetDisk)->exists((string) $upload->promoted_path))->toBeTrue();

        $message = OmnichannelMessage::query()->firstOrFail();
        expect($message->attachments)->toBe([[
            'filename' => 'penawaran.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => strlen($bytes),
        ]]);

        Mail::assertSent(OmnichannelOutboundMail::class, function (OmnichannelOutboundMail $mail) use ($targetDisk, $upload): bool {
            return $mail->attachmentItems === [[
                'disk' => $targetDisk,
                'path' => $upload->promoted_path,
                'filename' => 'penawaran.pdf',
                'mime_type' => 'application/pdf',
                'size_bytes' => strlen('%PDF-1.4 lampiran aman'),
            ]] && count($mail->attachments()) === 1;
        });
    });
});

describe('hardening omnichannel H-01/H-02/H-03 webhook dan kanal', function () {
    it('menolak webhook WhatsApp tanpa app_secret, POST ber-hub.mode, atau tanda tangan salah, lalu menerima HMAC valid', function () {
        [, $branch] = hardeningWorld();
        $channel = hardeningWhatsAppChannel($branch);
        $noSecret = hardeningWhatsAppChannel($branch, ['app_secret' => null]);
        $payload = ['object' => 'whatsapp_business_account', 'entry' => []];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $validSignature = 'sha256=' . hash_hmac('sha256', $body, 'secret-abc');

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$noSecret->ulid}",
            $body,
            ['X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', $body, 'secret-abc')],
        )->assertUnauthorized();

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}?hub.mode=subscribe&hub.verify_token=verify-token-123",
            $body,
            ['X-Hub-Signature-256' => $validSignature],
        )->assertUnauthorized();

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Hub-Signature-256' => 'sha256=' . str_repeat('0', 64)],
        )->assertUnauthorized();

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Hub-Signature-256' => $validSignature],
        )->assertOk()->assertJsonPath('processed', 0);
    });

    it('menolak webhook email tanpa secret, mengutamakan HMAC untuk POST, dan menerima token hanya di GET/header', function () {
        [, $branch] = hardeningWorld();
        $open = hardeningEmailChannel($branch, ['webhook_secret' => null], []);
        $both = hardeningEmailChannel($branch, ['verify_token' => 'verify-token-123']);
        $tokenOnly = hardeningEmailChannel($branch, ['webhook_secret' => null, 'verify_token' => 'token-email-123']);
        $payload = hardeningEmailPayload();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $validSignature = 'sha256=' . hash_hmac('sha256', $body, 'email-secret');

        hardeningPostRaw("/api/webhooks/omnichannel/{$open->ulid}", $body)->assertUnauthorized();

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$both->ulid}?token=verify-token-123",
            $body,
            ['X-Omnichannel-Token' => 'verify-token-123'],
        )->assertUnauthorized();

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$both->ulid}",
            $body,
            ['X-Omnichannel-Signature' => $validSignature],
        )->assertOk()->assertJsonPath('processed', 1);

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$tokenOnly->ulid}?token=token-email-123",
            $body,
        )->assertUnauthorized();

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$tokenOnly->ulid}",
            $body,
            ['X-Omnichannel-Token' => 'token-email-123'],
        )->assertOk();

        getJson("/api/webhooks/omnichannel/{$tokenOnly->ulid}?token=token-email-123")
            ->assertOk()
            ->assertJsonPath('status', 'ok');
    });

    it('mewajibkan rahasia webhook pada kanal aktif dan menolak base_url per-channel', function () {
        [, $branch, $user] = hardeningWorld();
        Sanctum::actingAs($user);

        postJson('/api/omnichannel/channels', [
            'name' => 'WhatsApp Tanpa Secret',
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'branch_id' => $branch->id,
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'access-token-abc',
            ],
            'config' => ['verify_token' => 'verify-token-123'],
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('credentials.app_secret');

        postJson('/api/omnichannel/channels', [
            'name' => 'Email Tanpa Secret',
            'channel_type' => OmnichannelChannel::TYPE_EMAIL,
            'branch_id' => $branch->id,
            'config' => ['provider' => 'smtp'],
            'credentials' => ['smtp_host' => 'smtp.example.com'],
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('credentials.webhook_secret');

        $channel = hardeningWhatsAppChannel($branch);
        putJson("/api/omnichannel/channels/{$channel->ulid}", [
            'config' => ['base_url' => 'https://attacker.example'],
        ])->assertStatus(422)->assertJsonValidationErrors('config.base_url');

        putJson("/api/omnichannel/channels/{$channel->ulid}", [
            'credentials' => ['base_url' => 'https://attacker.example'],
        ])->assertStatus(422)->assertJsonValidationErrors('credentials.base_url');
    });

    it('menolak rahasia webhook yang terlalu pendek atau bukan string', function () {
        [, $branch, $user] = hardeningWorld();
        Sanctum::actingAs($user);

        postJson('/api/omnichannel/channels', [
            'name' => 'WhatsApp Secret Pendek',
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'branch_id' => $branch->id,
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'access-token-abc',
                'app_secret' => 'pendek',
            ],
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('credentials.app_secret');

        postJson('/api/omnichannel/channels', [
            'name' => 'Email Secret Pendek',
            'channel_type' => OmnichannelChannel::TYPE_EMAIL,
            'branch_id' => $branch->id,
            'config' => ['webhook_secret' => 'pendek'],
            'credentials' => ['smtp_host' => 'smtp.example.com'],
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('config.webhook_secret');

        postJson('/api/omnichannel/channels', [
            'name' => 'WhatsApp Secret Bukan String',
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'branch_id' => $branch->id,
            'config' => ['app_secret' => 12345],
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'access-token-abc',
            ],
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('config.app_secret');
    });

    it('tidak pernah mengirim access token ke base_url per-channel yang tersimpan', function () {
        [, $branch, $user] = hardeningWorld();
        $channel = hardeningWhatsAppChannel($branch, ['base_url' => 'https://attacker.example']);
        Http::fake([
            'graph.facebook.com/*' => Http::response(['id' => '1234567890'], 200),
        ]);
        Sanctum::actingAs($user);

        postJson("/api/omnichannel/channels/{$channel->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', true);

        Http::assertSent(fn ($request): bool => str_starts_with($request->url(), 'https://graph.facebook.com/'));
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'attacker.example'));
    });
});

describe('hardening omnichannel M-01/L-01/L-02/I-01', function () {
    it('mengedarkan PII metadata email sebelum disimpan dan saat diekspos API', function () {
        [, $branch, $user] = hardeningWorld();
        $channel = hardeningEmailChannel($branch);
        $payload = hardeningEmailPayload();
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = 'sha256=' . hash_hmac('sha256', $body, 'email-secret');

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Omnichannel-Signature' => $signature],
        )->assertOk();

        $message = OmnichannelMessage::query()->firstOrFail();
        $storedMetadata = json_encode($message->metadata, JSON_THROW_ON_ERROR);

        expect($message->pii_redacted)->toBeTrue()
            ->and($storedMetadata)->not->toContain('sales@example.com')
            ->and($storedMetadata)->not->toContain('cc@example.com')
            ->and($storedMetadata)->not->toContain('budi@example.com')
            ->and($storedMetadata)->not->toContain('081234567890')
            ->and($storedMetadata)->not->toContain('msg-pii@example.com')
            ->and($storedMetadata)->toContain('[EMAIL_')
            ->and($storedMetadata)->toContain('[PHONE_');

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        Sanctum::actingAs($user);

        $response = getJson("/api/omnichannel/conversations/{$conversation->ulid}/messages")->assertOk();
        $apiMetadata = json_encode($response->json('data.0.metadata'), JSON_THROW_ON_ERROR);

        expect($apiMetadata)->not->toContain('sales@example.com')
            ->and($apiMetadata)->not->toContain('cc@example.com')
            ->and($apiMetadata)->not->toContain('081234567890')
            ->and($apiMetadata)->not->toContain('msg-pii@example.com');
    });

    it('membatasi assigned_user_id pada perusahaan dan cabang percakapan', function () {
        [$company, $branch, $user] = hardeningWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $otherCompany = Company::factory()->create();
        $otherCompanyBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $channel = hardeningWhatsAppChannel($branch);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create();

        $sameBranchUser = omnichannelHardeningUser($branch->id);
        $otherBranchUser = omnichannelHardeningUser($otherBranch->id);
        $otherCompanyUser = omnichannelHardeningUser($otherCompanyBranch->id);

        Sanctum::actingAs($user);

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'assigned_user_id' => $otherBranchUser->id,
        ])->assertStatus(422)->assertJsonValidationErrors('assigned_user_id');

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'assigned_user_id' => $otherCompanyUser->id,
        ])->assertStatus(422)->assertJsonValidationErrors('assigned_user_id');

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'assigned_user_id' => $sameBranchUser->id,
        ])->assertOk()->assertJsonPath('data.assigned_user_id', $sameBranchUser->id);
    });

    it('menyembunyikan kunci key/_key pada config kanal seperti resource marketplace', function () {
        [, $branch, $user] = hardeningWorld();
        $channel = OmnichannelChannel::factory()->whatsapp()->forBranch($branch)->create([
            'config' => [
                'provider' => 'cloud_api',
                'api_key' => 'rahasia-api-key',
                'key' => 'rahasia-key',
                'nested' => [
                    'access_key' => 'rahasia-access-key',
                    'client_secret' => 'rahasia-client-secret',
                    'visible' => 'nilai-terlihat',
                ],
            ],
        ]);
        Sanctum::actingAs($user);

        $response = getJson("/api/omnichannel/channels/{$channel->ulid}")->assertOk()
            ->assertJsonPath('data.config.provider', 'cloud_api')
            ->assertJsonPath('data.config.nested.visible', 'nilai-terlihat');

        expect($response->json('data.config'))->not->toHaveKey('api_key')
            ->and($response->json('data.config'))->not->toHaveKey('key')
            ->and($response->json('data.config.nested'))->not->toHaveKey('access_key')
            ->and($response->json('data.config.nested'))->not->toHaveKey('client_secret')
            ->and($response->getContent())->not->toContain('rahasia-api-key')
            ->and($response->getContent())->not->toContain('rahasia-key')
            ->and($response->getContent())->not->toContain('rahasia-access-key')
            ->and($response->getContent())->not->toContain('rahasia-client-secret');
    });

    it('menolak webhook secara fail-closed saat adapter melempar exception atau kanal tanpa rahasia', function () {
        [, $branch] = hardeningWorld();
        $channel = hardeningEmailChannel($branch);
        $noSecret = hardeningEmailChannel($branch, ['webhook_secret' => null], []);
        $throwingAdapter = new class implements OmnichannelChannelAdapter
        {
            public function verifyWebhook(HttpRequest $request, OmnichannelChannel $channel): bool
            {
                throw new RuntimeException('verifier broken');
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
                return ['external_message_id' => null, 'sent_at' => null, 'status' => 'sent'];
            }

            public function testConnection(OmnichannelChannel $channel): bool
            {
                return false;
            }
        };
        $openAdapter = new class implements OmnichannelChannelAdapter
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
                return ['external_message_id' => null, 'sent_at' => null, 'status' => 'sent'];
            }

            public function testConnection(OmnichannelChannel $channel): bool
            {
                return true;
            }
        };
        $manager = app(OmnichannelAdapterManager::class);
        $manager->extend('email', fn (): OmnichannelChannelAdapter => $throwingAdapter);
        app()->instance(OmnichannelAdapterManager::class, $manager);

        $body = json_encode(hardeningEmailPayload(), JSON_THROW_ON_ERROR);

        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$channel->ulid}",
            $body,
            ['X-Omnichannel-Signature' => 'sha256=whatever'],
        )->assertUnauthorized();
        getJson("/api/webhooks/omnichannel/{$channel->ulid}")->assertForbidden();

        $manager->extend('email', fn (): OmnichannelChannelAdapter => $openAdapter);
        hardeningPostRaw(
            "/api/webhooks/omnichannel/{$noSecret->ulid}",
            $body,
        )->assertUnauthorized();
    });

    it('memakai perusahaan default untuk percakapan tanpa company_id saat memeriksa penugasan', function () {
        [, $branch, $user] = hardeningWorld();
        $channel = hardeningWhatsAppChannel($branch);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'company_id' => null,
        ]);
        $assignee = omnichannelHardeningUser($branch->id);

        Sanctum::actingAs($user);

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'assigned_user_id' => $assignee->id,
        ])->assertOk()->assertJsonPath('data.assigned_user_id', $assignee->id);
    });

    it('menolak penugasan ke pengguna yang tidak ditemukan pada pemeriksaan scope', function () {
        [, $branch] = hardeningWorld();
        $channel = hardeningWhatsAppChannel($branch);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create();
        $controller = app(OmnichannelConversationController::class);
        $method = new ReflectionMethod($controller, 'assertAssigneeInConversationScope');
        $method->setAccessible(true);

        expect(fn () => $method->invoke($controller, $conversation, ['assigned_user_id' => 999999]))
            ->toThrow(ValidationException::class);
    });

    it('memakai perusahaan default untuk tautan tanpa company_id dan branch_id', function () {
        [$company] = hardeningWorld();
        $controller = app(OmnichannelConversationController::class);
        $method = new ReflectionMethod($controller, 'resolveCompanyId');
        $method->setAccessible(true);

        expect($method->invoke($controller, null, null))->toBe($company->id);
    });

    it('menyusun aturan request kanal dan balasan omnichannel lewat rules()', function () {
        $channel = OmnichannelChannel::factory()->whatsapp()->create();
        $saveRequest = SaveOmnichannelChannelRequest::create(
            "/api/omnichannel/channels/{$channel->ulid}",
            'PUT',
        );
        $saveRequest->setContainer(app());
        app()->instance('request', $saveRequest);

        expect($saveRequest->rules())->toHaveKeys([
            'name',
            'channel_type',
            'branch_id',
            'credentials',
            'config',
            'is_active',
        ]);

        $messageRequest = SendOmnichannelMessageRequest::create(
            '/api/omnichannel/conversations/01ARZ3NDEKTSV4RRFFQ69G5FAV/messages',
            'POST',
        );

        expect($messageRequest->rules())->toHaveKeys([
            'body',
            'attachments',
            'attachments.*',
            'attachments.*.path',
            'attachments.*.file',
            'attachments.*.upload_id',
        ]);
    });
});
