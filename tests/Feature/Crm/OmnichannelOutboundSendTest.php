<?php

use App\Actions\Omnichannel\SendOmnichannelMessageAction;
use App\Exceptions\Omnichannel\OmnichannelAdapterException;
use App\Mail\OmnichannelOutboundMail;
use App\Models\Branch;
use App\Models\Company;
use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class)->group('crm');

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
});
