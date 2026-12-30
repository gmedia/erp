<?php

namespace App\Actions\Products;

use App\Domain\Products\ProductVariantMatrix;
use App\Exceptions\ApiErrorException;
use App\Models\Product;
use App\Models\ProductUnitConversion;
use App\Models\ProductVariantGroup;
use App\Services\CustomFields\CustomFieldValueService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Membuat varian dari produk yang sudah ada (#2254). Setiap varian adalah produk biasa dengan kode, harga, dan stok
 * sendiri. Kombinasi yang sudah ada dilewati, jadi permintaan yang sama aman dikirim ulang.
 *
 * Isi `$data` sudah divalidasi ProductVariantRequest: setiap kombinasi cocok dengan `options`.
 *
 * @phpstan-import-type VariantOptions from ProductVariantMatrix
 *
 * @phpstan-type VariantData array{base_name?: string|null, options: VariantOptions, source_values?: list<string>, variants?: list<array{values: list<string>, code?: string|null}>}
 */
class GenerateProductVariantsAction
{
    /** Kolom yang disalin ke varian baru. Stok, daftar harga, BOM, dan data transaksi tidak ikut. */
    private const COPIED_ATTRIBUTES = [
        'company_id',
        'branch_id',
        'description',
        'type',
        'product_category_id',
        'unit_id',
        'cost',
        'selling_price',
        'weight_kg',
        'volume_m3',
        'billing_model',
        'tracking_mode',
        'picking_strategy',
        'shelf_life_days',
        'status',
        'notes',
    ];

    public function __construct(private readonly CustomFieldValueService $customFields) {}

    /**
     * Semua kombinasi beserta nama dan kode usulan, atau produk yang sudah memakainya. Tidak menyimpan apa pun.
     *
     * @param  VariantData  $data
     * @return list<array{values: list<string>, code: string, name: string, product_ulid: string|null}>
     */
    public function preview(Product $source, array $data): array
    {
        $group = $source->variantGroup;
        $this->assertOptionsKeepMembers($group, $data['options']);
        $this->assertSourceCombination($source, $data);

        $matrix = $this->matrix($data['options']);
        $members = $group !== null
            ? $this->members($group)
            : collect([ProductVariantMatrix::key($data['source_values'] ?? []) => $source]);
        $codes = $this->availableCodes($source, $group, $data['options'], array_diff_key($matrix, $members->all()), []);
        $rows = [];

        foreach ($matrix as $key => $values) {
            $member = $members->get($key);
            $rows[] = [
                'values' => $values,
                'code' => $member->code ?? $codes[$key],
                'name' => $member->name ?? ProductVariantMatrix::name($this->baseName($source, $group, $data), $values),
                'product_ulid' => $member?->ulid,
            ];
        }

        return $rows;
    }

    /**
     * @param  VariantData  $data
     * @return int jumlah varian baru
     */
    public function create(Product $source, array $data): int
    {
        try {
            return TransactionRetrier::run(fn (): int => $this->createLocked($source->id, $data));
        } catch (UniqueConstraintViolationException) {
            // Kode yang sama baru saja dipakai permintaan lain di luar grup ini.
            throw ApiErrorException::translated(409, 'product.variant_conflict', 'products.variant_conflict');
        }
    }

    /**
     * Produk asal lalu grup dikunci sebelum pembacaan lain, sehingga permintaan yang bersamaan melihat hasil satu sama lain.
     *
     * @param  VariantData  $data
     */
    private function createLocked(int $sourceId, array $data): int
    {
        $source = Product::query()->lockForUpdate()->findOrFail($sourceId);
        $group = $source->variant_group_id === null
            ? null
            : ProductVariantGroup::query()->lockForUpdate()->findOrFail($source->variant_group_id);

        $this->assertOptionsKeepMembers($group, $data['options']);
        $this->assertSourceCombination($source, $data);

        $matrix = $this->matrix($data['options']);
        $name = $this->baseName($source, $group, $data);

        if ($group === null) {
            $group = ProductVariantGroup::query()->create([
                'company_id' => $source->company_id,
                'name' => $name,
                'code_prefix' => $source->code,
                'options' => $data['options'],
            ]);
            $sourceKey = ProductVariantMatrix::key($data['source_values'] ?? []);
            $source->forceFill($this->membership($group, $sourceKey, $matrix[$sourceKey]))->save();
        } else {
            $group->update(['name' => $name, 'options' => $data['options']]);
        }

        $requested = [];

        foreach ($data['variants'] ?? [] as $index => $variant) {
            $requested[ProductVariantMatrix::key($variant['values'])] = ['index' => $index, 'code' => $variant['code'] ?? null];
        }

        $missing = array_diff_key(array_intersect_key($matrix, $requested), $this->members($group)->all());
        $codes = $this->codes($source, $group, $data['options'], $missing, $requested);
        $ids = [];

        foreach ($missing as $key => $values) {
            $variant = (new Product)->forceFill([
                ...$source->only(self::COPIED_ATTRIBUTES),
                'code' => $codes[$key],
                'name' => ProductVariantMatrix::name($name, $values),
                ...$this->membership($group, $key, $values),
            ]);

            // Varian produk bersama juga milik bersama; event `creating` akan mengisi perusahaan default.
            $source->company_id === null ? $variant->saveQuietly() : $variant->save();
            $ids[] = $variant->id;
        }

        $this->copyUnitConversions($source, $ids);
        $this->customFields->copyValues('products', $source->id, $ids);

        return count($ids);
    }

    /**
     * Opsi boleh berganti nama dan nilainya boleh bertambah, tetapi jumlah dan urutannya tetap karena produk menyimpan
     * nilainya per urutan opsi. Nilai yang sudah dipakai produk tidak boleh hilang.
     *
     * @param  VariantOptions  $options
     */
    private function assertOptionsKeepMembers(?ProductVariantGroup $group, array $options): void
    {
        if ($group === null) {
            return;
        }

        $currentNames = array_map(ProductVariantMatrix::fold(...), array_column($group->options, 'name'));
        $isReordered = false;

        foreach ($options as $index => $option) {
            $position = array_search(ProductVariantMatrix::fold($option['name']), $currentNames, true);
            $isReordered = $isReordered || ($position !== false && $position !== $index);
        }

        if ($isReordered || count($options) !== count($currentNames)) {
            throw ApiErrorException::translated(422, 'product.variant_options_changed', 'products.variant_options_changed');
        }

        $allowed = array_map(
            static fn (array $option): array => array_map(ProductVariantMatrix::fold(...), $option['values']),
            $options,
        );

        foreach ($this->members($group) as $member) {
            foreach ($member->variant_values ?? [] as $index => $value) {
                if (! in_array(ProductVariantMatrix::fold($value), $allowed[$index], true)) {
                    throw ApiErrorException::translated(422, 'product.variant_value_in_use', 'products.variant_value_in_use', [
                        'value' => $value,
                        'product' => $member->code,
                    ]);
                }
            }
        }
    }

    /**
     * Kombinasi produk yang sudah punya grup tidak bisa diganti lewat permintaan ini.
     *
     * @param  VariantData  $data
     */
    private function assertSourceCombination(Product $source, array $data): void
    {
        if ($source->variant_group_id !== null
            && isset($data['source_values'])
            && ProductVariantMatrix::key($data['source_values']) !== $source->variant_key) {
            throw ApiErrorException::translated(422, 'product.variant_source_mismatch', 'products.variant_source_mismatch');
        }
    }

    /**
     * @param  VariantData  $data
     */
    private function baseName(Product $source, ?ProductVariantGroup $group, array $data): string
    {
        return $data['base_name'] ?? $group->name ?? $source->name;
    }

    /**
     * @param  VariantOptions  $options
     * @return array<string, list<string>> kombinasi dikunci sidiknya
     */
    private function matrix(array $options): array
    {
        $matrix = [];

        foreach (ProductVariantMatrix::combinations($options) as $values) {
            $matrix[ProductVariantMatrix::key($values)] = $values;
        }

        return $matrix;
    }

    /**
     * @return Collection<array-key, Product> anggota grup dikunci sidik kombinasinya
     */
    private function members(ProductVariantGroup $group): Collection
    {
        return $group->products()->get(['id', 'ulid', 'code', 'name', 'variant_group_id', 'variant_values', 'variant_key'])->keyBy('variant_key');
    }

    /**
     * @param  list<string>  $values
     * @return array{variant_group_id: int, variant_values: list<string>, variant_key: string}
     */
    private function membership(ProductVariantGroup $group, string $key, array $values): array
    {
        return ['variant_group_id' => $group->id, 'variant_values' => $values, 'variant_key' => $key];
    }

    /**
     * Kode varian baru: kode yang diketik pengguna harus belum dipakai, sisanya memakai kode usulan yang masih bebas.
     *
     * @param  VariantOptions  $options
     * @param  array<string, list<string>>  $missing
     * @param  array<string, array{index: int, code: string|null}>  $requested
     * @return array<string, string>
     */
    private function codes(Product $source, ProductVariantGroup $group, array $options, array $missing, array $requested): array
    {
        $typed = array_filter(array_map(
            static fn (array $variant): ?string => $variant['code'],
            array_intersect_key($requested, $missing),
        ), static fn (?string $code): bool => $code !== null);
        $taken = $this->takenCodes($source, array_values($typed));
        $errors = [];

        foreach ($typed as $key => $code) {
            $folded = ProductVariantMatrix::fold($code);

            if (in_array($folded, $taken, true)) {
                $errors["variants.{$requested[$key]['index']}.code"] = [__('products.variant_code_taken', ['code' => $code])];
            }

            $taken[] = $folded;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $typed + $this->availableCodes($source, $group, $options, array_diff_key($missing, $typed), $taken);
    }

    /**
     * @param  VariantOptions  $options
     * @param  array<string, list<string>>  $combinations
     * @param  list<string>  $reserved
     * @return array<string, string>
     */
    private function availableCodes(Product $source, ?ProductVariantGroup $group, array $options, array $combinations, array $reserved): array
    {
        $prefix = $group->code_prefix ?? $source->code;
        $codes = [];

        for ($attempt = 1; $combinations !== []; $attempt++) {
            $candidates = array_map(
                static fn (array $values): string => ProductVariantMatrix::code($prefix, $options, $values, $attempt),
                $combinations,
            );
            $taken = [...$reserved, ...$this->takenCodes($source, array_values($candidates))];

            foreach ($candidates as $key => $code) {
                if (! in_array(ProductVariantMatrix::fold($code), $taken, true)) {
                    $codes[$key] = $code;
                    unset($combinations[$key]);
                }
            }
        }

        return $codes;
    }

    /**
     * Kode yang sudah dipakai, dengan aturan yang sama seperti formulir produk.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    private function takenCodes(Product $source, array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        $query = Product::query()->whereIn('code', $codes);
        Product::limitToCodeScope($query, $source->company_id);

        return $query->pluck('code')->map(ProductVariantMatrix::fold(...))->values()->all();
    }

    /**
     * @param  list<int>  $productIds
     */
    private function copyUnitConversions(Product $source, array $productIds): void
    {
        $now = now();
        $rows = [];

        foreach ($source->unitConversions as $conversion) {
            foreach ($productIds as $productId) {
                $rows[] = [
                    'product_id' => $productId,
                    'unit_id' => $conversion->unit_id,
                    'factor' => $conversion->factor,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        ProductUnitConversion::query()->insert($rows);
    }
}
