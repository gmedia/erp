<?php

namespace Database\Factories;

use App\Models\OmnichannelChannel;
use App\Models\OmnichannelConversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<OmnichannelConversation>
 */
class OmnichannelConversationFactory extends Factory
{
    /**
     * @var list<string>
     */
    private const CONTACTS = [
        'Budi Santoso',
        'Siti Rahayu',
        'Agus Setiawan',
        'Dewi Lestari',
        'Hendra Wijaya',
    ];

    protected $model = OmnichannelConversation::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Kanal dibuat lazy sekali per definisi; company_id dan branch_id diturunkan darinya.
            'omnichannel_channel_id' => fn (): int => OmnichannelChannel::factory()->create()->getKey(),
            'company_id' => fn (array $attributes): ?int => $this->channelFor($attributes)->company_id,
            'branch_id' => fn (array $attributes): ?int => $this->channelFor($attributes)->branch_id,
            'contact_name' => fake()->randomElement(self::CONTACTS),
            'contact_handle' => '62' . fake()->unique()->numerify('8##########'),
            'crm_lead_id' => null,
            'crm_opportunity_id' => null,
            'customer_id' => null,
            'assigned_user_id' => null,
            'status' => OmnichannelConversation::STATUS_OPEN,
            'unread_count' => 0,
            'last_message_at' => Carbon::now()->subMinutes(fake()->numberBetween(1, 600)),
        ];
    }

    /**
     * Percakapan pada kanal nyata. company_id dan branch_id disamakan dengan kanal.
     */
    public function forChannel(OmnichannelChannel $channel): static
    {
        return $this->state(fn (): array => [
            'omnichannel_channel_id' => $channel->getKey(),
            'company_id' => $channel->company_id,
            'branch_id' => $channel->branch_id,
        ]);
    }

    public function pending(): static
    {
        return $this->state(fn (): array => ['status' => OmnichannelConversation::STATUS_PENDING]);
    }

    public function closed(): static
    {
        return $this->state(fn (): array => ['status' => OmnichannelConversation::STATUS_CLOSED]);
    }

    public function assignedTo(User $user): static
    {
        return $this->state(fn (): array => ['assigned_user_id' => $user->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function channelFor(array $attributes): OmnichannelChannel
    {
        $channelId = $attributes['omnichannel_channel_id'] ?? null;

        if (is_numeric($channelId)) {
            return OmnichannelChannel::query()->findOrFail((int) $channelId);
        }

        return OmnichannelChannel::factory()->create();
    }
}
