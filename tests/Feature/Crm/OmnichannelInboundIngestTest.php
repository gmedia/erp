<?php

use App\DTOs\Omnichannel\InboundMessage;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Services\Omnichannel\InboundMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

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
});
