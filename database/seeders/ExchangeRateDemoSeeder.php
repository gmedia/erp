<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\ExchangeRate;
use App\Support\Demo\DemoCalendar;
use Database\Seeders\Concerns\BuildsFxTreasuryDemoData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Kurs bulanan USD, SGD, EUR, dan JPY terhadap IDR untuk perusahaan pertama (#1161).
 *
 * Dua jenis dipisah ketat: `commercial_psak10` (Kurs Tengah BI) dan `tax_kmk` (Kurs Pajak KMK).
 * Satu kurs per bulan jendela demo, berlaku sampai akhir bulannya; bulan berjalan terbuka (tanpa
 * tanggal akhir). Kurs USD/SGD/EUR ditempatkan pada cabang kedua. Kantor Pusat (cabang pertama)
 * memperoleh kurs SGD, EUR, dan JPY agar user non-admin di Kantor Pusat melihat kurs komersial dan
 * KMK aktif. USD sengaja tidak diisi di Kantor Pusat: spec E2E multi-currency membuat kurs USD
 * bertanggal 2026 di cabang tersebut dan akan bentrok dengan cek tumpang tindih. Idempoten:
 * kunci unik periode kurs.
 */
class ExchangeRateDemoSeeder extends Seeder
{
    use BuildsFxTreasuryDemoData;

    /** @var array<string, list<string>> Kurs komersial per bulan, urut dari bulan tertua jendela demo (indeks = DemoCalendar). */
    public const COMMERCIAL_RATES = [
        'USD' => ['15820.000000', '15910.000000', '16040.000000', '15980.000000', '16120.000000', '16210.000000', '16150.000000', '16290.000000', '16340.000000', '16260.000000', '16180.000000', '16320.000000', '16410.000000'],
        'SGD' => ['11880.000000', '11930.000000', '12010.000000', '11970.000000', '12060.000000', '12120.000000', '12090.000000', '12170.000000', '12210.000000', '12150.000000', '12100.000000', '12190.000000', '12260.000000'],
        'EUR' => ['17120.000000', '17240.000000', '17390.000000', '17310.000000', '17480.000000', '17590.000000', '17520.000000', '17680.000000', '17750.000000', '17660.000000', '17570.000000', '17730.000000', '17840.000000'],
    ];

    /** @var array<string, list<string>> Kurs komersial JPY (IDR per 1 JPY) khusus Kantor Pusat, indeks sama dengan DemoCalendar. */
    public const HEAD_OFFICE_JPY_RATES = ['JPY' => ['105.420000', '106.180000', '107.050000', '106.730000', '107.610000', '108.240000', '107.880000', '108.730000', '109.150000', '108.640000', '108.020000', '108.960000', '109.540000']];

    /** @var list<string> Mata uang yang dipasang di Kantor Pusat. */
    private const HEAD_OFFICE_CURRENCIES = ['SGD', 'EUR'];

    private const COMMERCIAL_SOURCE = 'Kurs Tengah Bank Indonesia';

    private const TAX_SOURCE = 'Keputusan Menteri Keuangan tentang Kurs Pajak';

    /** @var array<string, string> Selisih kurs pajak terhadap kurs komersial (kurs pajak umumnya sedikit lebih rendah). */
    private const TAX_OFFSET = [
        'USD' => '-35.000000',
        'SGD' => '-18.000000',
        'EUR' => '-42.000000',
        'JPY' => '-0.350000',
    ];

    public function run(): void
    {
        $companyId = $this->demoCompanyId();
        $branch = $this->rateBranch();

        if ($companyId === null || $branch === null) {
            return;
        }

        $createdBy = $this->demoAdminUserId();
        $months = DemoCalendar::months();
        $lastIndex = count($months) - 1;

        $this->seedBranchRates(self::COMMERCIAL_RATES, $months, $lastIndex, $companyId, $branch->id, $createdBy);

        $headOffice = $this->headOfficeBranch();

        if ($headOffice !== null && $headOffice->id !== $branch->id) {
            $headOfficeRates = [
                ...array_intersect_key(self::COMMERCIAL_RATES, array_flip(self::HEAD_OFFICE_CURRENCIES)),
                ...self::HEAD_OFFICE_JPY_RATES,
            ];
            $this->seedBranchRates($headOfficeRates, $months, $lastIndex, $companyId, $headOffice->id, $createdBy);
        }
    }

    /**
     * @param  array<string, list<string>>  $ratesByCurrency
     * @param  list<Carbon>  $months
     */
    private function seedBranchRates(array $ratesByCurrency, array $months, int $lastIndex, int $companyId, int $branchId, ?int $createdBy): void
    {
        foreach ($ratesByCurrency as $currency => $rates) {
            foreach ($months as $index => $month) {
                $this->seedMonth($currency, $rates[$index], $month, $index === $lastIndex, $companyId, $branchId, $createdBy);
            }
        }
    }

    private function headOfficeBranch(): ?Branch
    {
        return Branch::query()->orderBy('id')->first();
    }

    private function rateBranch(): ?Branch
    {
        return Branch::query()->orderBy('id')->skip(1)->first()
            ?? Branch::query()->orderBy('id')->first();
    }

    private function seedMonth(string $currency, string $commercialRate, Carbon $month, bool $isOpen, int $companyId, int $branchId, ?int $createdBy): void
    {
        $taxRate = bcadd($commercialRate, self::TAX_OFFSET[$currency], 6);
        $types = [
            ExchangeRate::TYPE_COMMERCIAL_PSAK10 => [$commercialRate, self::COMMERCIAL_SOURCE],
            ExchangeRate::TYPE_TAX_KMK => [$taxRate, self::TAX_SOURCE],
        ];

        foreach ($types as $rateType => [$rate, $source]) {
            ExchangeRate::query()->updateOrCreate(
                [
                    'company_id' => $companyId,
                    'branch_id' => $branchId,
                    'from_currency' => $currency,
                    'to_currency' => 'IDR',
                    'rate_type' => $rateType,
                    'effective_from' => $month->copy()->startOfMonth()->toDateString(),
                ],
                [
                    'rate' => $rate,
                    'effective_to' => $isOpen ? null : $month->copy()->endOfMonth()->toDateString(),
                    'source' => $source,
                    'notes' => 'Kurs periode ' . $month->format('m/Y'),
                    'created_by' => $createdBy,
                ],
            );
        }
    }
}
