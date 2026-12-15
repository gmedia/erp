<?php

use App\DTOs\Omnichannel\InboundMessage;
use Illuminate\Support\Carbon;

uses()->group('crm');

describe('InboundMessage', function () {
    it('membangun DTO dari array snake_case dan camelCase dengan alias serta default', function () {
        $snake = InboundMessage::fromArray([
            'external_message_id' => 'ext-1',
            'contact_handle' => '  User@Example.COM  ',
            'contact_name' => 'Budi Santoso',
            'body' => 'Halo',
            'attachments' => [
                ['filename' => 'penawaran.pdf'],
                'foto.jpg',
                123,
                null,
            ],
            'metadata' => ['provider' => 'webhook'],
            'sent_at' => 1700000000,
            'email' => ' Budi@Example.COM ',
            'phone' => ' 081234567890 ',
        ]);

        expect($snake->externalMessageId)->toBe('ext-1')
            ->and($snake->contactHandle)->toBe('User@Example.COM')
            ->and($snake->contactName)->toBe('Budi Santoso')
            ->and($snake->body)->toBe('Halo')
            ->and($snake->attachments)->toBe([
                ['filename' => 'penawaran.pdf'],
                ['filename' => 'foto.jpg'],
                ['filename' => '123'],
            ])
            ->and($snake->metadata)->toBe(['provider' => 'webhook'])
            ->and($snake->sentAt?->toDateTimeString())->toBe('2023-11-14 22:13:20')
            ->and($snake->email)->toBe('budi@example.com')
            ->and($snake->phone)->toBe('081234567890');

        $camel = InboundMessage::fromArray([
            'externalMessageId' => 'ext-2',
            'contactHandle' => '6281234567890',
            'contactName' => 'Siti Rahayu',
            'body' => 'Pesan camel',
            'sentAt' => '2027-03-03 10:00:00',
        ]);

        expect($camel->externalMessageId)->toBe('ext-2')
            ->and($camel->contactHandle)->toBe('6281234567890')
            ->and($camel->contactName)->toBe('Siti Rahayu')
            ->and($camel->body)->toBe('Pesan camel')
            ->and($camel->attachments)->toBe([])
            ->and($camel->metadata)->toBe([])
            ->and($camel->sentAt?->toDateTimeString())->toBe('2027-03-03 10:00:00')
            ->and($camel->email)->toBeNull()
            ->and($camel->phone)->toBe('6281234567890');
    });

    it('mendukung alias id, pengirim, serta menormalkan nilai tidak valid', function () {
        $byMessageId = InboundMessage::fromArray([
            'message_id' => 'msg-1',
            'sender_handle' => 'Siti@Example.com',
            'sender_name' => 'Siti',
            'body' => 'Halo',
        ]);
        $byMessageDashId = InboundMessage::fromArray([
            'message-id' => 'msg-2',
            'from' => '628111222333',
        ]);
        $invalid = InboundMessage::fromArray([
            'external_message_id' => ['bukan-scalar'],
            'contact_handle' => ['bukan-scalar'],
            'contact_name' => ['bukan-scalar'],
            'body' => ['bukan-scalar'],
            'attachments' => 'bukan-array',
            'metadata' => 'bukan-array',
            'email' => ['bukan-scalar'],
            'phone' => ['bukan-scalar'],
            'sent_at' => 'bukan-tanggal',
        ]);
        $empty = InboundMessage::fromArray([
            'external_message_id' => '',
            'contact_handle' => '   ',
            'contact_name' => '',
            'body' => '',
            'sent_at' => '',
            'email' => '',
            'phone' => '',
        ]);

        expect($byMessageId->externalMessageId)->toBe('msg-1')
            ->and($byMessageId->contactHandle)->toBe('Siti@Example.com')
            ->and($byMessageId->contactName)->toBe('Siti')
            ->and($byMessageId->email)->toBe('siti@example.com')
            ->and($byMessageId->phone)->toBeNull()
            ->and($byMessageDashId->externalMessageId)->toBe('msg-2')
            ->and($byMessageDashId->contactHandle)->toBe('628111222333')
            ->and($byMessageDashId->email)->toBeNull()
            ->and($byMessageDashId->phone)->toBe('628111222333')
            ->and($invalid->externalMessageId)->toBeNull()
            ->and($invalid->contactHandle)->toBe('')
            ->and($invalid->contactName)->toBeNull()
            ->and($invalid->body)->toBe('')
            ->and($invalid->attachments)->toBe([])
            ->and($invalid->metadata)->toBe([])
            ->and($invalid->sentAt)->toBeNull()
            ->and($invalid->email)->toBeNull()
            ->and($invalid->phone)->toBeNull()
            ->and($empty->externalMessageId)->toBeNull()
            ->and($empty->contactHandle)->toBe('')
            ->and($empty->contactName)->toBeNull()
            ->and($empty->body)->toBe('')
            ->and($empty->sentAt)->toBeNull()
            ->and($empty->email)->toBeNull()
            ->and($empty->phone)->toBeNull();
    });

    it('mem-parse sent_at dari Carbon, angka, string digit, string tanggal, dan null', function () {
        $carbon = Carbon::parse('2027-03-03 10:00:00');

        expect(InboundMessage::fromArray(['sent_at' => $carbon])->sentAt)->toBe($carbon)
            ->and(InboundMessage::fromArray(['sentAt' => 1700000000])->sentAt?->toDateTimeString())->toBe('2023-11-14 22:13:20')
            ->and(InboundMessage::fromArray(['sent_at' => '1700000000'])->sentAt?->toDateTimeString())->toBe('2023-11-14 22:13:20')
            ->and(InboundMessage::fromArray(['sent_at' => '2027-03-03T10:00:00+00:00'])->sentAt?->toDateTimeString())->toBe('2027-03-03 10:00:00')
            ->and(InboundMessage::fromArray(['sent_at' => null])->sentAt)->toBeNull()
            ->and(InboundMessage::fromArray(['sent_at' => '   '])->sentAt)->toBeNull()
            ->and(InboundMessage::fromArray(['sent_at' => 12.5])->sentAt)->toBeNull();
    });

    it('menyusun toArray dan jsonSerialize secara konsisten', function () {
        $sentAt = Carbon::parse('2027-03-03 10:00:00');
        $message = new InboundMessage(
            externalMessageId: 'ext-json',
            contactHandle: '6281234567890',
            contactName: 'Budi Santoso',
            body: 'Halo',
            attachments: [['filename' => 'a.pdf']],
            metadata: ['provider' => 'whatsapp_cloud_api'],
            sentAt: $sentAt,
            email: 'budi@example.com',
            phone: '6281234567890',
        );

        $array = $message->toArray();

        expect($array)->toBe([
            'external_message_id' => 'ext-json',
            'contact_handle' => '6281234567890',
            'contact_name' => 'Budi Santoso',
            'body' => 'Halo',
            'attachments' => [['filename' => 'a.pdf']],
            'metadata' => ['provider' => 'whatsapp_cloud_api'],
            'sent_at' => $sentAt->toIso8601String(),
            'email' => 'budi@example.com',
            'phone' => '6281234567890',
        ])
            ->and($message->jsonSerialize())->toBe($array)
            ->and(json_decode((string) json_encode($message), true))->toBe($array);

        $defaults = new InboundMessage(
            externalMessageId: null,
            contactHandle: 'budi@example.com',
            contactName: null,
            body: '',
        );

        expect($defaults->toArray()['sent_at'])->toBeNull()
            ->and($defaults->toArray()['attachments'])->toBe([])
            ->and($defaults->toArray()['metadata'])->toBe([])
            ->and($defaults->toArray()['email'])->toBeNull()
            ->and($defaults->toArray()['phone'])->toBeNull();
    });
});
