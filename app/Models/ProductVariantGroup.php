<?php

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Grup varian (#2254). Bukan produk dan tidak bisa dijual; hanya menautkan produk yang berbeda ukuran, warna, dsb.
 *
 * `company_id` selalu disalin dari produknya dan tidak diisi otomatis, supaya grup produk bersama tetap tanpa perusahaan.
 *
 * @property int $id
 * @property string $ulid
 * @property int|null $company_id
 * @property string $name Nama dasar varian, mis. "Kaos Polos"
 * @property string $code_prefix Kode produk asal, awalan kode varian
 * @property list<array{name: string, values: list<string>}> $options
 * @property-read Company|null $company
 * @property-read Collection<int, Product> $products
 *
 * @mixin \Eloquent
 */
class ProductVariantGroup extends Model
{
    use HasPublicUlid;

    protected $fillable = ['company_id', 'name', 'code_prefix', 'options'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * @return HasMany<Product, $this>
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class, 'variant_group_id')->orderBy('id');
    }

    protected function casts(): array
    {
        return ['company_id' => 'integer', 'options' => 'array'];
    }
}
