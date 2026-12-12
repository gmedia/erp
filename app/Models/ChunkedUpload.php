<?php

namespace App\Models;

use Database\Factories\ChunkedUploadFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int|null $user_id
 * @property int|null $portal_account_id
 * @property int|null $company_id
 * @property string $purpose
 * @property string $original_name
 * @property int $total_size
 * @property int $total_chunks
 * @property int $received_chunks
 * @property string $status
 * @property string|null $mime_type
 * @property string|null $stored_path
 * @property string|null $promoted_path
 * @property Carbon|null $used_at
 * @property Carbon $expires_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read PortalAccount|null $portalAccount
 * @property-read Company|null $company
 * @property-read Collection<int, ChunkedUploadChunk> $chunks
 *
 * @mixin \Eloquent
 */
class ChunkedUpload extends Model
{
    /** @use HasFactory<ChunkedUploadFactory> */
    use HasFactory, HasUlids;

    public const STATUS_UPLOADING = 'uploading';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_USED = 'used';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'portal_account_id',
        'company_id',
        'purpose',
        'original_name',
        'total_size',
        'total_chunks',
        'received_chunks',
        'status',
        'mime_type',
        'stored_path',
        'promoted_path',
        'used_at',
        'expires_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'total_size' => 'integer',
        'total_chunks' => 'integer',
        'received_chunks' => 'integer',
        'used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Pemilik portal (T5B-PR4, #1295). Salah satu dari `user_id` atau `portal_account_id` terisi.
     */
    public function portalAccount(): BelongsTo
    {
        return $this->belongsTo(PortalAccount::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(ChunkedUploadChunk::class, 'upload_id');
    }
}
