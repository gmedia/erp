<?php

namespace Database\Factories;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AssistantMessage>
 */
class AssistantMessageFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'conversation_id' => AssistantConversation::factory(),
            'user_id' => User::factory(),
            'role' => AssistantMessage::ROLE_USER,
            'content' => $this->faker->sentence(10),
            'status' => AssistantMessage::STATUS_QUEUED,
            'finish_reason' => null,
            'error_code' => null,
            'tokens_in' => 0,
            'tokens_out' => 0,
            'tokens_estimated' => false,
            'model' => null,
            'latency_ms' => null,
        ];
    }

    public function fromUser(): static
    {
        return $this->state(fn () => [
            'role' => AssistantMessage::ROLE_USER,
        ]);
    }

    public function fromAssistant(): static
    {
        return $this->state(fn () => [
            'role' => AssistantMessage::ROLE_ASSISTANT,
            'content' => $this->faker->paragraph(3),
            'tokens_in' => $this->faker->numberBetween(120, 900),
            'tokens_out' => $this->faker->numberBetween(60, 600),
            'latency_ms' => $this->faker->numberBetween(400, 4000),
        ]);
    }

    public function done(): static
    {
        return $this->state(fn () => [
            'status' => AssistantMessage::STATUS_DONE,
            'finish_reason' => 'stop',
        ]);
    }

    public function failed(string $errorCode = 'provider_timeout'): static
    {
        return $this->state(fn () => [
            'status' => AssistantMessage::STATUS_FAILED,
            'error_code' => $errorCode,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn () => [
            'status' => AssistantMessage::STATUS_CANCELLED,
            'finish_reason' => 'cancelled_by_user',
        ]);
    }
}
