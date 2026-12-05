<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Potongan basis pengetahuan (dokumen panduan) untuk konteks Asisten.
 *
 * @property int $id
 * @property string $source
 * @property string|null $anchor
 * @property string $heading
 * @property string $content
 * @property string $locale
 * @property string $hash
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @mixin \Eloquent
 */
class AssistantKnowledgeChunk extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'source',
        'anchor',
        'heading',
        'content',
        'locale',
        'hash',
    ];
}
