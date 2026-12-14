<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomFieldDefinition;
use App\Models\Employee;
use App\Models\PivotReportDefinition;
use App\Models\User;
use App\Services\CustomFields\CustomFieldValueService;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Database\Seeder;

/**
 * Data demo Track 6A (T6A-PR10, #1422): field kustom lintas entity dan definisi laporan pivot.
 *
 * - Idempoten: definisi dikunci pada (perusahaan, entity, code), definisi pivot pada (perusahaan, name),
 *   dan nilai ditulis lewat `CustomFieldValueService::setValues` (upsert per definisi+record). Menjalankan
 *   ulang seeder tidak menambah baris dan tidak menghapus data lain.
 * - Perusahaan dan cabang diturunkan dari karyawan jangkar (bukan di-hardcode). Tidak ada nama brand,
 *   domain, atau tenant (Rule 0). Nilai contoh memakai data Indonesia yang realistis.
 * - Mencakup seluruh 9 entity whitelist dan seluruh 7 tipe field agar UI/API dapat didemokan.
 * - Dilewati bila prasyarat (perusahaan, cabang, atau record demo) belum ada.
 *
 * Dijalankan SETELAH seeder master dan transaksi demo (lihat DatabaseSeeder).
 */
class DemoCustomFieldPivotSeeder extends Seeder
{
    /** Karyawan acuan untuk menemukan perusahaan demo aktif (sama dengan seeder HRM demo). */
    private const COMPANY_ANCHOR_CODE = 'EMP-000001';

    /**
     * Definisi per entity. [entity, kode, label, tipe, opsi, validasi, wajib, urutan].
     *
     * @var list<array{0: string, 1: string, 2: string, 3: string, 4: array<string, mixed>|null, 5: array<string, mixed>|null, 6: bool, 7: int}>
     */
    private const DEFINITIONS = [
        ['customers', 'npwp_pelanggan', 'NPWP Pelanggan', 'text', null, ['min_length' => 15, 'max_length' => 20], false, 10],
        ['customers', 'jumlah_cabang_klien', 'Jumlah Cabang Klien', 'number', null, ['min' => 1, 'max' => 500], false, 20],
        ['customers', 'limit_kredit_tambahan', 'Limit Kredit Tambahan', 'decimal', null, ['min' => 0, 'max' => 5000000000, 'decimal_places' => 2], false, 30],
        ['customers', 'tanggal_kontrak_mitra', 'Tanggal Kontrak Mitra', 'date', null, ['min_date' => '2020-01-01', 'max_date' => '2035-12-31'], false, 40],
        ['customers', 'mitra_prioritas', 'Mitra Prioritas', 'boolean', null, null, false, 50],
        ['customers', 'segmen_pelanggan', 'Segmen Pelanggan', 'select', ['values' => ['Korporasi', 'UMKM', 'Pemerintah', 'Perorangan']], null, false, 60],
        ['suppliers', 'nomor_sertifikat_iso', 'Nomor Sertifikat ISO', 'text', null, ['max_length' => 40], false, 10],
        ['suppliers', 'pkp', 'Pengusaha Kena Pajak', 'boolean', null, null, false, 20],
        ['products', 'kode_hs', 'Kode HS', 'text', null, ['min_length' => 6, 'max_length' => 10], false, 10],
        ['products', 'masa_simpan_hari', 'Masa Simpan (hari)', 'number', null, ['min' => 0, 'max' => 3650], false, 20],
        ['employees', 'nomor_bpjs_tk', 'Nomor BPJS Ketenagakerjaan', 'text', null, ['max_length' => 20], false, 10],
        ['employees', 'sertifikasi_terakhir', 'Sertifikasi Terakhir', 'date', null, null, false, 20],
        ['assets', 'nomor_polisi', 'Nomor Polisi', 'text', null, ['max_length' => 12], false, 10],
        ['assets', 'tahun_perolehan', 'Tahun Perolehan', 'number', null, ['min' => 1990, 'max' => 2100], false, 20],
        ['assets', 'kondisi_fisik', 'Kondisi Fisik', 'select', ['values' => ['Baik', 'Perlu Perawatan', 'Rusak Ringan']], null, false, 30],
        ['goods_receipts', 'nomor_surat_jalan_pemasok', 'Nomor Surat Jalan Pemasok', 'text', null, ['max_length' => 40], false, 10],
        ['delivery_orders', 'nama_penerima', 'Nama Penerima', 'text', null, ['max_length' => 120], false, 10],
        ['purchase_orders', 'referensi_proyek', 'Referensi Proyek', 'relation', ['entity' => 'sales_orders'], null, false, 10],
        ['sales_orders', 'kanal_penjualan', 'Kanal Penjualan', 'select', ['values' => ['Langsung', 'Distributor', 'Daring']], null, false, 10],
    ];

