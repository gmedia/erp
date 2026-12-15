<?php

use App\Actions\Omnichannel\SendOmnichannelMessageAction;
use App\DTOs\Omnichannel\InboundMessage;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Mail\OmnichannelOutboundMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use App\Services\Omnichannel\Contracts\OmnichannelChannelAdapter;
use App\Services\Omnichannel\OmnichannelAdapterManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class)->group('crm');

function omnichannelOutboundFakeAdapter(array $result, ?Throwable $exception = null): OmnichannelChannelAdapter
{
    return new class($result, $exception) implements OmnichannelChannelAdapter
    {
        /**
         * @param  array<string, mixed>  $result
         */
        public function __construct(
            private readonly array $result,
            private readonly ?Throwable $exception,
        ) {}

        public function verifyWebhook(HttpRequest $request, OmnichannelChannel $channel): bool
        {
            return true;
        }

        /**
         * @return list<InboundMessage>
         */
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
            if ($this->exception !== null) {
                throw $this->exception;
            }

            return $this->result;
        }

        public function testConnection(OmnichannelChannel $channel): bool
        {
            return true;
        }
    };
}

describe('SendOmnichannelMessageAction', function () {
    beforeEach(function () {
        $this->company = Company::factory()->create();
        $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    });

    it('mengirim pesan WhatsApp keluar lalu menyimpan pesan dan memperbarui last_message_at', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'messages' => [['id' => 'wamid.outbound-1']],
            ], 200),
        ]);

        $channel = OmnichannelChannel::factory()->whatsapp()->forBranch($this->branch)->create([
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'access-token-abc',
            ],
        ]);
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
            'last_message_at' => Carbon::parse('2027-03-03 09:00:00'),
        ]);

        $message = app(SendOmnichannelMessageAction::class)->execute(
            $conversation,
            'Halo, berikut penawarannya.',
            [],
            'Admin Penjualan',
        );

        $conversation->refresh();

        expect($message->direction)->toBe(OmnichannelMessage::DIRECTION_OUTBOUND)
            ->and($message->body)->toBe('Halo, berikut penawarannya.')
            ->and($message->sender_name)->toBe('Admin Penjualan')
            ->and($message->sender_handle)->toBeNull()
            ->and($message->external_message_id)->toBe('wamid.outbound-1')
            ->and($message->sent_at)->not->toBeNull()
            ->and($message->metadata['status'])->toBe('sent')
            ->and($conversation->last_message_at?->equalTo($message->sent_at))->toBeTrue()
            ->and($conversation->unread_count)->toBe(0);
    });

    it('tidak meninggalkan pesan hantu saat adapter gagal', function () {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['error' => ['message' => 'Unauthorized']], 401),
        ]);

        $channel = OmnichannelChannel::factory()->whatsapp()->forBranch($this->branch)->create([
            'credentials' => [
                'phone_number_id' => '1234567890',
                'access_token' => 'access-token-abc',
            ],
        ]);
        $lastMessageAt = Carbon::parse('2027-03-03 09:00:00');
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
            'last_message_at' => $lastMessageAt,
        ]);

        expect(fn () => app(SendOmnichannelMessageAction::class)->execute($conversation, 'Halo'))
            ->toThrow(OmnichannelAdapterException::class);

        $conversation->refresh();

        expect(OmnichannelMessage::query()->count())->toBe(0)
            ->and($conversation->last_message_at?->toDateTimeString())->toBe($lastMessageAt->toDateTimeString());
    });

    it('mengirim pesan email keluar memakai Mail dan menyimpannya', function () {
        Mail::fake();

        $channel = OmnichannelChannel::factory()->email()->forBranch($this->branch)->create();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => 'budi@example.com',
        ]);

        $message = app(SendOmnichannelMessageAction::class)->send(
            $conversation,
            'Terima kasih sudah menghubungi kami.',
            [],
            'Admin Penjualan',
        );

        $conversation->refresh();

        expect($message->direction)->toBe(OmnichannelMessage::DIRECTION_OUTBOUND)
            ->and($message->external_message_id)->toBeString()->not->toBe('')
            ->and($conversation->last_message_at?->equalTo($message->sent_at))->toBeTrue();

        Mail::assertSent(OmnichannelOutboundMail::class, function (OmnichannelOutboundMail $mail): bool {
            return $mail->bodyText === 'Terima kasih sudah menghubungi kami.';
        });
    });

    it('mendukung alias handle dan hasil adapter tanpa external id serta sent_at kosong', function () {
        $manager = app(OmnichannelAdapterManager::class);
        $manager->extend('whatsapp', fn (): OmnichannelChannelAdapter => omnichannelOutboundFakeAdapter([
            'external_message_id' => null,
            'status' => 'sent',
        ]));

        $channel = OmnichannelChannel::factory()->whatsapp()->forBranch($this->branch)->create();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
            'last_message_at' => null,
        ]);
        $action = new SendOmnichannelMessageAction($manager);

        $message = $action->handle(
            $conversation,
            'Halo lewat handle',
            [['type' => 'image', 'id' => 'media-1']],
            'Admin',
        );

        $conversation->refresh();

        expect($message->external_message_id)->toBeNull()
            ->and($message->attachments)->toBe([['type' => 'image', 'id' => 'media-1']])
            ->and($message->sender_name)->toBe('Admin')
            ->and($message->metadata)->toBe(['status' => 'sent'])
            ->and($message->sent_at)->not->toBeNull()
            ->and($conversation->last_message_at?->equalTo($message->sent_at))->toBeTrue();
    });

    it('menggunakan sendMessage dan fallback waktu saat sent_at tidak valid', function () {
        $manager = app(OmnichannelAdapterManager::class);
        $manager->extend('whatsapp', fn (): OmnichannelChannelAdapter => omnichannelOutboundFakeAdapter([
            'external_message_id' => '',
            'sent_at' => 'bukan-tanggal',
            'status' => 'sent',
            'metadata' => ['provider' => 'fake'],
        ]));

        $channel = OmnichannelChannel::factory()->whatsapp()->forBranch($this->branch)->create();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);
        $action = new SendOmnichannelMessageAction($manager);

        $message = $action->sendMessage($conversation, 'Halo lewat sendMessage');

        expect($message->external_message_id)->toBeNull()
            ->and($message->metadata)->toBe(['provider' => 'fake', 'status' => 'sent'])
            ->and($message->sent_at)->not->toBeNull();
    });

    it('memakai sent_at string valid dari adapter', function () {
        $manager = app(OmnichannelAdapterManager::class);
        $manager->extend('whatsapp', fn (): OmnichannelChannelAdapter => omnichannelOutboundFakeAdapter([
            'external_message_id' => 'ext-valid',
            'sent_at' => '2027-03-03 10:00:00',
            'status' => 'sent',
        ]));

        $channel = OmnichannelChannel::factory()->whatsapp()->forBranch($this->branch)->create();
        $conversation = OmnichannelConversation::factory()->forChannel($channel)->create([
            'contact_handle' => '6281234567890',
        ]);

        $message = (new SendOmnichannelMessageAction($manager))->execute($conversation, 'Halo');

        expect($message->external_message_id)->toBe('ext-valid')
            ->and($message->sent_at?->toDateTimeString())->toBe('2027-03-03 10:00:00');
    });
});
