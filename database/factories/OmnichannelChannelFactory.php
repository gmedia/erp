<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\OmnichannelChannel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OmnichannelChannel>
 */
class OmnichannelChannelFactory extends Factory
{
    protected $model = OmnichannelChannel::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'branch_id' => null,
            'name' => 'Kanal WhatsApp Penjualan ' . fake()->unique()->numerify('##'),
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'credentials' => [
                'phone_number_id' => fake()->numerify('1########0'),
                'access_token' => 'token-' . fake()->sha256(),
            ],
            'config' => ['provider' => 'cloud_api'],
            'is_active' => true,
        ];
    }

    public function whatsapp(): static
    {
        return $this->state(fn (): array => [
            'channel_type' => OmnichannelChannel::TYPE_WHATSAPP,
            'config' => ['provider' => 'cloud_api'],
        ]);
    }

    public function email(): static
    {
        return $this->state(fn (): array => [
            'name' => 'Kotak Masuk Email Penjualan ' . fake()->unique()->numerify('##'),
            'channel_type' => OmnichannelChannel::TYPE_EMAIL,
            'credentials' => [
                'imap_host' => 'imap.example.com',
                'imap_username' => 'penjualan@example.com',
                'imap_password' => 'kata-sandi-' . fake()->sha256(),
            ],
            'config' => ['folder' => 'INBOX'],
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    /**
     * Kanal terikat satu cabang nyata.
     */
    public function forBranch(Branch $branch): static
    {
        return $this->state(fn (): array => [
            'branch_id' => $branch->getKey(),
            'company_id' => $branch->company_id,
        ]);
    }
}
