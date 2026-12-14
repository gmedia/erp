<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Nilai field kustom bertipe untuk satu record entity (T6A-PR2, #1414). Jangan dibuat langsung dari
 * controller: tulis lewat `CustomFieldValueService` agar validasi tipe, scope perusahaan, dan
 * upsert/hapus-saat-kosong selalu dijalankan.
 *
 * @property int $id
 * @property int $custom_field_definition_id
 * @property string $entity
 * @property int $entity_id
 * @property string|null $value_text
 * @property string|null $value_number decimal(18,6) disimpan sebagai string agar presisi BCMath terjaga
 * @property Carbon|null $value_date
 * @property bool|null $value_boolean
 * @property array<array-key, mixed>|null $value_json
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CustomFieldDefinition $definition
 *
 * @mixin \Eloquent
 */
class CustomFieldValue extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'custom_field_definition_id',
        'entity',
        'entity_id',
        'value_text',
        'value_number',
        'value_date',
        'value_boolean',
        'value_json',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'custom_field_definition_id' => 'integer',
        'entity_id' => 'integer',
        'value_number' => 'decimal:6',
        'value_date' => 'date:Y-m-d',
        'value_boolean' => 'boolean',
        'value_json' => 'array',
    ];

    /**
     * @return BelongsTo<CustomFieldDefinition, $this>
     */
    public function definition(): BelongsTo
    {
        return $this->belongsTo(CustomFieldDefinition::class, 'custom_field_definition_id');
    }
}
