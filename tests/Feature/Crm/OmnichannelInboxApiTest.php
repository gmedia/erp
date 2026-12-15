<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\CrmOpportunity;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('crm');

/**
 * @param  array<int, string>  $extraPermissions
 */
function omnichannelApiFullUser(array $extraPermissions = []): User
{
    return createTestUserWithPermissions([
        'omnichannel_inbox',
        'omnichannel_inbox.create',
        'omnichannel_inbox.edit',
        'omnichannel_inbox.delete',
        'view_all_branches',
        ...$extraPermissions,
    ]);
}

function omnichannelApiBranchUser(int $branchId): User
{
    return CreatesBranchScopedUser::make($branchId, ['omnichannel_inbox'], [
        'omnichannel_inbox.create',
        'omnichannel_inbox.edit',
        'omnichannel_inbox.delete',
    ]);
}

/**
 * @return array{0: Company, 1: Branch}
 */
function omnichannelApiWorld(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function omnichannelApiChannel(Branch $branch, array $overrides = []): OmnichannelChannel
{
    return OmnichannelChannel::factory()->whatsapp()->forBranch($branch)->create(array_merge([
        'config' => ['provider' => 'cloud_api', 'api_version' => 'v20.0', 'app_secret' => 'secret-abc'],
        'credentials' => [
            'phone_number_id' => '1234567890',
            'access_token' => 'access-token-abc',
        ],
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function omnichannelApiConversation(OmnichannelChannel $channel, array $overrides = []): OmnichannelConversation
{
    return OmnichannelConversation::factory()->forChannel($channel)->create($overrides);
}

describe('kanal omnichannel API', function () {
    it('membuat kanal dengan kredensial write-only lalu tidak pernah mengembalikan kredensial', function () {
        [, $branch] = omnichannelApiWorld();
        Sanctum::actingAs(omnichannelApiFullUser());

        $response = postJson('/api/omnichannel/channels', [
            'name' => 'Kanal WhatsApp Penjualan',
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'branch_id' => $branch->id,
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'rahasia-token-xyz',
                'app_secret' => 'rahasia-app-secret',
            ],
            'config' => [
                'provider' => 'cloud_api',
                'verify_token' => 'verify-rahasia',
                'api_version' => 'v20.0',
            ],
            'is_active' => true,
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Kanal WhatsApp Penjualan')
            ->assertJsonPath('data.channel_type', OmnichannelChannel::TYPE_WHATSAPP)
            ->assertJsonPath('data.branch_id', $branch->id)
            ->assertJsonPath('data.has_credentials', true)
            ->assertJsonPath('data.config.api_version', 'v20.0');

        expect($response->json('data'))->not->toHaveKey('credentials')
            ->and($response->json('data.config'))->not->toHaveKey('verify_token')
            ->and($response->getContent())->not->toContain('rahasia-token-xyz')
            ->and($response->getContent())->not->toContain('verify-rahasia');

        $channel = OmnichannelChannel::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
        expect($channel->credentials)->toMatchArray([
            'phone_number_id' => '1234567890',
            'access_token' => 'rahasia-token-xyz',
        ]);

        $show = getJson("/api/omnichannel/channels/{$channel->ulid}")->assertOk();
        expect($show->json('data'))->not->toHaveKey('credentials')
            ->and($show->getContent())->not->toContain('rahasia-token-xyz');
    });

    it('memperbarui kanal, menggabungkan kredensial tanpa menimpa kunci lain, lalu menghapusnya', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        Sanctum::actingAs(omnichannelApiFullUser());

        $response = putJson("/api/omnichannel/channels/{$channel->ulid}", [
            'name' => 'Kanal WhatsApp Penjualan Baru',
            'credentials' => ['access_token' => 'token-baru'],
            'is_active' => false,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Kanal WhatsApp Penjualan Baru')
            ->assertJsonPath('data.is_active', false);

        expect($response->getContent())->not->toContain('token-baru')
            ->and($response->json('data'))->not->toHaveKey('credentials');

        $channel->refresh();
        expect($channel->credentials['phone_number_id'])->toBe('1234567890')
            ->and($channel->credentials['access_token'])->toBe('token-baru');

        deleteJson("/api/omnichannel/channels/{$channel->ulid}")->assertNoContent();
        expect(OmnichannelChannel::query()->whereKey($channel->id)->exists())->toBeFalse();
    });

    it('menguji koneksi kanal lewat adapter', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $inactive = omnichannelApiChannel($branch, ['name' => 'Kanal Nonaktif', 'is_active' => false]);

        Http::fake([
            'graph.facebook.com/*' => Http::response(['id' => '1234567890'], 200),
        ]);
        Sanctum::actingAs(omnichannelApiFullUser());

        postJson("/api/omnichannel/channels/{$channel->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', true);

        postJson("/api/omnichannel/channels/{$inactive->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);
    });

    it('melaporkan koneksi gagal saat penyedia menolak', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);

        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Invalid token']], 401),
        ]);
        Sanctum::actingAs(omnichannelApiFullUser());

        postJson("/api/omnichannel/channels/{$channel->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);
    });

    it('melaporkan koneksi gagal saat tipe kanal tidak memiliki adapter', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = OmnichannelChannel::factory()->forBranch($branch)->create([
            'channel_type' => 'sms',
            'credentials' => [],
            'config' => [],
        ]);
        Sanctum::actingAs(omnichannelApiFullUser());

        postJson("/api/omnichannel/channels/{$channel->ulid}/test-connection")
            ->assertOk()
            ->assertJsonPath('data.connected', false);
    });

    it('memfilter daftar kanal berdasarkan status aktif, tipe, dan pencarian', function () {
        [, $branch] = omnichannelApiWorld();
        $active = omnichannelApiChannel($branch, ['name' => 'Kanal WhatsApp Aktif']);
        $inactive = OmnichannelChannel::factory()->email()->forBranch($branch)->create([
            'name' => 'Kanal Email Nonaktif',
            'is_active' => false,
        ]);
        Sanctum::actingAs(omnichannelApiFullUser());

        getJson('/api/omnichannel/channels?is_active=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $active->ulid);

        getJson('/api/omnichannel/channels?is_active=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $inactive->ulid);

        getJson('/api/omnichannel/channels?is_active=tidak-dikenal')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        getJson('/api/omnichannel/channels?channel_type=email&q=Nonaktif')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $inactive->ulid);
    });

    it('memindahkan kanal ke cabang lain dan mempertahankan nama yang sama saat memperbarui', function () {
        [$company, $ownBranch] = omnichannelApiWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $channel = omnichannelApiChannel($ownBranch, ['name' => 'Kanal Pindah Cabang']);
        Sanctum::actingAs(omnichannelApiFullUser());

        putJson("/api/omnichannel/channels/{$channel->ulid}", [
            'name' => 'Kanal Pindah Cabang',
            'branch_id' => $otherBranch->id,
            'config' => [
                'provider' => 'cloud_api',
                'api_version' => 'v21.0',
                'app_secret' => 'secret-abc',
            ],
        ])->assertOk()
            ->assertJsonPath('data.name', 'Kanal Pindah Cabang')
            ->assertJsonPath('data.branch_id', $otherBranch->id)
            ->assertJsonPath('data.config.api_version', 'v21.0');

        expect($channel->fresh()->branch_id)->toBe($otherBranch->id);
    });

    it('mengabaikan pemindahan cabang oleh pengguna terikat cabang dan menggabungkan kredensial', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        Sanctum::actingAs(omnichannelApiBranchUser($branch->id));

        putJson("/api/omnichannel/channels/{$channel->ulid}", [
            'branch_id' => $branch->id,
            'credentials' => ['access_token' => 'token-cabang'],
        ])->assertOk()->assertJsonPath('data.branch_id', $branch->id);

        $channel->refresh();
        expect($channel->credentials['phone_number_id'])->toBe('1234567890')
            ->and($channel->credentials['access_token'])->toBe('token-cabang');
    });

    it('menghapus kredensial kanal saat update mengirim null', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        Sanctum::actingAs(omnichannelApiFullUser());

        putJson("/api/omnichannel/channels/{$channel->ulid}", [
            'credentials' => null,
        ])->assertOk()->assertJsonPath('data.has_credentials', false);

        expect($channel->fresh()->credentials)->toBeNull();
    });

    it('membatasi daftar dan detail kanal pada cabang serta perusahaan pengguna', function () {
        [$company, $ownBranch] = omnichannelApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create();
        $otherCompanyBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $ownChannel = omnichannelApiChannel($ownBranch, ['name' => 'Kanal Cabang Sendiri']);
        $foreignBranchChannel = omnichannelApiChannel($foreignBranch, ['name' => 'Kanal Cabang Lain']);
        $foreignCompanyChannel = omnichannelApiChannel($otherCompanyBranch, ['name' => 'Kanal Perusahaan Lain']);

        Sanctum::actingAs(omnichannelApiBranchUser($ownBranch->id));

        getJson('/api/omnichannel/channels')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownChannel->ulid);

        getJson("/api/omnichannel/channels/{$ownChannel->ulid}")->assertOk();
        getJson("/api/omnichannel/channels/{$foreignBranchChannel->ulid}")->assertNotFound();
        getJson("/api/omnichannel/channels/{$foreignCompanyChannel->ulid}")->assertForbidden();
    });
});

describe('percakapan omnichannel API', function () {
    it('memfilter daftar percakapan, menampilkan detail, dan memakai ULID sebagai kunci URL', function () {
        [$company, $ownBranch] = omnichannelApiWorld();
        $foreignBranch = Branch::factory()->create(['company_id' => $company->id]);
        $ownChannelA = omnichannelApiChannel($ownBranch, ['name' => 'Kanal A']);
        $ownChannelB = omnichannelApiChannel($ownBranch, ['name' => 'Kanal B']);
        $foreignChannel = omnichannelApiChannel($foreignBranch, ['name' => 'Kanal Luar']);
        $user = omnichannelApiBranchUser($ownBranch->id);

        $conversationA = omnichannelApiConversation($ownChannelA, [
            'contact_name' => 'Budi Santoso',
            'contact_handle' => '6281234567890',
            'status' => OmnichannelConversation::STATUS_OPEN,
            'assigned_user_id' => $user->id,
            'last_message_at' => Carbon::parse('2027-03-03 10:00:00'),
        ]);
        $conversationB = omnichannelApiConversation($ownChannelB, [
            'contact_name' => 'Siti Rahayu',
            'contact_handle' => '6281234567891',
            'status' => OmnichannelConversation::STATUS_PENDING,
            'last_message_at' => Carbon::parse('2027-03-03 09:00:00'),
        ]);
        $foreignConversation = omnichannelApiConversation($foreignChannel, [
            'contact_name' => 'Agus Setiawan',
            'contact_handle' => '6281234567892',
            'status' => OmnichannelConversation::STATUS_OPEN,
        ]);

        OmnichannelMessage::factory()->forConversation($conversationB)->create([
            'body' => 'Mohon penawaran khusus untuk pengiriman.',
            'sent_at' => Carbon::parse('2027-03-03 09:00:00'),
        ]);

        Sanctum::actingAs($user);

        getJson('/api/omnichannel/conversations')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.ulid', $conversationA->ulid)
            ->assertJsonPath('data.0.messages_count', 0)
            ->assertJsonPath('data.0.channel.ulid', $ownChannelA->ulid);

        getJson('/api/omnichannel/conversations?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $conversationB->ulid);

        getJson('/api/omnichannel/conversations?channel=' . $ownChannelA->ulid)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $conversationA->ulid);

        getJson('/api/omnichannel/conversations?assigned_user_id=' . $user->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $conversationA->ulid);

        getJson('/api/omnichannel/conversations?assigned_user_id=bukan-angka')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        getJson('/api/omnichannel/conversations?channel=' . $ownChannelA->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $conversationA->ulid);

        getJson('/api/omnichannel/conversations?channel=bukan-ulid')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        getJson('/api/omnichannel/conversations?q=khusus')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $conversationB->ulid);

        getJson("/api/omnichannel/conversations/{$conversationA->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $conversationA->ulid)
            ->assertJsonPath('data.id', $conversationA->id)
            ->assertJsonPath('data.assignee.id', $user->id);

        getJson("/api/omnichannel/conversations/{$foreignConversation->ulid}")->assertNotFound();

        config(['ulid.numeric_route_fallback' => false]);
        getJson("/api/omnichannel/conversations/{$conversationA->id}")->assertNotFound();
    });

    it('menolak akses percakapan milik perusahaan lain dengan 403', function () {
        [, $ownBranch] = omnichannelApiWorld();
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignChannel = omnichannelApiChannel($foreignBranch);
        $foreignConversation = omnichannelApiConversation($foreignChannel);

        Sanctum::actingAs(omnichannelApiBranchUser($ownBranch->id));

        getJson("/api/omnichannel/conversations/{$foreignConversation->ulid}")->assertForbidden();
    });

    it('memperbarui penugasan, status, dan tautan CRM yang satu perusahaan serta satu cabang', function () {
        [$company, $branch] = omnichannelApiWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel);
        $user = omnichannelApiFullUser();

        $lead = CrmLead::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]);
        $otherBranchLead = CrmLead::factory()->create(['branch_id' => $otherBranch->id, 'company_id' => $company->id]);
        $foreignLead = CrmLead::factory()->create(['branch_id' => $foreignBranch->id, 'company_id' => $foreignCompany->id]);
        $opportunity = CrmOpportunity::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]);
        $customer = Customer::factory()->create([
            'branch_id' => $branch->id,
            'category_id' => CustomerCategory::factory()->create()->id,
        ]);

        Sanctum::actingAs($user);

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", ['crm_lead_id' => $otherBranchLead->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('crm_lead_id');

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", ['crm_lead_id' => $foreignLead->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('crm_lead_id');

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'assigned_user_id' => $user->id,
            'status' => OmnichannelConversation::STATUS_PENDING,
            'crm_lead_id' => $lead->id,
            'crm_opportunity_id' => $opportunity->id,
            'customer_id' => $customer->id,
        ])->assertOk()
            ->assertJsonPath('data.assigned_user_id', $user->id)
            ->assertJsonPath('data.status', OmnichannelConversation::STATUS_PENDING)
            ->assertJsonPath('data.crm_lead_id', $lead->id)
            ->assertJsonPath('data.crm_opportunity_id', $opportunity->id)
            ->assertJsonPath('data.customer_id', $customer->id);

        expect($conversation->fresh()->crm_lead_id)->toBe($lead->id);
    });

    it('menormalkan company_id null legacy pada pemeriksaan tautan CRM', function () {
        [$companyA, $branchA] = omnichannelApiWorld();
        $companyB = Company::factory()->create(['is_default' => false]);
        $branchB = Branch::factory()->create(['company_id' => $companyB->id]);

        $channelA = omnichannelApiChannel($branchA);
        $legacyConversation = omnichannelApiConversation($channelA, ['company_id' => null]);
        $legacyCustomerA = Customer::factory()->create(['branch_id' => $branchA->id]);
        $legacyCustomerA->forceFill(['company_id' => null])->save();
        $foreignCustomerSameBranch = Customer::factory()->create(['branch_id' => $branchA->id]);
        $foreignCustomerSameBranch->forceFill(['company_id' => $companyB->id])->save();

        Sanctum::actingAs(omnichannelApiBranchUser($branchA->id));

        patchJson("/api/omnichannel/conversations/{$legacyConversation->ulid}", [
            'customer_id' => $legacyCustomerA->id,
        ])->assertOk()
            ->assertJsonPath('data.customer_id', $legacyCustomerA->id);

        patchJson("/api/omnichannel/conversations/{$legacyConversation->ulid}", [
            'customer_id' => $foreignCustomerSameBranch->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');

        $channelB = omnichannelApiChannel($branchB);
        $conversationB = omnichannelApiConversation($channelB);
        $legacyCustomerB = Customer::factory()->create(['branch_id' => $branchB->id]);
        $legacyCustomerB->forceFill(['company_id' => null])->save();

        Sanctum::actingAs(omnichannelApiBranchUser($branchB->id));

        patchJson("/api/omnichannel/conversations/{$conversationB->ulid}", [
            'customer_id' => $legacyCustomerB->id,
        ])->assertStatus(422)
            ->assertJsonValidationErrors('customer_id');

        expect($companyA->id)->not->toBe($companyB->id);
    });

    it('memperbarui status percakapan tanpa memeriksa penugasan saat assigned_user_id tidak dikirim', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel);
        Sanctum::actingAs(omnichannelApiFullUser());

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'status' => OmnichannelConversation::STATUS_CLOSED,
        ])->assertOk()->assertJsonPath('data.status', OmnichannelConversation::STATUS_CLOSED);
    });

    it('mengizinkan tautan CRM dengan company_id kosong selama cabangnya cocok', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel);
        $lead = CrmLead::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => null,
        ]);
        Sanctum::actingAs(omnichannelApiFullUser());

        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", [
            'crm_lead_id' => $lead->id,
        ])->assertOk()->assertJsonPath('data.crm_lead_id', $lead->id);
    });

    it('menampilkan daftar pesan berurutan kronologis', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel);

        $older = OmnichannelMessage::factory()->forConversation($conversation)->create([
            'body' => 'Pesan pertama',
            'sent_at' => Carbon::parse('2027-03-03 09:00:00'),
        ]);
        $newer = OmnichannelMessage::factory()->forConversation($conversation)->create([
            'body' => 'Pesan kedua',
            'sent_at' => Carbon::parse('2027-03-03 10:00:00'),
        ]);

        Sanctum::actingAs(omnichannelApiFullUser());

        getJson("/api/omnichannel/conversations/{$conversation->ulid}/messages")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.ulid', $older->ulid)
            ->assertJsonPath('data.0.body', 'Pesan pertama')
            ->assertJsonPath('data.1.ulid', $newer->ulid)
            ->assertJsonPath('data.1.body', 'Pesan kedua');
    });

    it('mengirim balasan lewat SendOmnichannelMessageAction memakai adapter HTTP', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel, [
            'contact_handle' => '6281234567890',
            'last_message_at' => Carbon::parse('2027-03-03 09:00:00'),
        ]);
        $user = omnichannelApiFullUser();
        $user->forceFill(['name' => 'Admin Penjualan'])->save();

        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.outbound-api-1']],
            ], 200),
        ]);
        Sanctum::actingAs($user);

        postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", [
            'body' => 'Halo, berikut penawarannya.',
        ])->assertCreated()
            ->assertJsonPath('data.direction', OmnichannelMessage::DIRECTION_OUTBOUND)
            ->assertJsonPath('data.body', 'Halo, berikut penawarannya.')
            ->assertJsonPath('data.sender_name', 'Admin Penjualan')
            ->assertJsonPath('data.external_message_id', 'wamid.outbound-api-1');

        $message = OmnichannelMessage::query()->firstOrFail();
        expect($message->omnichannel_conversation_id)->toBe($conversation->id)
            ->and($conversation->fresh()->last_message_at?->equalTo($message->sent_at))->toBeTrue();

        Http::assertSent(function (ClientRequest $request): bool {
            $data = $request->data();

            return str_contains($request->url(), 'graph.facebook.com')
                && ($data['to'] ?? null) === '6281234567890'
                && ($data['text']['body'] ?? null) === 'Halo, berikut penawarannya.';
        });
    });

    it('mengembalikan 502 dan tidak meninggalkan pesan saat pengiriman adapter gagal', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $lastMessageAt = Carbon::parse('2027-03-03 09:00:00');
        $conversation = omnichannelApiConversation($channel, [
            'contact_handle' => '6281234567890',
            'last_message_at' => $lastMessageAt,
        ]);

        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unauthorized']], 401),
        ]);
        Sanctum::actingAs(omnichannelApiFullUser());

        postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", [
            'body' => 'Halo',
        ])->assertStatus(502)
            ->assertJsonPath('error_code', 'omnichannel.send_failed');

        expect(OmnichannelMessage::query()->count())->toBe(0)
            ->and($conversation->fresh()->last_message_at?->toDateTimeString())->toBe($lastMessageAt->toDateTimeString());
    });
});

