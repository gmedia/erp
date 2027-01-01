<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\ExpenseCategory;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Seeder;

/**
 * Kategori beban kas kecil & klaim (T3B-PR1, #1036). Idempoten: kunci `code`.
 *
 * Akun default memakai 52000 (General & Admin Expense) dari COA aktif. Bila COA belum ada,
 * kategori tetap dibuat tanpa akun default (diisi admin kemudian).
 */
class ExpenseCategorySeeder extends Seeder
{
    /** @var list<array{code: string, name: string, requires_receipt: bool, max_amount_per_claim: string|null}> */
    private const CATEGORIES = [
        ['code' => 'BBM-KND', 'name' => 'Bahan Bakar Kendaraan', 'requires_receipt' => true, 'max_amount_per_claim' => '1500000.00'],
        ['code' => 'ATK-KNT', 'name' => 'Alat Tulis Kantor', 'requires_receipt' => true, 'max_amount_per_claim' => '750000.00'],
        ['code' => 'PARKIR-TOL', 'name' => 'Parkir dan Tol', 'requires_receipt' => false, 'max_amount_per_claim' => '250000.00'],
        ['code' => 'KONSUM-RPT', 'name' => 'Konsumsi Rapat', 'requires_receipt' => true, 'max_amount_per_claim' => '2000000.00'],
        ['code' => 'PENG-KRM', 'name' => 'Pengiriman dan Kurir', 'requires_receipt' => true, 'max_amount_per_claim' => '500000.00'],
        ['code' => 'KEBERSIH', 'name' => 'Kebersihan dan Perlengkapan Pantry', 'requires_receipt' => false, 'max_amount_per_claim' => '300000.00'],
    ];

    public function run(): void
    {
        $defaultAccountId = $this->defaultExpenseAccountId();

        foreach (self::CATEGORIES as $category) {
            ExpenseCategory::query()->updateOrCreate(
                ['code' => $category['code']],
                [
                    'name' => $category['name'],
                    'default_account_id' => $defaultAccountId,
                    'requires_receipt' => $category['requires_receipt'],
                    'max_amount_per_claim' => $category['max_amount_per_claim'],
                    'is_active' => true,
                ],
            );
        }
    }

    /**
     * Akun beban default dari COA tahun berjalan. COA 2025 juga berstatus active, jadi tidak
     * dipilih lewat status; COA 2026 dikenali lewat nama yang sama dengan CoaSeeder.
     */
    private function defaultExpenseAccountId(): ?int
    {
        $coaVersionId = DemoCalendar::currentCoaVersionId()
            ?? CoaVersion::query()->where('name', 'COA 2026 Enhanced')->value('id');

        if ($coaVersionId === null) {
            return null;
        }

        return Account::query()
            ->where('coa_version_id', $coaVersionId)
            ->where('code', '52000')
            ->value('id');
    }
}
