<?php

namespace Database\Seeders;

use App\Models\Department;
use Illuminate\Database\Seeder;

class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        // Nama Inggris lama di-rename (bukan dihapus) agar relasi karyawan tetap utuh.
        $legacyNames = [
            'HR' => DemoMasterData::DEPARTMENT_HR,
            'Engineering' => DemoMasterData::DEPARTMENT_ENGINEERING,
            'Sales' => 'Penjualan',
            'Marketing' => 'Pemasaran',
            'Finance' => DemoMasterData::DEPARTMENT_FINANCE,
            'Operations' => DemoMasterData::DEPARTMENT_OPERATIONS,
            'Customer Support' => 'Layanan Pelanggan',
            'Product' => 'Produk',
            'Design' => 'Desain',
            'Legal' => 'Hukum',
        ];

        foreach ($legacyNames as $legacy => $replacement) {
            if (! Department::query()->where('name', $replacement)->exists()) {
                Department::query()->where('name', $legacy)->update(['name' => $replacement]);
            }
        }

        // Data demo lama dapat tersimpan huruf kecil (mis. "operasional");
        // perbandingan nama di database tidak peka huruf besar/kecil, jadi
        // bandingkan string persis lalu perbaiki kapitalisasinya.
        $lowercaseNames = [
            'operasional' => DemoMasterData::DEPARTMENT_OPERATIONS,
            'keuangan' => DemoMasterData::DEPARTMENT_FINANCE,
            'teknik' => DemoMasterData::DEPARTMENT_ENGINEERING,
            'penjualan' => DemoMasterData::DEPARTMENT_SALES,
            'pemasaran' => 'Pemasaran',
            'sdm' => DemoMasterData::DEPARTMENT_HR,
            'hukum' => 'Hukum',
            'desain' => 'Desain',
            'produk' => 'Produk',
            'layanan pelanggan' => 'Layanan Pelanggan',
        ];

        foreach ($lowercaseNames as $lowercase => $canonical) {
            $department = Department::query()->where('name', $lowercase)->first();

            if ($department !== null && $department->name !== $canonical) {
                $department->update(['name' => $canonical]);
            }
        }

        foreach (array_values($legacyNames) as $name) {
            Department::updateOrCreate(['name' => $name]);
        }
    }
}
