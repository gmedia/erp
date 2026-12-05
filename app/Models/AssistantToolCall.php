<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Jejak pemanggilan tool Asisten. `arguments` hanya memuat ID/enum/tanggal/bool
 * dan ringkasan `{len, sha256_8}` untuk string bebas (tidak menyimpan teks mentah).
 *
 * @property int $id
 * @property int $message_id
 * @property string $tool
 * @property array<string, mixed>|null $arguments
 * @property string $status
 * @property int|null $row_count
 * @property string|null $denied_reason
 * @property int|null $duration_ms
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read AssistantMessage $message
 *
 * @mixin \Eloquent
 */
class AssistantToolCall extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'message_id',
        'tool',
        'arguments',
        'status',
        'row_count',
        'denied_reason',
        'duration_ms',
    ];

    /**
     * @return BelongsTo<AssistantMessage, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(AssistantMessage::class, 'message_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'arguments' => 'array',
            'row_count' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
