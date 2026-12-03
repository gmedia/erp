<?php

namespace Database\Factories;

use App\Models\ChunkedUpload;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChunkedUpload>
 */
class ChunkedUploadFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'purpose' => 'test',
            'original_name' => 'foto-kendaraan.jpg',
            'total_size' => 2048,
            'total_chunks' => 2,
            'received_chunks' => 0,
            'status' => ChunkedUpload::STATUS_UPLOADING,
            'mime_type' => null,
            'stored_path' => null,
            'promoted_path' => null,
            'used_at' => null,
            'expires_at' => now()->addDay(),
        ];
    }

    public function completed(string $mimeType = 'image/jpeg'): static
    {
        return $this->state(fn () => [
            'status' => ChunkedUpload::STATUS_COMPLETED,
            'received_chunks' => 2,
            'mime_type' => $mimeType,
            'stored_path' => 'tmp/uploads/test-upload.bin',
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expires_at' => now()->subHour()]);
    }
}
