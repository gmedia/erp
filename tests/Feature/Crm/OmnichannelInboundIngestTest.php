<?php

use App\DTOs\Omnichannel\InboundMessage;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Services\Omnichannel\InboundMessageService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('crm');

function omnichannelIngestChannel(string $type, Branch $branch): OmnichannelChannel
{
    $factory = $type === OmnichannelChannel::TYPE_EMAIL
        ? OmnichannelChannel::factory()->email()
        : OmnichannelChannel::factory()->whatsapp();

    return $factory->forBranch($branch)->create();
}

describe('InboundMessageService', function () {
    beforeEach(function () {
        $this->company = Company::factory()->create();
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    });

    it('membuat percakapan, pesan, dan prospek CRM baru dari pesan WhatsApp', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $sentAt = Carbon::parse('2027-03-03 10:00:00');
        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-001',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Halo, minta penawaran.',
            metadata: ['provider' => 'whatsapp_cloud_api'],
            sentAt: $sentAt,
            phone: '6281234567890',
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        $lead = CrmLead::query()->findOrFail($conversation->crm_lead_id);

        expect($message->direction)->toBe(OmnichannelMessage::DIRECTION_INBOUND)
            ->and($message->external_message_id)->toBe('wamid-001')
            ->and($message->body)->toBe('Halo, minta penawaran.')
            ->and($message->sender_handle)->toBe('6281234567890')
            ->and($message->sender_name)->toBe('Budi Santoso')
            ->and($message->pii_redacted)->toBeFalse()
            ->and($message->metadata['pseudonymized_body'])->toBe('Halo, minta penawaran.')
            ->and($conversation->omnichannel_channel_id)->toBe($channel->id)
            ->and($conversation->company_id)->toBe($this->company->id)
            ->and($conversation->branch_id)->toBe($this->branch->id)
            ->and($conversation->contact_handle)->toBe('6281234567890')
            ->and($conversation->contact_name)->toBe('Budi Santoso')
            ->and($conversation->status)->toBe(OmnichannelConversation::STATUS_OPEN)
            ->and($conversation->unread_count)->toBe(1)
            ->and($conversation->last_message_at?->toDateTimeString())->toBe($sentAt->toDateTimeString())
            ->and($lead->branch_id)->toBe($this->branch->id)
            ->and($lead->company_id)->toBe($this->company->id)
            ->and($lead->source)->toBe(CrmLead::SOURCE_WHATSAPP)
            ->and($lead->contact_name)->toBe('Budi Santoso')
            ->and($lead->phone)->toBe('6281234567890')
            ->and($lead->status)->toBe(CrmLead::STATUS_NEW)
            ->and($lead->lead_number)->toStartWith('LEAD-' . date('Y') . '-');
    });

    it('idempoten berdasarkan external_message_id dalam percakapan yang sama', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $service = app(InboundMessageService::class);
        $inbound = new InboundMessage(
            externalMessageId: 'wamid-duplicate',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Halo',
        );

        $first = $service->ingest($channel, $inbound);
        $second = $service->ingest($channel, $inbound);

        $conversation = OmnichannelConversation::query()->findOrFail($first->omnichannel_conversation_id);

        expect($second->id)->toBe($first->id)
            ->and(OmnichannelMessage::query()->count())->toBe(1)
            ->and($conversation->unread_count)->toBe(1)
            ->and(CrmLead::query()->count())->toBe(1);
    });

    it('memakai ulang percakapan yang sama dan menambah unread_count untuk pesan berikutnya', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $service = app(InboundMessageService::class);

        $first = $service->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-1',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Pesan pertama',
            sentAt: Carbon::parse('2027-03-03 10:00:00'),
        ));
        $second = $service->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-2',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Pesan kedua',
            sentAt: Carbon::parse('2027-03-03 10:05:00'),
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($first->omnichannel_conversation_id);

        expect($second->omnichannel_conversation_id)->toBe($first->omnichannel_conversation_id)
            ->and(OmnichannelConversation::query()->count())->toBe(1)
            ->and(OmnichannelMessage::query()->count())->toBe(2)
            ->and($conversation->unread_count)->toBe(2)
            ->and($conversation->last_message_at?->toDateTimeString())->toBe('2027-03-03 10:05:00');
    });

    it('auto-link prospek CRM berdasarkan email unik dalam scope', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_EMAIL, $this->branch);
        $lead = CrmLead::factory()->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => 'budi@example.com',
            'phone' => null,
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: '<msg-001@example.com>',
            contactHandle: 'budi@example.com',
            contactName: 'Budi Santoso',
            body: 'Halo tim penjualan',
            email: 'budi@example.com',
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);

        expect($conversation->crm_lead_id)->toBe($lead->id)
            ->and(CrmLead::query()->count())->toBe(1);
    });

    it('auto-link prospek CRM berdasarkan telepon meski format nomor berbeda', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $lead = CrmLead::factory()->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => null,
            'phone' => '081234567890',
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-phone',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Halo',
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);

        expect($conversation->crm_lead_id)->toBe($lead->id)
            ->and(CrmLead::query()->count())->toBe(1);
    });

    it('tidak auto-link bila email cocok lebih dari satu prospek dalam scope', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_EMAIL, $this->branch);
        CrmLead::factory()->count(2)->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => 'duplikat@example.com',
            'phone' => null,
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: '<msg-dup@example.com>',
            contactHandle: 'duplikat@example.com',
            contactName: 'Kontak Baru',
            body: 'Halo',
            email: 'duplikat@example.com',
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        $newLead = CrmLead::query()->findOrFail($conversation->crm_lead_id);

        expect(CrmLead::query()->count())->toBe(3)
            ->and($newLead->email)->toBe('duplikat@example.com')
            ->and($newLead->source)->toBe(CrmLead::SOURCE_EMAIL);
    });

    it('menyimpan body operasional asli tetapi hanya pseudonim untuk payload LLM', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_EMAIL, $this->branch);
        $body = 'Email saya budi@example.com dan nomor 081234567890.';

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: '<msg-pii@example.com>',
            contactHandle: 'budi@example.com',
            contactName: 'Budi Santoso',
            body: $body,
            email: 'budi@example.com',
        ));

        $pseudonymized = (string) ($message->metadata['pseudonymized_body'] ?? '');

        expect($message->body)->toBe($body)
            ->and($message->pii_redacted)->toBeTrue()
            ->and($pseudonymized)->not->toContain('budi@example.com')
            ->and($pseudonymized)->not->toContain('081234567890')
            ->and($pseudonymized)->toContain('[EMAIL_')
            ->and($pseudonymized)->toContain('[PHONE_');
    });

    it('mem-fallback cabang pertama perusahaan saat kanal tidak terikat cabang', function () {
        $channel = OmnichannelChannel::factory()->whatsapp()->create([
            'company_id' => $this->company->id,
            'branch_id' => null,
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-no-branch',
            contactHandle: '628111222333',
            contactName: 'Siti Rahayu',
            body: 'Halo',
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        $lead = CrmLead::query()->findOrFail($conversation->crm_lead_id);

        expect($lead->branch_id)->toBe($this->branch->id)
            ->and($lead->company_id)->toBe($this->company->id);
    });

    it('meng-ingest payload webhook mentah melalui adapter kanal', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);

        $messages = app(InboundMessageService::class)->ingestPayload($channel, [
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [[
                            'profile' => ['name' => 'Budi Santoso'],
                            'wa_id' => '6281234567890',
                        ]],
                        'messages' => [[
                            'from' => '6281234567890',
                            'id' => 'wamid-payload-1',
                            'timestamp' => '1700000000',
                            'type' => 'text',
                            'text' => ['body' => 'Halo dari webhook'],
                        ]],
                    ],
                ]],
            ]],
        ]);

        expect($messages)->toHaveCount(1)
            ->and($messages[0]->external_message_id)->toBe('wamid-payload-1')
            ->and($messages[0]->body)->toBe('Halo dari webhook');
    });

    it('menerima payload array dan menolak contact handle kosong', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $service = app(InboundMessageService::class);

        expect(fn () => $service->ingest($channel, [
            'external_message_id' => 'wamid-empty',
            'contact_handle' => '   ',
            'body' => 'Halo',
        ]))->toThrow(InvalidArgumentException::class, 'contact handle is required');

        $message = $service->ingest($channel, [
            'external_message_id' => 'wamid-array',
            'contact_handle' => '6281234567890',
            'contact_name' => 'Budi Santoso',
            'body' => 'Pesan dari array',
            'sent_at' => 1700000000,
            'metadata' => ['provider' => 'whatsapp_cloud_api'],
        ]);

        expect($message->body)->toBe('Pesan dari array')
            ->and($message->external_message_id)->toBe('wamid-array')
            ->and($message->sent_at?->toDateTimeString())->toBe('2023-11-14 22:13:20');
    });

    it('memperbarui nama kontak percakapan lama dan mempertahankan last_message_at terbaru', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
            'contact_name' => null,
            'unread_count' => 3,
            'last_message_at' => Carbon::parse('2027-03-03 12:00:00'),
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-older',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Pesan lebih lama',
            sentAt: Carbon::parse('2027-03-03 09:00:00'),
        ));

        $conversation->refresh();

        expect($conversation->contact_name)->toBe('Budi Santoso')
            ->and($conversation->unread_count)->toBe(4)
            ->and($conversation->last_message_at?->toDateTimeString())->toBe('2027-03-03 12:00:00')
            ->and($message->omnichannel_conversation_id)->toBe($conversation->id);
    });

    it('auto-link prospek memakai email dari handle percakapan atau metadata', function () {
        $emailChannel = omnichannelIngestChannel(OmnichannelChannel::TYPE_EMAIL, $this->branch);
        $leadEmail = CrmLead::factory()->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => 'dewi@example.com',
            'phone' => null,
        ]);

        $message = app(InboundMessageService::class)->ingest($emailChannel, new InboundMessage(
            externalMessageId: '<msg-handle@example.com>',
            contactHandle: 'Dewi@Example.com',
            contactName: 'Dewi Lestari',
            body: 'Halo',
        ));
        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        expect($conversation->crm_lead_id)->toBe($leadEmail->id);

        $waChannel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $leadMetaEmail = CrmLead::factory()->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => 'metadata@example.com',
            'phone' => null,
        ]);
        $messageMeta = app(InboundMessageService::class)->ingest($waChannel, new InboundMessage(
            externalMessageId: 'wamid-meta-email',
            contactHandle: '6281234567891',
            contactName: 'Kontak Metadata',
            body: 'Halo',
            metadata: ['email' => 'metadata@example.com'],
        ));
        $conversationMeta = OmnichannelConversation::query()->findOrFail($messageMeta->omnichannel_conversation_id);
        expect($conversationMeta->crm_lead_id)->toBe($leadMetaEmail->id);
    });

    it('auto-link prospek memakai telepon dari metadata saat handle berupa email', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_EMAIL, $this->branch);
        $lead = CrmLead::factory()->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => null,
            'phone' => '081234567890',
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: '<msg-meta-phone@example.com>',
            contactHandle: 'baru@example.com',
            contactName: 'Kontak Baru',
            body: 'Halo',
            metadata: ['phone' => '081234567890'],
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);

        expect($conversation->crm_lead_id)->toBe($lead->id);
    });

    it('memakai company_name metadata dan source omnichannel untuk tipe kanal lain', function () {
        $channel = OmnichannelChannel::factory()->create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branch->id,
            'channel_type' => 'web',
            'credentials' => [],
            'config' => [],
        ]);
        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'web-1',
            contactHandle: '6281234567892',
            contactName: 'Budi Santoso',
            body: 'Halo dari web',
            metadata: ['company_name' => '  PT Maju Jaya  '],
        ));
        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        $lead = CrmLead::query()->findOrFail($conversation->crm_lead_id);

        expect($lead->company_name)->toBe('PT Maju Jaya')
            ->and($lead->source)->toBe(CrmLead::SOURCE_OMNICHANNEL)
            ->and($lead->contact_name)->toBe('Budi Santoso');
    });

    it('tidak membuat prospek bila kanal tanpa cabang tidak memiliki cabang perusahaan', function () {
        $companyWithoutBranch = Company::factory()->create();
        $channel = OmnichannelChannel::factory()->whatsapp()->create([
            'company_id' => $companyWithoutBranch->id,
            'branch_id' => null,
        ]);

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-no-lead',
            contactHandle: '6281234567893',
            contactName: 'Tanpa Cabang',
            body: 'Halo',
        ));

        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);

        expect($conversation->crm_lead_id)->toBeNull()
            ->and(CrmLead::query()->where('contact_name', 'Tanpa Cabang')->exists())->toBeFalse();
    });

    it('menormalkan nomor telepon berawalan 8 dan mengabaikan nomor tanpa digit', function () {
        $waChannel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $lead = CrmLead::factory()->create([
            'branch_id' => $this->branch->id,
            'company_id' => $this->company->id,
            'email' => null,
            'phone' => '81234567890',
        ]);

        $message = app(InboundMessageService::class)->ingest($waChannel, new InboundMessage(
            externalMessageId: 'wamid-8',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Halo',
        ));
        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);
        expect($conversation->crm_lead_id)->toBe($lead->id);

        $emailChannel = omnichannelIngestChannel(OmnichannelChannel::TYPE_EMAIL, $this->branch);
        $messageNoDigits = app(InboundMessageService::class)->ingest($emailChannel, new InboundMessage(
            externalMessageId: '<msg-no-digits@example.com>',
            contactHandle: 'nodigits@example.com',
            contactName: 'Tanpa Nomor',
            body: 'Halo',
            phone: '---',
        ));
        $conversationNoDigits = OmnichannelConversation::query()->findOrFail($messageNoDigits->omnichannel_conversation_id);
        $newLead = CrmLead::query()->findOrFail($conversationNoDigits->crm_lead_id);

        expect($newLead->phone)->toBe('---');
    });

    it('menangani balapan pembuatan percakapan dengan mengambil percakapan yang sudah ada', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $fired = false;
        $conversationUlid = (string) Str::ulid();

        Event::listen(
            'eloquent.creating: ' . OmnichannelConversation::class,
            function (OmnichannelConversation $conversation) use (&$fired, $conversationUlid): void {
                if ($fired || $conversation->contact_handle !== '6281234567894') {
                    return;
                }

                $fired = true;
                DB::table('omnichannel_conversations')->insert([
                    'ulid' => $conversationUlid,
                    'company_id' => $conversation->company_id,
                    'branch_id' => $conversation->branch_id,
                    'omnichannel_channel_id' => $conversation->omnichannel_channel_id,
                    'contact_name' => $conversation->contact_name,
                    'contact_handle' => $conversation->contact_handle,
                    'status' => OmnichannelConversation::STATUS_OPEN,
                    'unread_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            },
        );

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-race-conv',
            contactHandle: '6281234567894',
            contactName: 'Budi Santoso',
            body: 'Halo',
        ));
        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);

        expect($fired)->toBeTrue()
            ->and($conversation->ulid)->toBe($conversationUlid)
            ->and($conversation->contact_handle)->toBe('6281234567894')
            ->and($conversation->unread_count)->toBe(1);
    });

    it('menangani balapan pembuatan pesan duplikat dan mengembalikan pesan yang sudah ada', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $fired = false;
        $messageUlid = (string) Str::ulid();

        Event::listen(
            'eloquent.creating: ' . OmnichannelMessage::class,
            function (OmnichannelMessage $message) use (&$fired, $messageUlid): void {
                if ($fired || $message->external_message_id !== 'wamid-race-msg') {
                    return;
                }

                $fired = true;
                DB::table('omnichannel_messages')->insert([
                    'ulid' => $messageUlid,
                    'omnichannel_conversation_id' => $message->omnichannel_conversation_id,
                    'direction' => OmnichannelMessage::DIRECTION_INBOUND,
                    'sender_name' => $message->sender_name,
                    'sender_handle' => $message->sender_handle,
                    'body' => $message->body,
                    'external_message_id' => $message->external_message_id,
                    'pii_redacted' => false,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            },
        );

        $stored = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-race-msg',
            contactHandle: '6281234567895',
            contactName: 'Budi Santoso',
            body: 'Halo race',
        ));

        expect($fired)->toBeTrue()
            ->and($stored->ulid)->toBe($messageUlid)
            ->and($stored->external_message_id)->toBe('wamid-race-msg')
            ->and(OmnichannelMessage::query()->count())->toBe(1);
    });

    it('mengisi contact_name percakapan hasil race yang awalnya null', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);
        $fired = false;
        $conversationUlid = (string) Str::ulid();

        Event::listen(
            'eloquent.creating: ' . OmnichannelConversation::class,
            function (OmnichannelConversation $conversation) use (&$fired, $conversationUlid): void {
                if ($fired || $conversation->contact_handle !== '6281234567896') {
                    return;
                }

                $fired = true;
                DB::table('omnichannel_conversations')->insert([
                    'ulid' => $conversationUlid,
                    'company_id' => $conversation->company_id,
                    'branch_id' => $conversation->branch_id,
                    'omnichannel_channel_id' => $conversation->omnichannel_channel_id,
                    'contact_name' => null,
                    'contact_handle' => $conversation->contact_handle,
                    'status' => OmnichannelConversation::STATUS_OPEN,
                    'unread_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            },
        );

        $message = app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: 'wamid-race-null-name',
            contactHandle: '6281234567896',
            contactName: 'Budi Santoso',
            body: 'Halo',
        ));
        $conversation = OmnichannelConversation::query()->findOrFail($message->omnichannel_conversation_id);

        expect($fired)->toBeTrue()
            ->and($conversation->ulid)->toBe($conversationUlid)
            ->and($conversation->contact_name)->toBe('Budi Santoso');
    });

    it('meneruskan ulang UniqueConstraintViolationException saat pesan tanpa external id gagal dibuat', function () {
        $channel = omnichannelIngestChannel(OmnichannelChannel::TYPE_WHATSAPP, $this->branch);

        Event::listen(
            'eloquent.creating: ' . OmnichannelMessage::class,
            function (): void {
                throw new UniqueConstraintViolationException('mariadb', 'insert', [], new RuntimeException('duplicate'));
            },
        );

        expect(fn () => app(InboundMessageService::class)->ingest($channel, new InboundMessage(
            externalMessageId: null,
            contactHandle: '6281234567897',
            contactName: 'Budi Santoso',
            body: 'Halo',
        )))->toThrow(UniqueConstraintViolationException::class);
    });
});
