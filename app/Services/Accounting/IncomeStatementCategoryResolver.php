<?php

namespace App\Services\Accounting;

use App\Models\Account;

/**
 * Kategori laba rugi PSAK 118 (IFRS 18) untuk satu akun pendapatan/beban.
 *
 * Pilihan di akun selalu menang. Tanpa pilihan, dipakai bawaan untuk kode akun preset, lalu operasi: PSAK 118
 * menetapkan operasi sebagai kategori sisa. Nama akun tidak pernah ditebak karena bebas diubah pengguna.
 */
final class IncomeStatementCategoryResolver
{
    public const OPERATING = 'operating';

    public const INVESTING = 'investing';

    public const FINANCING = 'financing';

    public const INCOME_TAX = 'income_tax';

    public const DISCONTINUED = 'discontinued';

    /** @var list<string> urutan penyajian */
    public const CATEGORIES = [
        self::OPERATING,
        self::INVESTING,
        self::FINANCING,
        self::INCOME_TAX,
        self::DISCONTINUED,
    ];

    /** @var list<string> */
    public const ACCOUNT_TYPES = ['revenue', 'expense'];

    /**
     * Akun preset (CoaIndustryPresetCatalog, CoaSeeder) yang bukan operasi: tipe => kode => kategori.
     *
     * Sengaja tetap operasi:
     * - 41800/53100 laba rugi pelepasan aset: aset tetap dipakai untuk operasi, bukan investasi. Berbeda dengan arus
     *   kas, yang memasukkan hasil penjualannya ke investasi.
     * - 71100/71200/81100/81200 selisih kurs: mengikuti pos asalnya, dan akun preset menampung piutang dan utang usaha.
     * - 52310/52320 penyusutan aset hak-guna dan beban sewa: biaya memakai aset, bukan biaya pendanaan.
     *
     * Preset tidak punya akun bunga pinjaman, bunga bank, hasil investasi, atau beban pajak penghasilan. Akun seperti
     * itu dibuat sendiri oleh perusahaan, jadi kategorinya dipilih di Bagan Akun.
     */
    private const PRESET_DEFAULTS = [
        'expense' => [
            // Bunga liabilitas sewa adalah biaya pendanaan.
            '52300' => self::FINANCING,
        ],
    ];

    public function resolve(Account $account): string
    {
        return $account->income_statement_category
            ?? self::PRESET_DEFAULTS[$account->type][$account->code]
            ?? self::OPERATING;
    }
}
