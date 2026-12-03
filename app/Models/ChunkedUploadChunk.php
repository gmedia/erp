<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $upload_id
 * @property int $chunk_index
 * @property int $size
 *
 * @mixin \Eloquent
 */
class ChunkedUploadChunk extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'upload_id',
        'chunk_index',
        'size',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'chunk_index' => 'integer',
        'size' => 'integer',
    ];

    public function upload(): BelongsTo
    {
        return $this->belongsTo(ChunkedUpload::class, 'upload_id');
    }
}
