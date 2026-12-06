<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Currency;
use Illuminate\Database\Seeder;

/**
 * Master mata uang awal (T2A-PR1, #990). Idempoten lewat updateOrCreate per `code`.
 *
 * IDR adalah basis pelaporan dan aktif. Mata uang asing dibuat nonaktif: admin
 * mengaktifkannya sendiri lewat master mata uang. Seeder tidak mengubah nilai
 * yang sudah diaktifkan admin pada mata uang asing (hanya kolom identitas yang diperbarui).
 */
class CurrencySeeder extends Seeder
{
    /**
     * @var list<array{code: string, name: string, symbol: string, decimal_places: int, is_base: bool, is_active: bool}>
     */
    private const CURRENCIES = [
        ['code' => 'IDR', 'name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
        ['code' => 'USD', 'name' => 'Dolar Amerika Serikat', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => false],
        ['code' => 'SGD', 'name' => 'Dolar Singapura', 'symbol' => 'S$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => false],
        ['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'decimal_places' => 2, 'is_base' => false, 'is_active' => false],
        ['code' => 'JPY', 'name' => 'Yen Jepang', 'symbol' => '¥', 'decimal_places' => 0, 'is_base' => false, 'is_active' => false],
        ['code' => 'CNY', 'name' => 'Yuan Tiongkok', 'symbol' => '¥', 'decimal_places' => 2, 'is_base' => false, 'is_active' => false],
        ['code' => 'AUD', 'name' => 'Dolar Australia', 'symbol' => 'A$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => false],
        ['code' => 'MYR', 'name' => 'Ringgit Malaysia', 'symbol' => 'RM', 'decimal_places' => 2, 'is_base' => false, 'is_active' => false],
    ];

    public function run(): void
    {
        // Perusahaan pertama yang ada (pola TaxRuleSeeder). Null bila companies kosong, sehingga
        // FK tidak gagal dengan error 1452 saat id=1 belum ada.
        $companyId = Company::query()->orderBy('id')->value('id');

        foreach (self::CURRENCIES as $currency) {
            $isBase = $currency['is_base'];
            $existing = Currency::query()->where('code', $currency['code'])->first();

            Currency::query()->updateOrCreate(
                ['code' => $currency['code']],
                [
                    'company_id' => $existing?->company_id ?? $companyId,
                    'name' => $currency['name'],
                    'symbol' => $currency['symbol'],
                    'decimal_places' => $currency['decimal_places'],
                    'is_base' => $isBase,
                    'is_active' => $isBase ? true : (bool) $existing?->is_active,
                ]
            );
        }
    }
}
