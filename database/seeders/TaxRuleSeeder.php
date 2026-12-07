<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Company;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Seeder;

/**
 * Data awal master pajak (T1A-PR1). Nilai di sini hanyalah konfigurasi awal yang
 * dapat diubah admin / konsultan pajak lewat master pajak tanpa deployment kode.
 *
 * Aturan tidak disetujui konsultan (consultant_approved_at = null) sampai gerbang U6 lulus.
 * Bila akun COA aktif belum tersedia, aturan dilewati (skip aman) dan bisa dijalankan ulang.
 *
 * Idempoten tanpa menimpa data yang sudah dikustomisasi: baris dibuat dengan firstOrCreate,
 * sehingga persetujuan U6, tarif, dan akun GL yang diubah admin tetap dipertahankan.
 */
class TaxRuleSeeder extends Seeder
{
    /**
     * Kode akun COA yang dicari untuk tiap aturan. Kode ini mengikuti COA standar
     * dan bisa dipetakan ulang lewat Setting akun default pajak.
     */
    private const ACCOUNT_CODES = [
        'ppn_output' => '21300',
        'ppn_input' => '11400',
        'pph_23_payable' => '21400',
        'pph_23_prepaid' => '11500',
    ];

    public function run(): void
    {
        $companyId = Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        $groups = [
            'PPN-STD' => [
                'name' => 'PPN Standar',
                'tax_category' => 'vat',
                'description' => 'Pajak Pertambahan Nilai tarif umum atas penyerahan BKP/JKP.',
                'rules' => [
                    [
                        'code' => 'PPN-STD-OUT',
                        'name' => 'PPN Keluaran Standar',
                        'tax_type' => 'ppn_output',
                        'rate_percent' => '11.0000',
                        'account' => 'ppn_output',
                        'is_withholding' => false,
                        'is_creditable' => true,
                    ],
                    [
                        'code' => 'PPN-STD-IN',
                        'name' => 'PPN Masukan Standar',
                        'tax_type' => 'ppn_input',
                        'rate_percent' => '11.0000',
                        'account' => 'ppn_input',
                        'is_withholding' => false,
                        'is_creditable' => true,
                    ],
                ],
            ],
            // Utang PPh 23 dan kredit pajak dipisah menjadi dua grup agar tidak ada dua
            // aturan aktif dengan (tax_group_id, tax_type) yang sama (Blueprint §3.2 B).
            'JASA-PPH23-PAYABLE' => [
                'name' => 'Jasa Dipotong PPh 23 (Utang)',
                'tax_category' => 'withholding',
                'description' => 'Utang PPh Pasal 23 atas imbalan jasa yang dipotong dari pembayaran.',
                'rules' => [
                    [
                        'code' => 'PPH23-JASA-PAYABLE',
                        'name' => 'Utang PPh 23 Jasa',
                        'tax_type' => 'pph_23',
                        'rate_percent' => '2.0000',
                        'account' => 'pph_23_payable',
                        'is_withholding' => true,
                        'is_creditable' => false,
                    ],
                ],
            ],
            'JASA-PPH23-PREPAID' => [
                'name' => 'Jasa Dipotong PPh 23 (Kredit Pajak)',
                'tax_category' => 'withholding',
                'description' => 'Kredit pajak PPh Pasal 23 atas imbalan jasa yang dipotong pihak lain.',
                'rules' => [
                    [
                        'code' => 'PPH23-JASA-PREPAID',
                        'name' => 'Kredit Pajak PPh 23 Jasa',
                        'tax_type' => 'pph_23',
                        'rate_percent' => '2.0000',
                        'account' => 'pph_23_prepaid',
                        'is_withholding' => true,
                        'is_creditable' => true,
                    ],
                ],
            ],
        ];

        $accounts = $this->resolveAccounts();

        foreach ($groups as $groupCode => $group) {
            $taxGroup = TaxGroup::query()->firstOrCreate(
                ['code' => $groupCode],
                [
                    'company_id' => $companyId,
                    'name' => $group['name'],
                    'tax_category' => $group['tax_category'],
                    'description' => $group['description'],
                    'is_active' => true,
                ],
            );

            foreach ($group['rules'] as $rule) {
                $accountId = $accounts[$rule['account']] ?? null;

                if ($accountId === null) {
                    continue;
                }

                TaxRule::query()->firstOrCreate(
                    ['code' => $rule['code']],
                    [
                        'company_id' => $companyId,
                        'tax_group_id' => $taxGroup->id,
                        'name' => $rule['name'],
                        'tax_type' => $rule['tax_type'],
                        'rate_percent' => $rule['rate_percent'],
                        'dpp_basis_type' => 'full_price',
                        'dpp_multiplier' => '1.00000000',
                        'is_inclusive' => false,
                        'is_withholding' => $rule['is_withholding'],
                        'is_creditable' => $rule['is_creditable'],
                        'account_id' => $accountId,
                        'effective_from' => '2025-01-01',
                        'effective_to' => null,
                        'is_active' => true,
                        'consultant_approved_at' => null,
                        'consultant_approved_by_name' => null,
                        'consultant_license_ref' => null,
                    ],
                );
            }
        }
    }

    /**
     * Hanya memilih akun dari COA versi aktif (status = active); draft/archived diabaikan.
     *
     * @return array<string, int> kunci peran => account id
     */
    private function resolveAccounts(): array
    {
        $resolved = [];

        foreach (self::ACCOUNT_CODES as $role => $code) {
            $id = Account::query()
                ->where('code', $code)
                ->where('is_active', true)
                ->whereHas('coaVersion', fn (Builder $query) => $query->where('status', 'active'))
                ->orderByDesc('coa_version_id')
                ->value('id');

            if ($id !== null) {
                $resolved[$role] = (int) $id;
            }
        }

        return $resolved;
    }
}
