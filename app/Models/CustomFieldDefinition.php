<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Database\Factories\CustomFieldDefinitionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Definisi field kustom bertipe per perusahaan dan entity (T6A-PR1, #1413). Metadata saja: tidak ada
 * tabel dinamis dan tidak ada eksekusi kode dari pengguna. `entity` dan `type` dibatasi konstanta di sini.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $entity
 * @property string $code
 * @property string $label
 * @property string $type
 * @property array<int|string, mixed>|null $options
 * @property array<string, mixed>|null $validation
 * @property bool $required
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 *
 * @method static \Database\Factories\CustomFieldDefinitionFactory factory($count = null, $state = [])
 *
 * @mixin \Eloquent
 */
class CustomFieldDefinition extends Model
{
    /** @use HasFactory<CustomFieldDefinitionFactory> */
    use HasFactory, HasPublicUlid;

    public const TYPE_TEXT = 'text';

    public const TYPE_NUMBER = 'number';

    public const TYPE_DECIMAL = 'decimal';

    public const TYPE_DATE = 'date';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_SELECT = 'select';

    public const TYPE_RELATION = 'relation';

    /**
     * Tipe field yang didukung. Di luar daftar ini ditolak sebelum disimpan.
     *
     * @var list<string>
     */
    public const TYPES = [
        self::TYPE_TEXT,
        self::TYPE_NUMBER,
        self::TYPE_DECIMAL,
        self::TYPE_DATE,
        self::TYPE_BOOLEAN,
        self::TYPE_SELECT,
        self::TYPE_RELATION,
    ];

    /**
     * Entity yang boleh menerima field kustom (whitelist tertutup). Nama ini dipakai sebagai nilai kolom
     * `entity`, bukan nama tabel, sehingga tidak ada identifier tabel dari input pengguna.
     *
     * @var list<string>
     */
    public const ENTITIES = [
        'customers',
        'suppliers',
        'products',
        'employees',
        'assets',
        'goods_receipts',
        'delivery_orders',
        'purchase_orders',
        'sales_orders',
    ];

    /**
     * Entity yang boleh menjadi target tipe `relation` (sama dengan whitelist entity di atas).
     *
     * @var list<string>
     */
    public const RELATION_ENTITIES = self::ENTITIES;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'company_id',
        'entity',
        'code',
        'label',
        'type',
        'options',
        'validation',
        'required',
        'is_active',
        'sort_order',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'options' => 'array',
        'validation' => 'array',
        'required' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