    /**
     * Nilai realistis per record. [entity, kunci pencarian (kolom, nilai), kode, nilai].
     * Kunci pencarian memakai kolom bisnis stabil (`code`/`name`/`asset_code`/`order_number`).
     *
     * @var list<array{0: string, 1: string, 2: string, 3: mixed}>
     */
    private const SAMPLE_VALUES = [
        ['customers', 'segmen_pelanggan', 'Korporasi'],
        ['customers', 'npwp_pelanggan', '01.234.567.8-901.000'],
        ['customers', 'jumlah_cabang_klien', 4],
        ['customers', 'limit_kredit_tambahan', '250000000.00'],
        ['customers', 'tanggal_kontrak_mitra', '2027-02-01'],
        ['customers', 'mitra_prioritas', true],
        ['assets', 'nomor_polisi', 'B 1234 XYZ'],
        ['assets', 'tahun_perolehan', 2024],
        ['assets', 'kondisi_fisik', 'Baik'],
    ];

    /**
     * Definisi laporan pivot contoh. Konfigurasi memakai dimensi/metrik yang ada di registry pivot.
     *
     * @var list<array{name: string, dataset: string, config: array<string, mixed>, is_shared: bool}>
     */
    private const PIVOT_DEFINITIONS = [
        [
            'name' => 'Penjualan per Status dan Bulan',
            'dataset' => PivotDatasetRegistry::DATASET_SALES_ORDERS,
            'config' => [
                'date_from' => '2027-01-01',
                'date_to' => '2027-03-31',
                'rows' => ['status'],
                'columns' => ['month'],
                'metrics' => ['count', 'sum:grand_total'],
                'filters' => [],
            ],
            'is_shared' => true,
        ],
        [
            'name' => 'Jurnal per Cabang',
            'dataset' => PivotDatasetRegistry::DATASET_JOURNAL_ENTRIES,
            'config' => [
                'date_from' => '2027-01-01',
                'date_to' => '2027-03-31',
                'rows' => ['branch'],
                'columns' => [],
                'metrics' => ['count'],
                'filters' => [],
            ],
            'is_shared' => false,
        ],
    ];

    public function run(): void
    {
        $company = $this->resolveCompany();

        if ($company === null) {
            return;
        }

        $this->seedDefinitions($company);
        $this->seedValues($company);
        $this->seedPivotDefinitions($company);
    }

    private function resolveCompany(): ?Company
    {
        $employee = Employee::query()->where('employee_id', self::COMPANY_ANCHOR_CODE)->with('currentEmployment')->first();

        return $employee?->currentEmployment?->company_id
            ? Company::query()->find($employee->currentEmployment->company_id)
            : Company::query()->orderBy('id')->first();
    }

    private function seedDefinitions(Company $company): void
    {
        foreach (self::DEFINITIONS as [$entity, $code, $label, $type, $options, $validation, $required, $sortOrder]) {
            CustomFieldDefinition::query()->updateOrCreate(
                ['company_id' => $company->id, 'entity' => $entity, 'code' => $code],
                [
                    'label' => $label,
                    'type' => $type,
                    'options' => $options,
                    'validation' => $validation,
                    'required' => $required,
                    'is_active' => true,
                    'sort_order' => $sortOrder,
                ],
            );
        }
    }

    /**
     * Nilai ditulis lewat service yang sama dengan API produksi, sehingga aturan tipe/opsi/batas ikut
     * diuji oleh seeder. Hanya record yang sudah ada dan berada di perusahaan ini yang diisi.
     */
    private function seedValues(Company $company): void
    {
        $service = app(CustomFieldValueService::class);
        $actor = $this->actorFor($company);

        $customer = Customer::query()->where('company_id', $company->id)->orderBy('id')->first();
        $asset = Asset::query()->where('company_id', $company->id)->orderBy('id')->first();

        $targets = [
            'customers' => $customer,
            'assets' => $asset,
        ];

        foreach ($targets as $entity => $record) {
            if ($record === null) {
                continue;
            }

            $values = [];

            foreach (self::SAMPLE_VALUES as [$valueEntity, $code, $value]) {
                if ($valueEntity === $entity) {
                    $values[$code] = $value;
                }
            }

            if ($values === []) {
                continue;
            }

            $service->setValues($values, $entity, $record->id, $company->id);
        }
    }

    private function seedPivotDefinitions(Company $company): void
    {
        $owner = $this->actorFor($company);

        foreach (self::PIVOT_DEFINITIONS as $definition) {
            PivotReportDefinition::query()->updateOrCreate(
                ['company_id' => $company->id, 'name' => $definition['name']],
                [
                    'dataset' => $definition['dataset'],
                    'config' => $definition['config'],
                    'is_shared' => $definition['is_shared'],
                    'created_by' => $owner?->id,
                ],
            );
        }
    }

    /**
     * Pengguna pemilik data demo: akun karyawan jangkar pada perusahaan ini.
     */
    private function actorFor(Company $company): ?User
    {
        $anchor = Employee::query()
            ->where('employee_id', self::COMPANY_ANCHOR_CODE)
            ->whereHas('currentEmployment', fn ($q) => $q->where('company_id', $company->id))
            ->first();

        return $anchor?->user_id ? User::query()->find($anchor->user_id) : null;
    }
}