describe('otorisasi omnichannel API', function () {
    it('menolak pengguna tanpa izin omnichannel_inbox dengan 403', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel);

        Sanctum::actingAs(createTestUserWithPermissions([]));

        getJson('/api/omnichannel/conversations')->assertForbidden()->assertJsonPath('error_code', 'permission.denied');
        getJson('/api/omnichannel/channels')->assertForbidden();
        postJson('/api/omnichannel/channels', [])->assertForbidden();
        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", ['status' => 'pending'])->assertForbidden();
        postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", ['body' => 'Halo'])->assertForbidden();
        deleteJson("/api/omnichannel/channels/{$channel->ulid}")->assertForbidden();
    });

    it('mengizinkan baca dengan izin dasar tetapi menolak aksi tulis tanpa izin anak', function () {
        [, $branch] = omnichannelApiWorld();
        $channel = omnichannelApiChannel($branch);
        $conversation = omnichannelApiConversation($channel);

        Sanctum::actingAs(createTestUserWithPermissions(['omnichannel_inbox']));

        getJson('/api/omnichannel/conversations')->assertOk();
        getJson("/api/omnichannel/conversations/{$conversation->ulid}/messages")->assertOk();
        getJson('/api/omnichannel/channels')->assertOk();

        postJson('/api/omnichannel/channels', [
            'name' => 'Kanal Baru',
            'channel_type' => OmnichannelChannel::TYPE_EMAIL,
        ])->assertForbidden();
        patchJson("/api/omnichannel/conversations/{$conversation->ulid}", ['status' => 'pending'])->assertForbidden();
        postJson("/api/omnichannel/conversations/{$conversation->ulid}/messages", ['body' => 'Halo'])->assertForbidden();
        postJson("/api/omnichannel/channels/{$channel->ulid}/test-connection")->assertForbidden();
        deleteJson("/api/omnichannel/channels/{$channel->ulid}")->assertForbidden();
    });
});
