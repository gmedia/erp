<?php

namespace Database\Factories;

use App\Models\OmnichannelConversation;
use App\Models\OmnichannelMessage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @extends Factory<OmnichannelMessage>
 */
class OmnichannelMessageFactory extends Factory
{
    /**
     * @var list<string>
     */
    private const BODIES = [
        'Halo, apakah stok kemasan ukuran besar masih tersedia?',
        'Mohon kirimkan penawaran harga untuk pengiriman minggu depan.',
        'Terima kasih, saya tunggu konfirmasinya.',
        'Pengiriman sudah dijadwalkan untuk besok pagi.',
    ];

    protected $model = OmnichannelMessage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'omnichannel_conversation_id' => fn (): int => OmnichannelConversation::factory()->create()->getKey(),
            'direction' => OmnichannelMessage::DIRECTION_INBOUND,
            'sender_name' => fake()->randomElement(['Budi Santoso', 'Siti Rahayu', 'Admin Penjualan']),
            'sender_handle' => '62' . fake()->numerify('8##########'),
            'body' => fake()->randomElement(self::BODIES),
            'attachments' => null,
            'external_message_id' => 'msg-' . Str::lower((string) Str::ulid()),
            'metadata' => null,
            'pii_redacted' => false,
            'sent_at' => Carbon::now()->subMinutes(fake()->numberBetween(1, 600)),
        ];
    }

    public function inbound(): static
    {
        return $this->state(fn (): array => [
            'direction' => OmnichannelMessage::DIRECTION_INBOUND,
        ]);
    }

    public function outbound(): static
    {
        return $this->state(fn (): array => [
            'direction' => OmnichannelMessage::DIRECTION_OUTBOUND,
            'sender_name' => 'Admin Penjualan',
            'sender_handle' => null,
        ]);
    }

    /**
     * Pesan yang belum dikirim/diterima penyedia: tanpa id eksternal dan tanpa waktu kirim.
     */
    public function unsent(): static
    {
        return $this->state(fn (): array => [
            'external_message_id' => null,
            'sent_at' => null,
        ]);
    }

    public function forConversation(OmnichannelConversation $conversation): static
    {
        return $this->state(fn (): array => [
            'omnichannel_conversation_id' => $conversation->getKey(),
        ]);
    }

    public function piiRedacted(): static
    {
        return $this->state(fn (): array => ['pii_redacted' => true]);
    }
}
