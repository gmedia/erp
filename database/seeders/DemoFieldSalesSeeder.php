<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\FieldSalesVisit;
use App\Models\FieldSalesVisitPhoto;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo kunjungan Field Sales (T6C-FS-PR4, #1459).
 *
 * - Idempoten: setiap kunjungan dikunci pada (perusahaan, cabang, sales user, waktu check-in)
 *   dan setiap foto pada (kunjungan, path). Menjalankan ulang seeder tidak menambah baris.
 * - Perusahaan dan cabang diturunkan dari karyawan jangkar (`EMP-000001`), bukan di-hardcode.
 *   Tidak ada nama brand, domain, atau tenant (Rule 0).
 * - Nilai realistis: pelanggan/prospek dan pengguna diambil dari data demo yang sudah ada,
 *   koordinat berada di kota-kota Indonesia, serta tujuan/catatan memakai bahasa operasional.
 * - Mencakup seluruh status kunjungan: planned, checked_in, completed, dan cancelled. Setiap kunjungan
 *   memiliki `consent_given_at` dan `retention_until` (UU PDP); foto hanya berupa metadata di disk
 *   privat (tanpa URL publik), mengikuti konvensi data demo modul lain.
 *
 * Dijalankan SETELAH master, pelanggan, pengguna demo, dan `CrmDemoSeeder`.
 */
class DemoFieldSalesSeeder extends Seeder
{
    /** Karyawan acuan untuk menemukan perusahaan demo aktif. */
    private const COMPANY_ANCHOR_CODE = 'EMP-000001';

    private const DEFAULT_RETENTION_MONTHS = 24;

    /**
     * Definisi kunjungan demo. Kunci idempotensi: cabang + sales user + `check_in_at`.
     *
     * @var list<array{
     *     status: string,
     *     sales_index: int,
     *     customer_index: ?int,
     *     lead_index: ?int,
     *     check_in_at: string,
     *     check_in_lat: float,
     *     check_in_lng: float,
     *     check_in_accuracy_m: float,
     *     check_out_at: ?string,
     *     check_out_lat: ?float,
     *     check_out_lng: ?float,
     *     purpose: string,
     *     notes: string,
     *     photos: list<array{
     *         name: string,
     *         size_bytes: int,
     *         taken_at: string,
     *         lat: float,
     *         lng: float
     *     }>
     * }>
     */
    private const VISITS = [
        [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'sales_index' => 0,
            'customer_index' => 0,
            'lead_index' => null,
            'check_in_at' => '2026-12-01 08:15:00',
            'check_in_lat' => -6.2088000,
            'check_in_lng' => 106.8456000,
            'check_in_accuracy_m' => 8.50,
            'check_out_at' => '2026-12-01 09:40:00',
            'check_out_lat' => -6.2091000,
            'check_out_lng' => 106.8460000,
            'purpose' => 'Presentasi produk baru',
            'notes' => 'Pelanggan tertarik pada paket langganan tahunan dan meminta penawaran resmi.',
            'photos' => [
                [
                    'name' => 'kunjungan-jakarta-sudirman-20261201-01.jpg',
                    'size_bytes' => 842000,
                    'taken_at' => '2026-12-01 08:30:00',
                    'lat' => -6.2089000,
                    'lng' => 106.8457000,
                ],
            ],
        ],
        [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'sales_index' => 1,
            'customer_index' => 1,
            'lead_index' => 0,
            'check_in_at' => '2026-12-03 09:10:00',
            'check_in_lat' => -6.9175000,
            'check_in_lng' => 107.6191000,
            'check_in_accuracy_m' => 6.25,
            'check_out_at' => '2026-12-03 11:05:00',
            'check_out_lat' => -6.9180000,
            'check_out_lng' => 107.6195000,
            'purpose' => 'Tindak lanjut penawaran harga',
            'notes' => 'Harga dan jadwal pengiriman sudah disepakati, menunggu persetujuan direksi pelanggan.',
            'photos' => [
                [
                    'name' => 'kunjungan-bandung-20261203-01.jpg',
                    'size_bytes' => 1124000,
                    'taken_at' => '2026-12-03 09:35:00',
                    'lat' => -6.9176000,
                    'lng' => 107.6192000,
                ],
                [
                    'name' => 'kunjungan-bandung-20261203-02.jpg',
                    'size_bytes' => 968000,
                    'taken_at' => '2026-12-03 10:20:00',
                    'lat' => -6.9178000,
                    'lng' => 107.6194000,
                ],
            ],
        ],
        [
            'status' => FieldSalesVisit::STATUS_COMPLETED,
            'sales_index' => 2,
            'customer_index' => 2,
            'lead_index' => 1,
            'check_in_at' => '2026-12-05 13:20:00',
            'check_in_lat' => -7.2575000,
            'check_in_lng' => 112.7521000,
            'check_in_accuracy_m' => 11.00,
            'check_out_at' => '2026-12-05 14:50:00',
            'check_out_lat' => -7.2580000,
            'check_out_lng' => 112.7526000,
            'purpose' => 'Penagihan piutang jatuh tempo',
            'notes' => 'Pelanggan berjanji melunasi tagihan dalam tujuh hari kerja.',
            'photos' => [
                [
                    'name' => 'kunjungan-surabaya-20261205-01.jpg',
                    'size_bytes' => 734000,
                    'taken_at' => '2026-12-05 13:45:00',
                    'lat' => -7.2576000,
                    'lng' => 112.7522000,
                ],
            ],
        ],
        [
            'status' => FieldSalesVisit::STATUS_CHECKED_IN,
            'sales_index' => 3,
            'customer_index' => null,
            'lead_index' => 2,
            'check_in_at' => '2026-12-12 08:45:00',
            'check_in_lat' => -7.7956000,
            'check_in_lng' => 110.3695000,
            'check_in_accuracy_m' => 9.75,
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
            'purpose' => 'Survei kebutuhan lokasi gudang',
            'notes' => 'Sedang melakukan pengukuran area gudang dan akses kendaraan pengangkut.',
            'photos' => [
                [
                    'name' => 'kunjungan-yogyakarta-20261212-01.jpg',
                    'size_bytes' => 905000,
                    'taken_at' => '2026-12-12 09:05:00',
                    'lat' => -7.7957000,
                    'lng' => 110.3696000,
                ],
            ],
        ],
        [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'sales_index' => 4,
            'customer_index' => 1,
            'lead_index' => 3,
            'check_in_at' => '2026-12-08 10:00:00',
            'check_in_lat' => -6.9667000,
            'check_in_lng' => 110.4167000,
            'check_in_accuracy_m' => 14.25,
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
            'purpose' => 'Kunjungan rutin pelanggan',
            'notes' => 'Dibatalkan karena pelanggan menunda jadwal pertemuan ke minggu depan.',
            'photos' => [],
        ],
        [
            'status' => FieldSalesVisit::STATUS_CANCELLED,
            'sales_index' => 0,
            'customer_index' => 2,
            'lead_index' => 4,
            'check_in_at' => '2026-12-10 11:30:00',
            'check_in_lat' => 3.5952000,
            'check_in_lng' => 98.6722000,
            'check_in_accuracy_m' => 16.50,
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
            'purpose' => 'Verifikasi data pelanggan',
            'notes' => 'Dibatalkan karena alamat pelanggan sedang direnovasi.',
            'photos' => [],
        ],
        [
            'status' => FieldSalesVisit::STATUS_PLANNED,
            'sales_index' => 2,
            'customer_index' => 0,
            'lead_index' => null,
            'check_in_at' => '2026-12-19 09:30:00',
            'check_in_lat' => -6.1751000,
            'check_in_lng' => 106.8650000,
            'check_in_accuracy_m' => 7.50,
            'check_out_at' => null,
            'check_out_lat' => null,
            'check_out_lng' => null,
            'purpose' => 'Rencana presentasi solusi pengadaan',
            'notes' => 'Kunjungan dijadwalkan untuk membahas kebutuhan pengadaan kuartal pertama.',
            'photos' => [],
        ],
    ];

    public function run(): void
    {
        $company = $this->resolveCompany();

        if ($company === null) {
            return;
        }

        $branch = Branch::query()
            ->where('company_id', $company->id)
            ->orderBy('id')
            ->first();

        if ($branch === null) {
            return;
        }

        $salesUserIds = $this->salesUserIds($company, $branch);

        if ($salesUserIds === []) {
            return;
        }

        $customers = Customer::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->get();

        if ($customers->isEmpty()) {
            $customers = Customer::query()
                ->where('branch_id', $branch->id)
                ->orderBy('id')
                ->get();
        }

        $leads = CrmLead::query()
            ->where('branch_id', $branch->id)
            ->orderBy('id')
            ->get();

        $retentionMonths = $this->retentionMonths();

        foreach (self::VISITS as $definition) {
            $checkInAt = Carbon::parse($definition['check_in_at']);
            $salesUserId = $salesUserIds[$definition['sales_index'] % count($salesUserIds)];

            $visit = FieldSalesVisit::query()->updateOrCreate(
                [
                    'company_id' => $company->id,
                    'branch_id' => $branch->id,
                    'sales_user_id' => $salesUserId,
                    'check_in_at' => $checkInAt->toDateTimeString(),
                ],
                [
                    'customer_id' => $this->linkedId($customers, $definition['customer_index']),
                    'crm_lead_id' => $this->linkedId($leads, $definition['lead_index']),
                    'check_in_lat' => $definition['check_in_lat'],
                    'check_in_lng' => $definition['check_in_lng'],
                    'check_in_accuracy_m' => $definition['check_in_accuracy_m'],
                    'check_out_at' => $definition['check_out_at'],
                    'check_out_lat' => $definition['check_out_lat'],
                    'check_out_lng' => $definition['check_out_lng'],
                    'status' => $definition['status'],
                    'purpose' => $definition['purpose'],
                    'notes' => $definition['notes'],
                    'consent_given_at' => $checkInAt,
                    'retention_until' => $checkInAt->copy()->addMonths($retentionMonths)->toDateString(),
                ],
            );

            $this->seedPhotos($visit, $definition['photos']);
        }
    }

    private function resolveCompany(): ?Company
    {
        $employee = Employee::query()
            ->where('employee_id', self::COMPANY_ANCHOR_CODE)
            ->with('currentEmployment')
            ->first();

        return $employee?->currentEmployment?->company_id
            ? Company::query()->find($employee->currentEmployment->company_id)
            : Company::query()->orderBy('id')->first();
    }

    /**
     * Pengguna demo yang dapat menjadi sales: utamakan karyawan di cabang yang sama,
     * lalu karyawan perusahaan yang sama, lalu pengguna mana pun yang tersedia.
     *
     * @return list<int>
     */
    private function salesUserIds(Company $company, Branch $branch): array
    {
        $queries = [
            fn () => Employee::query()
                ->whereNotNull('user_id')
                ->whereHas('currentEmployment', fn ($query) => $query
                    ->where('company_id', $company->id)
                    ->where('branch_id', $branch->id)),
            fn () => Employee::query()
                ->whereNotNull('user_id')
                ->whereHas('currentEmployment', fn ($query) => $query->where('company_id', $company->id)),
            fn () => Employee::query()->whereNotNull('user_id'),
        ];

        foreach ($queries as $query) {
            $ids = $query()
                ->orderBy('employee_id')
                ->pluck('user_id')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($ids !== []) {
                return $ids;
            }
        }

        return User::query()
            ->orderBy('id')
            ->limit(5)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @template TModel of Customer|CrmLead
     *
     * @param  Collection<int, TModel>  $records
     */
    private function linkedId(Collection $records, ?int $index): ?int
    {
        if ($index === null || $records->isEmpty()) {
            return null;
        }

        $record = $records->get($index % $records->count());

        return $record === null ? null : (int) $record->getKey();
    }

    private function retentionMonths(): int
    {
        $months = (int) config('field_sales.retention_months', self::DEFAULT_RETENTION_MONTHS);

        return $months > 0 ? $months : self::DEFAULT_RETENTION_MONTHS;
    }

    /**
     * @param  list<array{name: string, size_bytes: int, taken_at: string, lat: float, lng: float}>  $photos
     */
    private function seedPhotos(FieldSalesVisit $visit, array $photos): void
    {
        foreach ($photos as $photo) {
            $path = 'field-sales/visit-photos/' . $photo['name'];

            FieldSalesVisitPhoto::query()->updateOrCreate(
                [
                    'field_sales_visit_id' => $visit->id,
                    'path' => $path,
                ],
                [
                    'original_name' => $photo['name'],
                    'mime_type' => 'image/jpeg',
                    'size_bytes' => $photo['size_bytes'],
                    'taken_at' => Carbon::parse($photo['taken_at']),
                    'lat' => $photo['lat'],
                    'lng' => $photo['lng'],
                ],
            );
        }
    }
}
