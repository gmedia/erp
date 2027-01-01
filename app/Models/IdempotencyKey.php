<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Catatan idempotensi mutasi (T5C2-PR1, #1368). Bookkeeping internal: tidak punya route publik,
 * sehingga tidak memakai HasPublicUlid. Dibaca dan ditulis oleh middleware idempotensi melalui
 * App\Support\Idempotency\IdempotencyKeyStore.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $user_id
 * @property string $client_mutation_id
 * @property string $endpoint
 * @property string $request_hash
 * @property string $status processing|completed|failed
 * @property string $claim_token token klaim aktif (fencing); hanya pemegangnya boleh menulis
 * @property int|null $response_code
 * @property array<mixed>|null $response_body
 * @property string|null $response_content_type
 * @property Carbon|null $locked_at
 *
 * @mixin Model
 */
class IdempotencyKey extends Model
{
    protected $table = 'idempotency_keys';

    protected $fillable = [
        'company_id',
        'user_id',
        'client_mutation_id',
        'endpoint',
        'request_hash',
        'status',
        'claim_token',
        'response_code',
        'response_body',
        'response_content_type',
        'locked_at',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'response_body' => 'array',
            'locked_at' => 'datetime',
        ];
    }
}
