<?php

namespace App\Models;

use App\Models\Concerns\AssignsCompanyId;
use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Buku akuntansi paralel per perusahaan (T9A-PR1, #1673).
 *
 * `leading` menjadi buku utama, `extension` membaca buku dasar (`base_book_code`,
 * default `STATUTORY`) ditambah lapisannya sendiri, dan `standalone` hanya membaca
 * lapisannya sendiri.
 *
 * @property int $id
 * @property string $ulid
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $standard
 * @property string $ledger_mode
 * @property string|null $base_book_code
 * @property bool $is_active
 * @property string|null $description
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountingBook newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountingBook newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|AccountingBook query()
 *
 * @mixin \Eloquent
 */
class AccountingBook extends Model
{
    use AssignsCompanyId, HasPublicUlid;

    public const CODE_STATUTORY = 'STATUTORY';

    public const CODE_IFRS = 'IFRS';

    public const CODE_TAX = 'TAX';

    public const MODE_LEADING = 'leading';

    public const MODE_EXTENSION = 'extension';

    public const MODE_STANDALONE = 'standalone';

    /**
     * @var list<string>
     */
    public const STANDARDS = ['PSAK', 'IFRS', 'TAX', 'US_GAAP', 'MANAGEMENT'];

    /**
     * @var list<string>
     */
    public const MODES = [self::MODE_LEADING, self::MODE_EXTENSION, self::MODE_STANDALONE];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'ulid',
        'company_id',
        'code',
        'name',
        'standard',
        'ledger_mode',
        'base_book_code',
        'is_active',
        'description',
        'created_by',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'company_id' => 'integer',
        'created_by' => 'integer',
        'is_active' => 'boolean',
    ];

    /**
     * Pastikan buku STATUTORY tersedia untuk perusahaan (dipanggil sebelum daftar buku).
     */
    public static function ensureStatutory(int $companyId): self
    {
        $existing = static::query()
            ->where('company_id', $companyId)
            ->where('code', self::CODE_STATUTORY)
            ->first();

        if ($existing instanceof self) {
            return $existing;
        }

        return static::query()->firstOrCreate(
            [
                'company_id' => $companyId,
                'code' => self::CODE_STATUTORY,
            ],
            [
                'name' => 'Statutory Ledger (PSAK)',
                'standard' => 'PSAK',
                'ledger_mode' => self::MODE_LEADING,
                'base_book_code' => null,
                'is_active' => true,
                'description' => null,
                'created_by' => null,
            ],
        );
    }

    /**
     * @return BelongsTo<Company, $this>
     */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Kode buku yang harus dibaca untuk laporan buku ini.
     *
     * @return list<string>
     */
    public function constituentBookCodes(): array
    {
        if ($this->ledger_mode === self::MODE_EXTENSION) {
            return array_values(array_unique([
                $this->base_book_code ?: self::CODE_STATUTORY,
                $this->code,
            ]));
        }

        return [$this->code];
    }
}
